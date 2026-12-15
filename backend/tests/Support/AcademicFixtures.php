<?php

namespace Tests\Support;

use App\Exceptions\ApiException;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use App\Modules\Auth\Enums\RoleCode;
use App\Modules\Tenant\Enums\MembershipStatus;
use App\Modules\Tenant\Services\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Builds students, subjects and classes through the public API, so tests
 * exercise the same paths as the application. Requires TenantFixtures.
 */
trait AcademicFixtures
{
    protected function api(string $slug = 'alpha-tuition'): string
    {
        return '/api/v1/tenants/'.$slug;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array{public_id: string, student_code: string, temporary_password: string, email: string}
     */
    protected function registerStudent(User $owner, array $overrides = [], string $slug = 'alpha-tuition'): array
    {
        static $sequence = 0;
        $sequence++;

        $payload = [
            'name' => 'Student '.$sequence,
            'email' => "student{$sequence}-".uniqid().'@example.test',
            ...$overrides,
        ];

        $response = $this->actAs($owner)->postJson($this->api($slug).'/students', $payload)->assertCreated();

        return [
            'public_id' => $response->json('data.student.public_id'),
            'student_code' => $response->json('data.student.student_code'),
            'temporary_password' => $response->json('data.temporary_password'),
            'email' => $payload['email'],
        ];
    }

    protected function createSubject(User $owner, string $code = 'MATH', string $slug = 'alpha-tuition'): string
    {
        return $this->actAs($owner)
            ->postJson($this->api($slug).'/subjects', ['code' => $code, 'name' => 'Subject '.$code])
            ->assertCreated()
            ->json('data.public_id');
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function createClass(User $owner, string $subjectId, array $overrides = [], string $slug = 'alpha-tuition'): string
    {
        static $sequence = 0;
        $sequence++;

        return $this->actAs($owner)
            ->postJson($this->api($slug).'/classes', [
                'subject_id' => $subjectId,
                'code' => 'CLS-'.$sequence,
                'name' => 'Class '.$sequence,
                'academic_year' => 2027,
                ...$overrides,
            ])
            ->assertCreated()
            ->json('data.public_id');
    }

    protected function addTutor(Tenant $tenant, ?User $user = null): TenantMembership
    {
        return $this->addMember($tenant, [RoleCode::Tutor], $user);
    }

    /**
     * @param  list<string>  $studentIds
     */
    protected function enroll(User $owner, string $classId, array $studentIds, string $slug = 'alpha-tuition'): void
    {
        $this->actAs($owner)
            ->postJson($this->api($slug).'/classes/'.$classId.'/students', ['student_ids' => $studentIds])
            ->assertOk();
    }

    protected function userOfStudent(string $studentPublicId): User
    {
        $userId = DB::table('students')
            ->join('tenant_memberships', 'tenant_memberships.id', '=', 'students.membership_id')
            ->where('students.public_id', $studentPublicId)
            ->value('tenant_memberships.user_id');

        return User::query()->findOrFail($userId);
    }

    /**
     * Makes TenantContext hold an earlier, still-active view of $actor, as a
     * request authorized before a concurrent change would.
     */
    protected function staleContext(Tenant $tenant, TenantMembership $actor): void
    {
        $context = app(TenantContext::class);
        $context->clear();
        $stale = $actor->fresh(['user']);
        $stale->forceFill(['status' => MembershipStatus::Active, 'disabled_at' => null]);
        $reflection = new \ReflectionClass($context);

        foreach ([
            'tenant' => $tenant->fresh(),
            'resolvedTenantId' => $tenant->id,
            'resolvedPublicId' => $tenant->public_id,
            'resolvedSlug' => $tenant->slug,
            'membership' => $stale,
        ] as $property => $value) {
            $reflection->getProperty($property)->setValue($context, $value);
        }
    }

    protected function assertRefused(callable $operation, string $code): void
    {
        try {
            $operation();
            $this->fail("Operation was not refused ({$code} expected).");
        } catch (ApiException $exception) {
            $this->assertSame($code, $exception->errorCode);
        }
    }

    /**
     * @return list<string>
     */
    protected function auditActions(Tenant $tenant): array
    {
        return DB::table('audit_logs')->where('tenant_id', $tenant->id)->orderBy('id')->pluck('action')->all();
    }
}
