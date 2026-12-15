<?php

namespace App\Models;

use App\Modules\Tenant\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * A submission revision (attempt) of a slot (AIT-027).
 *
 * Draft: editable by its student (files, order). Finalized ("submitted" and
 * the future marking statuses): immutable. The model guard refuses any
 * change to a finalized row except moving between workflow statuses
 * (with failure_code) for the marking pipeline (AIT-028/029), and refuses
 * deleting anything but a draft. Raw query-builder writes bypass this
 * guard; see the architecture document for the database-level guarantees.
 */
class Submission extends Model
{
    use BelongsToTenant;
    use HasUlids;

    public const DRAFT = 'draft';

    public const SUBMITTED = 'submitted';

    /** Reserved for the AI marking pipeline (AIT-028/029); not set by AIT-027. */
    public const QUEUED = 'queued';

    public const PROCESSING = 'processing';

    public const NEEDS_REVIEW = 'needs_review';

    public const COMPLETED = 'completed';

    public const FAILED = 'failed';

    public const FINALIZED = [self::SUBMITTED, self::QUEUED, self::PROCESSING, self::NEEDS_REVIEW, self::COMPLETED, self::FAILED];

    /** Columns the marking workflow may still change after finalization. */
    private const WORKFLOW_COLUMNS = ['status', 'failure_code', 'lock_version', 'updated_at'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $hidden = ['draft_key'];

    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    protected static function booted(): void
    {
        static::updating(function (Submission $submission): void {
            if ($submission->getOriginal('status') === self::DRAFT) {
                return;
            }

            if (array_diff(array_keys($submission->getDirty()), self::WORKFLOW_COLUMNS) !== []
                || ! in_array($submission->status, self::FINALIZED, true)) {
                throw new LogicException('Finalized submissions are immutable.');
            }
        });

        static::deleting(function (Submission $submission): void {
            if ($submission->getOriginal('status') !== self::DRAFT) {
                throw new LogicException('Finalized submissions cannot be deleted.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'attempt_no' => 'integer',
            'file_count' => 'integer',
            'page_count' => 'integer',
            'total_bytes' => 'integer',
            'lock_version' => 'integer',
            'submitted_in_grace' => 'boolean',
            'submitted_at' => 'immutable_datetime',
        ];
    }

    /**
     * Recovery query for the AI marking handoff (AIT-028): finalized
     * revisions still waiting to be queued. A lost SubmissionFinalized event
     * or failed dispatch leaves the row in "submitted", so a scheduled sweep
     * can find and (idempotently) enqueue it.
     *
     * @param  Builder<Submission>  $query
     */
    public function scopeAwaitingMarking($query): void
    {
        // Only the slot's current revision: an attempt replaced by an authorized
        // resubmission is kept as evidence but is not marked.
        $query->where('submissions.status', self::SUBMITTED)
            ->whereExists(fn ($slots) => $slots->selectRaw('1')->from('submission_slots')
                ->whereColumn('submission_slots.id', 'submissions.slot_id')
                ->whereColumn('submission_slots.current_submission_id', 'submissions.id'))
            ->orderBy('submissions.submitted_at');
    }

    public function isDraft(): bool
    {
        return $this->status === self::DRAFT;
    }

    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function files(): HasMany
    {
        return $this->hasMany(SubmissionFile::class)->orderBy('display_order');
    }
}
