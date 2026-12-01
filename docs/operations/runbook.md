# Operations runbook

Production is `https://agents.infodot.co.za`: one Laravel app on shared cPanel hosting, PHP 8.4, LiteSpeed, a SQLite file in the app folder. There is no Redis, no Horizon, no Reverb and no long-running process. Everything that happens in the background starts from cron.

## What runs

Three commands run every minute. On this host the deploy writes them to `~/.dot-cron.d/agents.cron` for the shared cron runner, and none stay in the crontab. On a host with no runner they go in the shared crontab block instead (see [deploying](../deployment-cpanel.md)):

| Line | Does |
|---|---|
| `schedule:run` every minute | The schedule in `routes/console.php` |
| `queue:work` every minute | Mail, notifications and everything else on the named queues |
| `queue:work agents --queue=agent-steps --stop-when-empty --max-time=50` every minute | Agent steps |

A web request also runs the first steps of a new run after its response has gone (`RunKick`). The lease on each run keeps that apart from the queue worker.

The schedule (`routes/console.php`): every minute `agents:fire-schedules` and the scheduler heartbeat; every five minutes `agents:sweep-runs` (finds stuck steps and resumes runs), `agents:seal-audit` and the queue and agent-step heartbeats; every 15 minutes the Digital Immune System check; every 30 minutes `approvals:expire-overdue`; daily `retention:detect-purge-candidates` at 02:00, `agents:forget-expired` at 02:30, `agents:prune-history` at 02:45, `agents:backup-database` at 03:00 and the MEGA V2 scorecard at 03:15; weekly `dwca:audit` on Sunday at 04:00.

### Essential-only mode (in force since 2026-11-27)

`config/dot_cron.php` decides which of those actually run. `DOT_CRON_ESSENTIAL_ONLY` defaults to `true` (owner order 2026-11-27), and then `schedule:run` skips everything except:

| Runs under essential-only | Why |
|---|---|
| The three cron lines above (`schedule:run` and both `queue:work` lines) | They are outside the schedule; queued mail, notifications and agent steps still go out |
| The scheduler, queue and agent-step heartbeats | The watchdogs and `/up/scheduler` read them |
| Anything named in `dot_cron.essential` | Empty on this platform |

Everything else in the schedule is **paused**: the agent engine's upkeep, the immune-system check, retention detection and pruning, the scorecard, the DWCA audit and the nightly database backup.

`DOT_CRON_ENGINE=true` (then `php artisan config:cache`) turns the engine jobs back on while essential-only stays in force: `agents:fire-schedules`, `agents:sweep-runs`, `approvals:expire-overdue`, `agents:seal-audit`, `agents:forget-expired` and `agents:prune-history` (`dot_cron.engine`). While they are off, scheduled agent triggers do not fire, approvals do not expire on time, the audit chain is not sealed and nothing is pruned to its retention period; stuck runs are still recovered by the always-on queue heartbeat (`SweepStuckRuns`), at most every few minutes. `/up/scheduler`, `dot:cron-status`, the Run centre, the trigger form, the approval card and email, and the privacy policy say so.

`DOT_CRON_ESSENTIAL_ONLY=false` (then `php artisan config:cache`) restores the whole schedule. `php artisan dot:cron-status` lists what runs and what is paused on this host right now.

## Is it healthy

| Check | Means |
|---|---|
| `GET /up` | PHP answers |
| `GET /ready` | Database, migrations, cache, storage and the scheduler. Use this for an uptime monitor |
| `GET /up/scheduler` | The scheduler ran recently |
| `GET /guardian/health` | The Guardian report. Needs `GUARDIAN_TOKEN` |

## Stop agents now

1. One agent: open it and pause it. Pausing beats anything waiting, including an approved action that has not run.
2. Every workflow: Security, Halt all workflows. It needs the typed confirmation and it is recorded in the audit log.
3. Everything: `php artisan down`. Queue workers and the scheduler do not work while the app is down, and a run keeps its place in the journal until `php artisan up`.

Denying a tool or changing an approval rule applies at the next tool call of a running agent, because the gate reads them live. Removing a tool from an agent's setup applies to the next published version.

## When a run looks stuck

- `waiting_approval` or `waiting_agent` is normal. Nothing is held in memory while it waits.
- A step left `executing` when a worker died is marked unknown by the sweeper. An action that may have happened is never repeated by itself.
- Runs held by the concurrency limit are released with a short delay. A queue with delayed jobs is healthy.

## Backups and restore

`agents:backup-database` writes `storage/backups/agents-YYYY-MM-DD.sqlite` with SQLite's online backup and keeps 14 copies. Those copies are on the same host as the live file. **There is no off-host copy yet**, so losing the host loses them. Until there is one, the honest recovery point is the last copy someone took off the host.

While the essential-only cron order is in force the nightly copy does not run. Two copies are still taken:

