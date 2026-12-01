<?php

namespace App\Support;

use App\Models\AgentApproval;

/**
 * What a person is told about when an approval must be answered. A deadline is shown only while approvals:expire-overdue
 * runs on this host, in the business's own time zone with its abbreviation; while that job is paused the request simply
 * waits, and the wording says so.
 */
final class ApprovalDeadline
{
    public const PAUSED = 'Please answer when you can. This request does not expire on its own while scheduled work is paused.';

    public static function due(AgentApproval $approval): ?string
    {
        if ($approval->expires_at === null || ! EssentialCron::engineRuns()) {
            return null;
        }

        $zone = (string) ($approval->organization?->timezone ?: config('app.timezone'));
        if (! in_array($zone, timezone_identifiers_list(), true)) {
            $zone = 'UTC';
        }

        return $approval->expires_at->copy()->setTimezone($zone)->format('j M Y, H:i T');
    }

    /** The plain note shown instead of a deadline while expiry is paused, or null when there is nothing to say. */
    public static function pausedNote(AgentApproval $approval): ?string
    {
        return $approval->expires_at !== null && ! EssentialCron::engineRuns() ? self::PAUSED : null;
    }
}
