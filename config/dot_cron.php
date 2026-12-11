<?php

// Owner order 2026-11-27: until the whole Dot ecosystem is built, the shared host runs only scheduled work that
// sends email and notifications (plus queue workers that deliver queued mail and the heartbeats the watchdogs
// read). Everything else, nightly backups included, is paused. Restart: DOT_CRON_ESSENTIAL_ONLY=false, then
// `php artisan config:cache`. See App\Support\EssentialCron and `php artisan dot:cron-status`.
return [
    'essential_only' => (bool) env('DOT_CRON_ESSENTIAL_ONLY', true),

    // Kept on every platform: queue workers deliver queued email and notifications; heartbeats keep the
    // scheduler watchdogs quiet.
    'always' => [
        'queue:work',
        'heartbeat',
    ],

    // This platform's scheduled jobs that send email or notifications (matched against the command or name).
    'essential' => [
        // Digital office, O5: tells each business's InfoDot office which agent approvals wait (it notifies the people there).
        'agents-report-activity',
    ],

    // The agent engine's own upkeep: scheduled triggers firing, stuck-run recovery, approvals expiring, the audit chain
    // being sealed, expired memories forgotten and the record of work pruned to its retention periods. Paused with everything else while essential_only is on, unless the
    // owner turns them back on with DOT_CRON_ENGINE=true (then `php artisan config:cache`). While they are paused the
    // platform says so: /up/scheduler, `dot:cron-status`, the Run centre, the trigger form, the approval card and email, and the privacy policy.
    'engine_enabled' => (bool) env('DOT_CRON_ENGINE', false),

    'engine' => [
        'agents-fire-schedules',
        'agents-sweep-runs',
        'approvals:expire-overdue',
        'agents-seal-audit',
        'agents-forget-expired',
        'agents-prune-history',
    ],
];
