<?php

namespace App\Support;

use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event as Events;

/**
 * Owner order 2026-11-27: while the Dot ecosystem is still being built, the shared host runs only the scheduled
 * work that sends email and notifications, plus the queue workers that deliver queued mail and the health
 * heartbeats the watchdogs read. Everything else, nightly backups included, is skipped while
 * config('dot_cron.essential_only') is true. To restart everything set DOT_CRON_ESSENTIAL_ONLY=false in .env
 * (then `php artisan config:cache`), or flip the default in config/dot_cron.php. `php artisan dot:cron-status`
 * lists what runs and what is paused.
 */
final class EssentialCron
{
    public static function listen(): void
    {
        Events::listen(CommandStarting::class, static function (CommandStarting $event): void {
            if (in_array($event->command, ['schedule:run', 'schedule:work'], true) && config('dot_cron.essential_only')) {
                self::apply(app(Schedule::class));
            }
        });
    }

    public static function apply(Schedule $schedule): void
    {
        foreach ($schedule->events() as $event) {
            if (! self::isEssential($event)) {
                $event->skip(static fn (): bool => (bool) config('dot_cron.essential_only'));
            }
        }
    }

    public static function isEssential(Event $event): bool
    {
        $label = strtolower(trim(($event->command ?? '').' '.($event->description ?? '')));

        foreach (self::needles() as $needle) {
            if (str_contains($label, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the engine's own scheduled upkeep (config('dot_cron.engine')) runs on this host: always when essential-only
     * is off, otherwise only once the owner sets DOT_CRON_ENGINE=true.
     */
    public static function engineRuns(): bool
    {
        return ! config('dot_cron.essential_only') || (bool) config('dot_cron.engine_enabled');
    }

    /**
     * The engine jobs skipped on this host right now (empty while they run).
     *
     * @return list<string>
     */
    public static function enginePaused(): array
    {
        return self::engineRuns() ? [] : array_values(array_map('strval', (array) config('dot_cron.engine', [])));
    }

    /** Whether the scheduled job with this name (as in routes/console.php) is skipped on this host right now. */
    public static function isPaused(string $name): bool
    {
        if (! config('dot_cron.essential_only')) {
            return false;
        }

        foreach (self::needles() as $needle) {
            if (str_contains(strtolower($name), $needle)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    public static function needles(): array
    {
        $lists = [(array) config('dot_cron.always', []), (array) config('dot_cron.essential', [])];

        if (config('dot_cron.engine_enabled')) {
            $lists[] = (array) config('dot_cron.engine', []);
        }

        $needles = [];
        foreach (array_merge(...$lists) as $needle) {
            $needle = strtolower(trim((string) $needle));
            if ($needle !== '') {
                $needles[] = $needle;
            }
        }

        return $needles;
    }
}
