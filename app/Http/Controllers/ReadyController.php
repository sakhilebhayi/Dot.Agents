<?php

namespace App\Http\Controllers;

use Illuminate\Database\Migrations\Migrator;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Readiness for uptime monitors. /up only says PHP answers; /ready says Dot.Agents can do its job: the database answers
 * with no migrations pending, the cache reads back what it wrote, storage is writable, the scheduler beat recently and,
 * in production, mail is set to really send.
 * It names checks and ages, never a host, a credential, an error message or anyone's data.
 */
class ReadyController extends Controller
{
    /** Mail transports that never deliver. */
    public const DISCARDING_MAILERS = ['log', 'array'];

    public function __invoke(Migrator $migrator): JsonResponse
    {
        $checks = [
            'database' => $this->attempt(function () use ($migrator) {
                DB::select('select 1');
                $files = array_keys($migrator->getMigrationFiles(database_path('migrations')));
                $pending = array_diff($files, $migrator->getRepository()->getRan());

                return ['ok' => $pending === [], 'pending_migrations' => count($pending)];
            }),
            'cache' => $this->attempt(function () {
                $key = 'agents:ready:'.Str::random(8);
                Cache::put($key, 'yes', 30);

                return ['ok' => Cache::pull($key) === 'yes'];
            }),
            'storage' => ['ok' => is_writable(storage_path('framework/cache')) && is_writable(storage_path('logs'))],
            'scheduler' => $this->attempt(fn () => $this->scheduler()),
            'mail' => $this->mail(),
        ];

        $ok = collect($checks)->every(fn (array $check) => $check['ok']);

        return response()
            ->json(['status' => $ok ? 'ok' : 'fail', 'checks' => $checks, 'checked_at' => now()->toIso8601String()], $ok ? 200 : 503)
            ->header('Cache-Control', 'no-store');
    }

    /**
     * Production must really send mail: a `log` or `array` mailer silently drops every invitation, approval request and
     * security notice, so it fails readiness there (and with it the deploy's post-deploy check). Names the transport only.
     *
     * @return array{ok: bool, transport: string}
     */
    private function mail(): array
    {
        $transport = (string) config('mail.mailers.'.config('mail.default').'.transport', config('mail.default'));

        return ['ok' => ! (app()->environment('production') && in_array($transport, self::DISCARDING_MAILERS, true)), 'transport' => $transport];
    }

    /** @return array{ok: bool, last_beat_seconds_ago: int|null} */
    private function scheduler(): array
    {
        $beat = Cache::get(SchedulerProbeController::SCHEDULER_KEY);
        $age = $beat === null ? null : (int) Carbon::parse((string) $beat)->diffInSeconds(Carbon::now());

        // Nothing recorded yet (a fresh deploy or a cleared cache): unknown, not failed.
        return ['ok' => $age === null || $age <= SchedulerProbeController::SCHEDULER_STALE_SECONDS, 'last_beat_seconds_ago' => $age];
    }

    /**
     * @param  callable(): array<string, mixed>  $check
     * @return array<string, mixed>
     */
    private function attempt(callable $check): array
    {
        try {
            return $check();
        } catch (Throwable) {
            return ['ok' => false];
        }
    }
}
