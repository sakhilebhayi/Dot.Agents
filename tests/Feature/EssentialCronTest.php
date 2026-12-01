<?php

namespace Tests\Feature;

use App\Support\EssentialCron;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

class EssentialCronTest extends TestCase
{
    public function test_every_named_email_job_is_still_scheduled(): void
    {
        $labels = collect(app(Schedule::class)->events())
            ->map(fn ($event) => strtolower(($event->command ?? '').' '.($event->description ?? '')));

        $this->assertIsArray(config('dot_cron.essential'));

        foreach ((array) config('dot_cron.essential') as $needle) {
            $this->assertTrue(
                $labels->contains(fn (string $label): bool => str_contains($label, strtolower((string) $needle))),
                "dot_cron.essential names '{$needle}' but no scheduled job matches it."
            );
        }
    }

    public function test_non_email_jobs_are_skipped_while_essential_only_is_on(): void
    {
        config(['dot_cron.essential_only' => true]);
        $schedule = app(Schedule::class);
        EssentialCron::apply($schedule);

        foreach ($schedule->events() as $event) {
            if (! EssentialCron::isEssential($event)) {
                $this->assertFalse($event->filtersPass($this->app), ($event->description ?: $event->command).' must be paused.');
            }
        }

        $this->assertNotEmpty(EssentialCron::needles());
    }

    public function test_the_status_command_reports_the_switch(): void
    {
        config(['dot_cron.essential_only' => false]);
        $this->artisan('dot:cron-status')->expectsOutputToContain('OFF (everything runs)')->assertSuccessful();

        config(['dot_cron.essential_only' => true]);
        $this->artisan('dot:cron-status')->expectsOutputToContain('ON (non-email jobs paused)')->assertSuccessful();
    }

    public function test_engine_jobs_stay_paused_under_essential_only_until_the_owner_turns_them_on(): void
    {
        config(['dot_cron.essential_only' => true, 'dot_cron.engine_enabled' => false]);
        $engine = $this->engineEvents();

        $this->assertCount(count((array) config('dot_cron.engine')), $engine, 'Every dot_cron.engine entry must match a scheduled job.');
        foreach ($engine as $event) {
            $this->assertFalse(EssentialCron::isEssential($event), ($event->description ?: $event->command).' must be paused by default.');
        }
        $this->assertFalse(EssentialCron::engineRuns());
        $this->assertSame((array) config('dot_cron.engine'), EssentialCron::enginePaused());

        config(['dot_cron.engine_enabled' => true]);
        foreach ($engine as $event) {
            $this->assertTrue(EssentialCron::isEssential($event), ($event->description ?: $event->command).' must run once DOT_CRON_ENGINE is on.');
        }
        $this->assertTrue(EssentialCron::engineRuns());
        $this->assertSame([], EssentialCron::enginePaused());

        // With essential-only off everything runs, the flag regardless.
        config(['dot_cron.essential_only' => false, 'dot_cron.engine_enabled' => false]);
        $this->assertTrue(EssentialCron::engineRuns());
    }

    public function test_the_heartbeats_are_always_kept(): void
    {
        config(['dot_cron.essential_only' => true, 'dot_cron.engine_enabled' => false]);

        foreach (['queue-heartbeat', 'agent-steps-heartbeat', 'scheduler-heartbeat'] as $name) {
            $event = collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === $name);
            $this->assertNotNull($event, "{$name} must be scheduled.");
            $this->assertTrue(EssentialCron::isEssential($event), "{$name} must always run.");
        }
    }

    public function test_the_status_command_reports_paused_engine_jobs(): void
    {
        config(['dot_cron.essential_only' => true, 'dot_cron.engine_enabled' => false]);
        $this->artisan('dot:cron-status')->expectsOutputToContain('engine jobs: PAUSED')->assertSuccessful();

        config(['dot_cron.engine_enabled' => true]);
        $this->artisan('dot:cron-status')->expectsOutputToContain('engine jobs: RUNNING')->assertSuccessful();
    }

    /** @return list<Event> */
    private function engineEvents(): array
    {
        return collect(app(Schedule::class)->events())
            ->filter(function ($event): bool {
                $label = strtolower(($event->command ?? '').' '.($event->description ?? ''));

                return collect((array) config('dot_cron.engine'))->contains(fn ($needle) => str_contains($label, strtolower((string) $needle)));
            })->values()->all();
    }
}
