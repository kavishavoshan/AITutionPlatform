<?php

namespace App\Modules\Classroom\Services;

use App\Exceptions\ApiException;
use App\Models\Subject;
use App\Modules\Tenant\Services\ActorAuthorization;
use App\Modules\Tenant\Services\TenantContext;
use App\Support\Audit\AuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * AIT-022 subject management. Subjects are a tenant catalog: anyone with
 * classes.view may read them; only academic administrators change them.
 * There is no delete operation; subjects are deactivated instead, and the
 * RESTRICT foreign key from classes prevents deletion at the database level.
 */
final class SubjectService
{
    private const FIELDS = ['code', 'name', 'description'];

    public function __construct(
        private readonly TenantContext $context,
        private readonly ClassroomAccess $access,
        private readonly ActorAuthorization $actor,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{search?: ?string, status?: ?string}  $filters
     */
    public function paginate(array $filters, int $page, int $perPage): LengthAwarePaginator
    {
        $query = $this->query();
        $search = trim((string) ($filters['search'] ?? ''));

        if ($search !== '') {
            $like = '%'.addcslashes($search, '\\%_').'%';
            $query->where(fn (Builder $where) => $where->where('code', 'like', $like)->orWhere('name', 'like', $like));
        }

        if (in_array($filters['status'] ?? null, [Subject::STATUS_ACTIVE, Subject::STATUS_INACTIVE], true)) {
            $query->where('status', $filters['status']);
        }

        $paginator = $query->orderBy('name')->orderBy('id')->paginate(perPage: $perPage, page: $page);
        $paginator->setCollection($paginator->getCollection()->map(fn (Subject $subject) => $this->present($subject)));

        return $paginator;
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $publicId): array
    {
        return $this->present(
            $this->query()->where('public_id', $publicId)->first() ?? throw new ModelNotFoundException
        );
    }

    /**
     * @param  array{code: string, name: string, description?: ?string}  $input
     * @return array<string, mixed>
     */
    public function create(array $input): array
    {
        $publicId = $this->guardUnique(fn () => DB::transaction(function () use ($input): string {
            $this->actor->lockTenantAndAssert('classes.manage', 'academics.administer');
            $this->assertCodeAvailable($input['code']);

            $subject = new Subject([
                'code' => $input['code'],
                'name' => $input['name'],
                'description' => $input['description'] ?? null,
            ]);
            $subject->forceFill(['status' => Subject::STATUS_ACTIVE])->save();

            $this->audit->record('subject.created', 'subject', $subject->public_id, [
                'code' => $subject->code,
                'name' => $subject->name,
            ]);

            return $subject->public_id;
        }));

        return $this->show($publicId);
    }

    /**
     * @param  array{code?: string, name?: string, description?: ?string}  $input
     * @return array<string, mixed>
     */
    public function update(string $publicId, array $input): array
    {
        $this->guardUnique(fn () => DB::transaction(function () use ($publicId, $input): void {
            $this->actor->lockTenantAndAssert('classes.manage', 'academics.administer');
            $subject = $this->find($publicId, lock: true);
            $before = $subject->only(self::FIELDS);

            if (isset($input['code']) && mb_strtoupper($input['code']) !== mb_strtoupper($subject->code)) {
                $this->assertCodeAvailable($input['code'], $subject->id);
            }

            $subject->fill(array_intersect_key($input, array_flip(self::FIELDS)))->save();

            $changes = AuditLogger::changedFields($before, $subject->only(self::FIELDS), ['description']);

            if ($changes !== []) {
                $this->audit->record('subject.updated', 'subject', $subject->public_id, $changes);
            }
        }));

        return $this->show($publicId);
    }

    /**
     * @return array<string, mixed>
     */
    public function setActive(string $publicId, bool $active): array
    {
        DB::transaction(function () use ($publicId, $active): void {
            $this->actor->lockTenantAndAssert('classes.manage', 'academics.administer');
            $subject = $this->find($publicId, lock: true);
            $target = $active ? Subject::STATUS_ACTIVE : Subject::STATUS_INACTIVE;

            if ($subject->status === $target) {
                return;
            }

            $from = $subject->status;
            $subject->forceFill(['status' => $target])->save();

            $this->audit->record($active ? 'subject.activated' : 'subject.deactivated', 'subject', $subject->public_id, [
                'status' => ['from' => $from, 'to' => $target],
            ]);
        });

        return $this->show($publicId);
    }

    /**
     * Locks and returns an active subject for class creation or editing.
     */
    public function findActiveForClass(string $publicId): Subject
    {
        $subject = $this->find($publicId, lock: true);

        if (! $subject->isActive()) {
            throw new ApiException(
                'Choose an active subject.',
                'SUBJECT_INACTIVE',
                422,
                ['subject_id' => ['The selected subject is inactive.']]
            );
        }

        return $subject;
    }

    private function find(string $publicId, bool $lock = false): Subject
    {
        $query = Subject::query()
            ->where('subjects.tenant_id', $this->context->tenantId())
            ->where('public_id', $publicId);

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first() ?? throw new ModelNotFoundException;
    }

    /**
     * Subjects of the tenant with class_count limited to the classes the
     * actor may view (tutors: their assigned classes only).
     *
     * @return Builder<Subject>
     */
    private function query(): Builder
    {
        return Subject::query()
            ->where('subjects.tenant_id', $this->context->tenantId())
            ->withCount(['classes' => fn (Builder $classes) => $this->access->scopeClasses($classes)]);
    }

    private function assertCodeAvailable(string $code, ?int $exceptId = null): void
    {
        $taken = $this->query()
            ->where('subjects.code', $code)
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->exists();

        if ($taken) {
            throw self::codeTaken();
        }
    }

    private static function codeTaken(): ApiException
    {
        return new ApiException(
            'This subject code is already used.',
            'SUBJECT_CODE_TAKEN',
            409,
            ['code' => ['This subject code is already used.']]
        );
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function guardUnique(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (UniqueConstraintViolationException) {
            throw self::codeTaken();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Subject $subject): array
    {
        return [
            ...ClassroomPresenter::subjectSummary($subject),
            'description' => $subject->description,
            'class_count' => (int) $subject->classes_count,
            'created_at' => $subject->created_at?->toIso8601String(),
            'updated_at' => $subject->updated_at?->toIso8601String(),
        ];
    }
}
