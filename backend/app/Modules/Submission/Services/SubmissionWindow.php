<?php

namespace App\Modules\Submission\Services;

use App\Models\Exam;
use Carbon\CarbonImmutable;

/**
 * Submission window rules (AIT-027), always on server time (UTC):
 *
 * - upcoming: published, before opens_at (no question paper, no uploads);
 * - open: published and opens_at <= now < effective close: drafts, uploads,
 *   removal, reordering and finalization are accepted;
 * - closed: after the effective close (closes_at, or the moment a tutor
 *   closed the examination early, whichever is earlier) or not published.
 *
 * Inspection grace: until effective close + finalize_grace_minutes a draft
 * may still be FINALIZED if every one of its files was uploaded before the
 * effective close (files still being checked at the deadline). Nothing can
 * be added, removed or reordered after the close, so the grace cannot be
 * used to change the answer paper. Browser timestamps are never used.
 */
final class SubmissionWindow
{
    public const UPCOMING = 'upcoming';

    public const OPEN = 'open';

    public const CLOSED = 'closed';

    public static function effectiveClose(Exam $exam): ?CarbonImmutable
    {
        $close = $exam->closes_at === null ? null : CarbonImmutable::instance($exam->closes_at);

        if ($exam->closed_at !== null && ($close === null || $exam->closed_at->lessThan($close))) {
            $close = CarbonImmutable::instance($exam->closed_at);
        }

        return $close;
    }

    public static function finalizeUntil(Exam $exam): ?CarbonImmutable
    {
        return self::effectiveClose($exam)?->addMinutes((int) config('submissions.finalize_grace_minutes'));
    }

    public static function availability(Exam $exam, ?CarbonImmutable $now = null): string
    {
        $now ??= CarbonImmutable::now();

        if ($exam->status !== Exam::PUBLISHED) {
            return self::CLOSED;
        }

        if ($exam->opens_at === null || $now->lessThan($exam->opens_at)) {
            return self::UPCOMING;
        }

        $close = self::effectiveClose($exam);

        return $close === null || $now->greaterThanOrEqualTo($close) ? self::CLOSED : self::OPEN;
    }

    /**
     * Whether the question paper (and question text) has been released: the
     * opening time has passed and the examination was not closed before it
     * opened (a tutor closing an examination early to cancel it never
     * releases the paper).
     */
    public static function paperReleased(Exam $exam, ?CarbonImmutable $now = null): bool
    {
        $now ??= CarbonImmutable::now();

        return $exam->opens_at !== null
            && $now->greaterThanOrEqualTo($exam->opens_at)
            && ($exam->closed_at === null || $exam->closed_at->greaterThanOrEqualTo($exam->opens_at));
    }

    public static function hasOpened(Exam $exam, ?CarbonImmutable $now = null): bool
    {
        return $exam->opens_at !== null && ($now ?? CarbonImmutable::now())->greaterThanOrEqualTo($exam->opens_at);
    }
}