- **Before every deploy** `deploy.yml` puts the site in maintenance mode and writes `~/dot-agents-db-snapshots/pre-<mode>-<stamp>.sqlite` with SQLite's online backup API, then runs `PRAGMA integrity_check` on it. If either fails, or the snapshot comes out empty, the release stops and the site comes back up on the old code (every step of the snapshot returns its own failure, so a failed check can no longer be reported as "integrity ok"). Older snapshots are pruned only after a good one is written, and the newest five are kept, outside every web root, mode 600. The rollback tar beside it holds the code and files but no longer the live database file, which a plain copy could tear.
- **On demand** InfoDot's `backups.yml` (mode=run, then mode=verify) before every EA deploy.

A deploy also refuses to run from any branch but `main`, and stops with nothing changed if `origin/main` moved after the CI gate tested it.

Restore:

1. `php artisan down`
2. Stop the cron lines, or wait for a minute with no worker running.
3. Check the copy first: `php artisan agents:verify-restore storage/backups/agents-YYYY-MM-DD.sqlite`. It opens the copy read-only, runs SQLite's integrity check, lists the main tables with their row counts, and checks this server's `APP_KEY` can read the data. It does not touch the live file.
4. Copy it over `database/database.sqlite`. Delete any `-wal` and `-shm` files beside it.
5. `php artisan up`, then `php artisan agents:verify-audit` and `GET /ready`.

A restore loses everything after the copy, including approvals answered since. Runs that were moving at that moment resume from the journal in the copy. Check any run that had an outside effect after the copy was taken.

The restore has been tested locally only. Run it once on a copy on the host and write down how long it took.

## Audit log

Every audit row is sealed into a hash chain by `agents:seal-audit`, which runs every five minutes when scheduled work runs. It is an engine job, so under the essential-only order it is paused unless `DOT_CRON_ENGINE=true`, and rows written meanwhile wait unsealed until it runs (or `php artisan agents:seal-audit` is run by hand). `php artisan agents:verify-audit` walks the chain and names the first row that does not match. The chain shows that a row was changed or removed. It does not stop someone with write access to the database from doing so, and it does not prove who did. Retention takes the oldest entries once a person approves the purge, so after an approved purge a business's chain may start part way along. Before any purge is approved, a missing first entry is reported.

## Retention

`agents:prune-history` (schedule name `agents-prune-history`) applies `config('agents.retention')`: a finished run's words are erased after `AGENTS_RETENTION_RUNS_DAYS` (365), and the run with its journal, effects and cost lines is deleted once it is also past `AGENTS_RETENTION_USAGE_DAYS` (400). Finished workflow executions go after `AGENTS_RETENTION_WORKFLOWS_DAYS` (365), chats (the session and its messages) once nothing has been said in them for `AGENTS_RETENTION_CHAT_DAYS` (365), and failed jobs after `AGENTS_RETENTION_FAILED_JOBS_DAYS` (30). Runs still under way and runs an agent test points at are never touched. It works in chunks of `AGENTS_RETENTION_CHUNK` (200), each its own short transaction.

Status (2026-12-01): it is an engine job (`dot_cron.engine`, with `agents:forget-expired`), so while `DOT_CRON_ESSENTIAL_ONLY` is on (owner order 2026-11-27) it is skipped unless `DOT_CRON_ENGINE=true`; `retention:detect-purge-candidates` stays paused either way. While it is skipped records are kept past these periods, and the privacy policy says so, read from config when the page renders. `php artisan dot:cron-status` shows it as paused. It can be run by hand: `php artisan agents:prune-history`.

## Rotating keys

One `APP_KEY` protects stored instructions, memory, tool secrets and webhook secrets.

1. Generate a new key with `php artisan key:generate --show`.
2. On the host set `APP_PREVIOUS_KEYS` to the old key and `APP_KEY` to the new one, then clear the config cache.
3. New writes use the new key and old values still read. Keep the old key in `APP_PREVIOUS_KEYS` until every encrypted value has been written again. There is no bulk re-encrypt command yet, so keep it.
4. If the old key may have leaked, assume every secret stored with it leaked too: rotate provider keys, `FILES_PLATFORM_SECRET`, trigger secrets, API keys and social credentials as well.

API keys last 90 days and are stored hashed. A trigger's secret is shown once; to replace it, delete the trigger and make a new one.

Remove `.env.bak-secrets` from the host, and treat every rollback tarball and database snapshot as sensitive: the tarball holds `.env`, the snapshot holds the data.

## Load

Measured on a laptop with the scripted model, a throwaway SQLite file and `busy_timeout` of 15 seconds: see the readiness report. A model call happens outside any database transaction, so a slow provider does not hold the write lock.

SQLite stays in its default journal mode. WAL would let readers run during a write. The deploy no longer copies the database file in its rollback tar (it takes a consistent snapshot with SQLite's backup API, which would cope with WAL), so that is not the reason now: WAL is kept off until it has been measured on the shared host, where its `-wal` and `-shm` files and the host's file locking have not been tested under the real workers. Writes take the lock at the start of a transaction (`transaction_mode` IMMEDIATE) and wait up to 15 seconds.
