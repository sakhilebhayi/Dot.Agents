<?php

use App\Console\Commands\BackupSqliteDatabase;
use App\Http\Controllers\SchedulerProbeController;
use App\Jobs\AgentStepsHeartbeat;
use App\Jobs\GenerateMegaV2PlatformScorecard;
use App\Jobs\QueueHeartbeat;
use App\Jobs\RunDigitalImmuneSystemCheck;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// ─── Scheduled Platform Jobs ──────────────────────────────────────────────────

// Digital Immune System — runs every 15 minutes, without overlapping, on one server
Schedule::job(new RunDigitalImmuneSystemCheck)
    ->everyFifteenMinutes()
    ->withoutOverlapping(10)
    ->onOneServer()
    ->name('dis-health-check');

// Detect models with rows past their retention window and raise a
// RetentionPurgeProposal for platform_admin review — runs nightly at 02:00.
// Replaces a former unattended `model:prune` schedule that permanently
// deleted rows (including audit logs) with no human review; deletion now
// only happens when a platform_admin approves a proposal via the
// Retention Purge Queue (see ProcessRetentionPurgeAction).
Schedule::command('retention:detect-purge-candidates')
    ->dailyAt('02:00')
    ->onOneServer();

// Expire pending approvals past their deadline — runs every 30 minutes
// Each scheduled command starts its own PHP process, and every Dot platform
// shares one host whose CPU sat at 100% on 2026-11-27. fire-schedules stays
// every minute so an agent schedule due at 09:00 fires in the 09:00 minute;
// the stuck-run sweep (web requests and the queue worker drive runs first)
// and the audit seal run every five minutes.
Schedule::command('agents:sweep-runs')->everyFiveMinutes()->withoutOverlapping(5)->name('agents-sweep-runs');
Schedule::command('agents:fire-schedules')->everyMinute()->withoutOverlapping(5)->name('agents-fire-schedules');
Schedule::command('agents:seal-audit')->everyFiveMinutes()->withoutOverlapping(5)->name('agents-seal-audit');
Schedule::command('agents:forget-expired')->dailyAt('02:30')->name('agents-forget-expired');
// Retention for the record of work (config('agents.retention')). Not essential: skipped while the host runs essential
// cron only, until the owner allows it.
Schedule::command('agents:prune-history')->dailyAt('02:45')->withoutOverlapping(60)->name('agents-prune-history');
// Digital office, O5: waiting approvals and failed runs, sent to each business's InfoDot office every hour.
Schedule::command('agents:report-activity')->hourlyAt(37)->name('agents-report-activity')->withoutOverlapping(30)->onOneServer();

Schedule::command('approvals:expire-overdue')
    ->everyThirtyMinutes()
    ->withoutOverlapping()
    ->onOneServer();

// MEGA V2 Autonomous Enterprise Readiness Scorecard — generated daily at 03:15
Schedule::job(new GenerateMegaV2PlatformScorecard)
    ->dailyAt('03:15')
    ->withoutOverlapping(60)
    ->onOneServer()
    ->name('mega-v2-scorecard');

// DWCA — Digital Workforce Certification Audit — runs weekly on Sunday at 04:00
// Audits all agent deployments and updates certification levels + maturity scores
Schedule::command('dwca:audit')
    ->weekly()
    ->sundays()
    ->at('04:00')
    ->withoutOverlapping(120)
    ->onOneServer()
    ->name('dwca-weekly-audit');

// Liveness of the platform itself. /up/scheduler reports this heartbeat's
// age and answers 503 once it is older than
// SchedulerProbeController::SCHEDULER_STALE_SECONDS; the Scheduler Watchdog
// workflow turns that into a failed (emailed) run every 15 minutes, and the
// Guardian's scheduler check reads the same key.
Schedule::call(fn () => Cache::forever(SchedulerProbeController::SCHEDULER_KEY, now()->toIso8601String()))
    ->everyMinute()
    ->name('scheduler-heartbeat');

// Proves the cron-driven queue worker actually drains jobs, not just that
// the scheduler fires: only a worker that runs this can refresh the key.
Schedule::job(new QueueHeartbeat)->everyFiveMinutes()->name('queue-heartbeat');

// The same proof for the agent-steps worker (`queue:work agents --queue=agent-steps`): this job goes onto that
// connection and queue, so only that worker can refresh its key.
Schedule::job(new AgentStepsHeartbeat)->everyFiveMinutes()->name('agent-steps-heartbeat');

// Nightly copy of the SQLite file, which holds the only copy of this app's
// data. The SQLite-backed Dot apps share one host, so each one backs up at its
// own minute. No-op on other database drivers.
Schedule::command(BackupSqliteDatabase::class)->dailyAt('03:00')->onOneServer();
