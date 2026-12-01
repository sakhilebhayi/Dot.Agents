# Enterprise readiness audit: Phase 1 baseline and remediation plan (Dot.Agents)

**Brief:** `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md` (owner, 2026-11-26).
- Run on Dot.Agents on 2026-12-01.
- Structure copied from InfoDot R-72 (`InfoDot/docs/programme/R72_ENTERPRISE_AUDIT.md`) and the Dot.Files and Dot.Design EA runs. Every finding here was measured afresh.

**What was audited:** `main` at `c5615a9`. `gh repo view` confirms `main` is the default branch. That commit is also what production runs: deploy run 46026655256 (2026-11-27, success) deployed head `c5615a9`.
- Live site: `https://agents.infodot.co.za`.
- Deploys are manual only (`deploy.yml`, `workflow_dispatch`), so merging does not deploy.

**Method:**
- Three read-only code audits in parallel:
  - security, tenancy, privacy and agent safety (prompt injection, tool use, approvals, secrets, cost controls, POPIA, audit trail);
  - functional correctness, performance, code quality, CI and deploy;
  - email, notifications, cron, UX and accessibility (code level).
- The tooling: the full PHPUnit suite, the frontend build, PHPStan, Pint, `composer audit`, `composer validate` and `npm audit`.
- Live checks from an ordinary client: headers, cookies, status codes, the SSO sign-in path, exposure probes, `/up/scheduler` and mail DNS.
- Every High finding was re-checked against the code.

**Not done in EA-0, and therefore not scored as verified:** a rendered browser pass (screenshots and an axe sweep). The UX and accessibility scores below are code-level and marked partially verified; EA-6 does the rendered pass.

Nothing in production was changed and no real data was touched. The repository is public, so exploit detail for the security findings is kept out of it, in the owner's private audit folder (`~/Dot/agents-audit-private/`).

## 1. Measured baseline

| Measure | Value | Source |
| --- | --- | --- |
| Size | 804 PHP files in `app/`, 242 PHP test files | file counts |
| PHP tests | **1,904 tests: 1,895 pass, 9 skipped**, 7,189 assertions, 35 s on SQLite. CI also runs them on PostgreSQL with a 50% coverage floor. (Run locally without `npm run build` first, 201 fail on a missing Vite manifest) | `phpunit` |
| Build | `npm run build` succeeds (app JS 24.3 KB gzip, app CSS 12.0 KB gzip) | `npm run build` |
| Static analysis | PHPStan level 5: **no errors**, with a 141-entry baseline (193 suppressed errors). Runs in `security.yml`, not in the deploy gate | `phpstan analyse` |
| Style | `pint --test` passes | `pint --test` |
| Dependencies | `composer audit`: **no advisories**. `composer validate`: valid. `npm audit`: 0 in production dependencies, 2 moderate in dev dependencies | audits |
| Live headers | CSP **enforced** and nonce-based, with `frame-ancestors 'none'`, `object-src 'none'` and a report URI. But `script-src` allows `'unsafe-eval'` and `form-action` allows any `https:` origin. HSTS 1 year without `includeSubDomains`. `X-Frame-Options: DENY`, nosniff, Permissions-Policy. Obsolete `X-XSS-Protection` still sent | `curl -I` |
| Live cookies | `dotagents-session`: secure, httponly, `samesite=lax`, 1 hour. XSRF-TOKEN: secure, lax | `curl -I` |
| Live sign-in | `/login` and `/forgot-password` 302 to `/sso/login`. `/register` 302 to `/sso/login?screen=register`. `/sso/login` 302 to InfoDot's authorize URL with state, nonce and PKCE S256 | `curl` |
| Live exposure | `.env`, `.git/config`, `storage/logs/laravel.log` and `database/database.sqlite` return 403 (host page). `vendor/*`, `composer.json` and `phpinfo.php` 404. A bogus route gets a branded 404. `/api/v1/agents` with `Accept: application/json` returns 401. **`/.well-known/security.txt` returns 404** | `curl` |
| Scheduler health | `/up/scheduler`: scheduler heartbeat 55 s old, queue heartbeat 38 s old. Green, but see F-01: the heartbeats are the only scheduled jobs that run | `curl` |
| Legal contacts | The privacy policy and terms give `privacy@`, `security@`, `legal@` and `support@dotagents.com`. **`dotagents.com` is a parked domain** (MX `park-mx.above.com`), not the business's | `dig MX dotagents.com` |
| Mail DNS (infodot.co.za) | SPF `~all` (softfail). DMARC `p=none` with no reporting address | `dig` |
| AI provider | `config/prism.php` defaults to `mock`. `R37_READINESS.md` §13: "No real AI model has been called from this code." Whether the host `.env` now sets a real provider was **not verifiable** from outside | config, docs |
| Production mail driver | Not shown in the deploy log; **not verified**. `config/mail.php` defaults to `log` and nothing refuses `log` in production (E-08) | config |

## 2. Initial scorecard (brief's weights)

| Area | Weight | Initial | Basis |
| --- | ---: | ---: | --- |
| Security and data protection | 20% | **6.5** | **No Critical. Three verified Highs.** The governed agent core is unusually strong:<br>• one default-deny tool gate in PHP, whatever the model was told;<br>• approvals built from the real arguments and hash-bound, so what was approved is what runs;<br>• taint tracking with a "trifecta" hold, outside content fenced as data;<br>• an SSRF guard with DNS pinning on web reads and custom API tools;<br>• fail-closed tenant scoping, `#[Locked]` ids, business-bound API keys;<br>• encrypted secrets, a hash-chained audit log, strict SSO.<br>Points lost at the edges of that core:<br>• SSRF through custom webhook skills (S-01);<br>• workflows started from outside escape the taint model (G-01);<br>• event triggers can loop without bound and skip the budget (G-02);<br>• two LLM paths outside the governed engine (G-03);<br>• budget checked only at run start (G-04);<br>• erasure and retention gaps for transcripts (D-01, D-02);<br>• legal and privacy contacts at a parked third-party domain and incomplete provider disclosure (D-04). |
| Functional correctness and regression stability | 15% | **5.5** | 1,895 tests green on SQLite and PostgreSQL. The run engine design is good: journal, atomic leases, idempotent effects, no blind repeat of an unknown outcome.<br>Points lost on:<br>• scheduled triggers never fire and stuck runs are never recovered, because the essential-only cron skips the engine's own jobs (F-01, F-02);<br>• approvals never expire, though the email promises they will (F-01);<br>• lost wake-ups and non-transactional writes in workflows, delegation and effects (F-03 to F-06);<br>• the legacy skill API returns template and random output (F-07);<br>• the product has never been run against a real model (F-12). |
| UX/UI quality and usability | 15% | **6.5** (partially verified, code level) | One design system (DESIGN.md, dot-ui, Signal tokens) across most of the app, with good empty and loading states.<br>Points lost on:<br>• bell notifications that cannot be opened (U-02);<br>• password, 2FA and email-change forms shown to SSO-only accounts (U-03);<br>• the Social area still on the legacy palette with no page heading (U-04);<br>• no rendered pass done yet. |
| Accessibility | 10% | **6.0** (partially verified, code level) | Landmarks, skip link, focus-visible, reduced motion, trapped drawers and modals, alt text and button names are in place.<br>Points lost on:<br>• form errors not tied to their fields (A-01);<br>• control borders at about 1.9:1, below the 3:1 for non-text contrast (A-02);<br>• no accessibility tooling or CI check at all (A-03). |
| Email and notification reliability | 10% | **4.0** | Delivery code is sound: queued, guarded so an SMTP failure never 500s a request, de-duplicated.<br>But:<br>• budget warnings, "your approval was answered" and the agent's "message a team member" tool write to a table no screen reads (E-01);<br>• a failed run, a failed webhook trigger or a contract breach tells no person (E-02);<br>• a skill-approval listener throws on every call (E-04);<br>• five email links 404 (E-05);<br>• no plain-text parts, off-brand templates, no security notifications (E-07, E-09);<br>• production mail driver unverified (E-08). |
| Performance and scalability | 10% | **6.0** | Correct SQLite locking (`busy_timeout` 15 s, `IMMEDIATE` transactions), good indexes on the hot paths, bounded lists.<br>Against that:<br>• no WAL while chat polls every 1.5 s and runs every 3 s, with sessions and cache in the same file (P-01);<br>• no retention on the fastest-growing tables (P-02);<br>• web-request run kicks hold a PHP process up to 25 s on a shared host (P-03);<br>• the only load test ran on a laptop with the scripted model. |
| Code quality and architecture | 10% | **6.5** | The new run, tool and workflow code is small and coherent; PHPStan and Pint pass.<br>Points lost on:<br>• the architecture size test is a loose ratchet with stale names (Q-01);<br>• a large legacy governance and skills layer, partly dead (Q-02);<br>• PHPStan is not in the release gate (Q-03);<br>• docs that contradict production (Q-04). |
| Infrastructure and operational reliability | 10% | **4.5** | Strong crontab writer (flock, verified read-back), smoke checks with a debug-page probe, `APP_DEBUG` forced off, scheduler watchdog.<br>Points lost on:<br>• `server-logs.yml` prints log tails into public Actions logs (O-01);<br>• the deploy is not pinned to the commit CI tested (O-02);<br>• the pre-migration backup is a hot `tar` of a live SQLite file, and the nightly backup is paused (O-03);<br>• the watchdog stays green while every engine job is skipped (F-01). |
| **Weighted total** | 100% | **5.8 / 10** | |

**Gate:** no Critical finding is open, so the score stands. The brief requires every High to be resolved before the target can be claimed.

**Accepted owner decisions** (recorded, not scored as defects in themselves):
- **Cron:** every platform runs only essential jobs (email and notification) until the ecosystem is built.
  - Here `config/dot_cron.php` has an empty `essential` list. Measured against the letter of the order that is consistent: none of the scheduled jobs sends mail.
  - But on this platform the scheduler is the agent engine itself: `agents:fire-schedules`, `agents:sweep-runs`, `approvals:expire-overdue` and `agents:seal-audit` are all skipped. That is scored as F-01 and needs an owner decision (section 6).
  - The queue workers (`queue:work` and the `agent-steps` worker) are separate crontab lines and keep running, so interactive runs, answered approvals, webhooks, the API and knowledge indexing work.
- **Backups:** nightly backups are paused. InfoDot's `backups.yml` (mode=run, then mode=verify) is the pre-deploy backup for every EA deploy.
- **Branch protection** is the owner's call.

## 3. Findings register

Severity follows the brief. IDs E-03 and U-01 are not used: they were merged into F-01 and D-04. "Owner" marks an item that needs the owner's access, credentials, DNS or a decision.

### Security and agent safety
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| S-01 | **High** | Custom webhook skills call the tenant's URL with raw HTTP: no SSRF guard, redirects followed, no address pinning. The shared host's internal services are reachable | `app/Skills/WebhookSkill.php:39-45`; `CustomSkillManager.php:26`; private file |
| G-01 | **High** | Workflows started by a webhook or the API are not marked as outside content, so the tainted-run downgrade and the trifecta hold never apply to them (single-run webhooks and API runs are tainted correctly) | `WorkflowConductor.php:26-44`; `StepStarter.php:46`; `RunTaint.php:29`; private file |
| G-02 | **High** | Event triggers can start work that raises the same event again (`workflow.finished`, `run.failed`), with no origin marker, depth limit or budget check at workflow start: an unbounded loop limited only by a per-minute rate | `WorkflowSettlement.php:108`; `BusinessEvents.php:18`; private file |
| G-03 | Medium | Two model paths sit outside the governed engine: the legacy skills API (no tool gate, taint, approvals or run limits) and social auto-replies (public messages sent to the model unfenced, replies marked sent) | `ExecuteSkillAction.php`; `ConversationContinuationService.php:52-100` |
| G-04 | Medium | The business's monthly budget is checked only when a run starts; long runs, delegations and resumed approvals keep spending past it | `StartRunAction.php:104-106`; `RunGuard.php` |
| G-05 | Low | A tenant's certification audit writes onto shared catalogue agent rows, changing what every tenant sees | `DWCAAuditService.php:60` |
| G-06 | Low | Approval events, run steps and decision logs have no update or delete guard (the audit log does) | models |
| S-02 | Low | SafeHttp's size cap trusts `Content-Length` only; the IPv6 pin form may fall back to fresh DNS (suspected) | `SafeHttp.php:32,38` |
| S-03 | Low | The trigger webhook's `Idempotency-Key` is not covered by the signature, so a captured request can be replayed in the 5-minute window | `TriggerWebhookController.php:30` |
| S-04 | Low | Live headers: `'unsafe-eval'` in `script-src`, `form-action` open to any `https:`, HSTS without `includeSubDomains`, obsolete `X-XSS-Protection`. `SESSION_SECURE_COOKIE` is absent from `.env.example` (the live cookie is secure) | `curl -I`; `config/session.php:172` |
| S-05 | Low | No `security.txt` (other fleet hosts serve one) and no root `SECURITY.md` | live 404 |
| S-06 | Low | Unused `WebhookService` uses raw HTTP and stores response bodies; delete it or move it onto SafeHttp | `Services/Infrastructure/WebhookService.php` |

### Data protection and privacy (POPIA)
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| D-01 | Medium | Erasure pseudonymises the user and deletes memory, but keeps chat messages, run input and output, step payloads and approval notes, still linked by user id. Anonymised emails use the third-party `deleted.dotagents.com` | `EraseUserDataAction.php:30-64` |
| D-02 | Medium | Prompts, history, memory and tool results go to the model provider as they are: no PII minimisation, no per-business record of provider or region choice | `ModelTurn.php:24-30` |
| D-03 | Medium | Any member of a business, Viewer included, can open or post into a colleague's agent chat by changing the session id | `AgentChat.php:23,55,62-65`; private file |
| D-04 | **High** | The privacy policy and terms give `@dotagents.com` for privacy/DPO, security, legal and support, and say the platform is at "dotagents.com". That domain is parked by a third party, so data-subject requests and breach reports cannot reach the business. The policy names only OpenAI, while the default model is Anthropic and Gemini is offered; the s72 transfer text names no destination or basis; it lists Redis (not used) and promises DPAs, a DPO and 7-year audit retention that the code does not match (730 days) | `policy.blade.php:72,155,182,199,255,287,315-317`; `terms.blade.php:99,221-223`; `dig MX dotagents.com` (**Owner**: approve wording and the right addresses) |
| D-05 | Medium | No retention on agent runs, run steps (full message payloads), effects, usage events, workflow tables or failed jobs; the retention purge covers 5 legacy models and needs platform-admin approval | `DetectRetentionPurgeCandidates.php:36-41` |

### Functional correctness
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| F-01 | **High** | The essential-only cron skips the engine's own scheduled jobs: scheduled triggers never fire (the Run centre still lists them as upcoming), approvals never expire (the approval email promises they will), the audit chain is never sealed, expired memories are not deleted. `/up/scheduler` stays green because the heartbeats are kept | `routes/console.php:42-47`; `config/dot_cron.php:19`; `EssentialCron.php:22-35`; `approval-requested.blade.php:44` (**Owner**: decide) |
| F-02 | **High** | Recovery of stuck runs lives only in the paused sweeper: a run whose worker or web kick dies stays QUEUED or RUNNING forever | `RunSweeper.php:29-40`; `RunKick.php:31-41` |
| F-03 | Medium | Lost wake-up in workflows: a child finishing while another pass holds the advance lock is never seen again (High while the sweeper is paused) | `WorkflowConductor.php:68-88` |
| F-04 | Medium | Lost wake-up in delegation: a parent can be left WAITING_AGENT with nothing to resume it; the sweeper does not cover that state | `DelegationReturn.php:31-34`; `RunStepper.php:93,119` |
| F-05 | Medium | An effect is marked DONE before its tool-result step is journaled, without a transaction; the same pattern in approval decisions | `ToolExecutor.php:96-100`; `ApprovalDecision.php:42-56` |
| F-06 | Medium | Approval expiry writes `expired` unconditionally and can overturn an approval a person has just claimed | `ExpireOverdueApprovals.php:29-35` |
| F-07 | Medium | The legacy skill API returns template or heuristic output, never a model; SEO scores include `rand(0,20)` | `SeoScoringHelper.php:103`; `app/Skills/*` |
| F-08 | Low | The concurrency limit is check-then-act | `RunStepper.php:158-162` |
| F-09 | Low | Webhooks without an `Idempotency-Key` dedupe identical bodies forever; `run_count` is read-modify-write | `TriggerWebhookController.php:31`; `TriggerFirer.php:40` |
| F-10 | Low | Journal sequence is max+1 outside a transaction | `Journal.php:17` |
| F-11 | Low | Social webhooks other than Facebook answer 200 and drop the payload | `SocialWebhookController.php:38-44` |
| F-12 | **High** | No real model has ever been called from this code: every model path was tested with a scripted stand-in. The core business workflow is unproven in production | `R37_READINESS.md:13,155,177` (**Owner**: provider key and budget) |

### Email and notifications
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| E-01 | **High** | Budget warnings, "your approval was answered", the agent tool "Message a team member" and billing notices write to Laravel's `notifications` table, which no screen reads; the bell reads a different table. The agent is told "Sent", the person sees nothing | `NotificationBell.php:18-29`; `NotifyMember.php:46-48`; `BudgetNotification.php:14` |
| E-02 | **High** | A failed run, a failed webhook trigger or a run-contract breach notifies no person; drift alerts depend on a paused job | `RunFinisher.php:64-74`; `HandleAgentTaskFailed.php:20-52`; `TriggerFirer.php:35-36` |
| E-04 | Medium | `SendApprovalNotification` is also bound to `SkillApprovalRequested` but type-hinted for the other event: every skill approval queues a job that fails three times | `SendApprovalNotification.php:22,63` |
| E-05 | Medium | Five email links are not routes and 404: `/docs`, `/billing/upgrade`, `/billing/invoices/{id}`, `/billing/reactivate`, `/security/events/{id}` | `WelcomeEmail.php:39` and others |
| E-06 | Medium | Email templates send people to `@dotagents.com` addresses (see D-04) | `emails/welcome.blade.php:81,88` and others |
| E-07 | Medium | No plain-text part on any HTML mailable; templates are off-brand (purple header, emoji) with a 2.4:1 footer | `resources/views/emails/*` |
| E-08 | Medium | Mail defaults to `log` and nothing refuses `log` in production; full messages (claim codes, invitation and approval links) would then land in `laravel.log`, which `server-logs.yml` prints (O-01) | `config/mail.php:17` (**Owner**: confirm host `MAIL_*`) |
| E-09 | Medium | No security notifications: new or revoked API key, member removed, new sign-in. A security-alert email exists but is never sent | `ApiKeyManager`; dead `SecurityAlertEmail` |
| E-10 | Low | Approval mail goes to one reviewer with no backup; failed mail after 3 tries alerts nobody; no preferences; `after_commit` off on every queue connection; `.env.example` says `QUEUE_CONNECTION=redis` | `ApprovalDesk.php:85-100`; `config/queue.php:44-84` |

### UX/UI and accessibility
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| U-02 | Medium | Bell notifications have no link (`action_url` stored but not rendered), so "Needs your answer" cannot be opened from the bell | `notification-bell.blade.php:11-21` |
| U-03 | Medium | SSO-only users are offered password, 2FA and email-change forms; a local email change desyncs from InfoDot, and the provisioner matches users by email | `profile/show.blade.php:6-16`; `AgentsProvisioner.php:27` |
| U-04 | Medium | The 7 Social views use the legacy light palette inside the Signal shell and have no page heading | `resources/views/livewire/social/*` |
| U-05 | Low | Two identical platform layouts invite drift | `layouts/platform.blade.php`, `components/layouts/platform.blade.php` |
| A-01 | Medium | 54 `@error` blocks, no `aria-describedby` or `aria-invalid`: errors are not tied to their fields | views |
| A-02 | Medium | Input, select and button borders use `--control` at about 1.9:1 in both themes (WCAG 1.4.11 needs 3:1) | `signal.css:15,49,127,144,376` |
| A-03 | Medium | No accessibility tooling (axe, Playwright, Dusk) and no check in CI | `package.json`; `test.yml` |
| A-04 | Low | The decision-detail sheet is a dialog without a focus trap or return focus | `decision-log-viewer.blade.php:87-93` |
| A-05 | Low | About 34 table headers have no `scope` | lead pipeline, scorecard, billing, usage views |

### Performance and scalability
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| P-01 | Medium | No WAL, so readers block during writes; sessions and cache share the database file; chat polls every 1.5 s and runs every 3 s | `config/database.php:40-46`; `agent-chat.blade.php:47` |
| P-02 | Medium | See D-05: the fastest-growing tables have no retention | |
| P-03 | Medium | A web request's run kick holds a PHP process up to 25 s, and one model call inside it can take 120 s, against the shared host's process limit | `RunKick.php:29-36`; `config/agents.php:12,24` |
| P-04 | Low | Knowledge search is OR `LIKE '%term%'` and ranks only the first 300 rows by insertion order | `KnowledgeRetriever.php:40-48` |
| P-05 | Low | Queue `--timeout=90` equals `retry_after=90`, so a long job can run twice; effects scanned by status and time with no index | `deploy.yml:459`; `config/queue.php:43` |
| M-01 | Medium | The only load figures were measured on a laptop with the scripted model; none on the host or with a real provider | `R37_READINESS.md:134-144` |

### Code quality
| ID | Sev | Finding |
| --- | --- | --- |
| Q-01 | Medium | The architecture size test does not enforce the README's limits: 16 services exceed 200 lines, the allowance is 21, and its list names services that no longer exist while new offenders slip through (`ServiceSizeLimitsTest.php:44-79`) |
| Q-02 | Medium | A large legacy governance and skills layer (21 governance services, legacy skills) is dead or feeds only paused jobs, beside the new engine |
| Q-03 | Low | PHPStan (level 5, 141-entry baseline) runs only in `security.yml`, not in the deploy gate; comments cite stale counts and archived docs |
| Q-04 | Low | `.env.example` uses pgsql and Redis while production is SQLite with no Redis; the deploy header and runbook describe the cron and backups as they were before essential-only; two copies of the runbook |

### Operations and CI
| ID | Sev | Finding |
| --- | --- | --- |
| O-01 | **High** | `server-logs.yml` prints the last 120 lines of the newest `storage/logs/*.log` into the Actions log of this **public** repository, with no `permissions:` block. `server-inspect.yml` prints the home-folder listing, `.env` key names, process arguments and cron lines (`server-logs.yml:52-62`; `server-inspect.yml:58-104`) |
| O-02 | **High** | The deploy is not pinned to the commit CI tested: CI and the asset build use the dispatched ref, the host runs `git reset --hard origin/main` at that moment, and nothing refuses a non-main ref (`deploy.yml:52-61,98-121,278-281`) |
| O-03 | **High** | The pre-migration backup is a hot `tar` of the live folder, SQLite file included, taken before maintenance mode while workers write; no `.backup` or `VACUUM INTO`, no integrity check; the nightly online backup is paused and there is no off-host copy (`deploy.yml:184-188,279`; `routes/console.php:85`) |
| O-04 | Medium | No automatic rollback; a failed deploy leaves the site down until a manual restore (`deploy.yml:242`) |
| O-05 | Medium | `test.yml`, `security.yml`, `set-guardian-token.yml`, `server-logs.yml` and `server-inspect.yml` declare no `permissions:`; `Dependency-Check_Action@main` is unpinned |
| O-06 | Medium | Gates: PHPUnit on SQLite (`:memory:`, sync queue) and PostgreSQL, 50% coverage floor, Pint and `composer audit`. Missing from the deploy gate: PHPStan, `npm audit`, accessibility and E2E |
| O-07 | Low | `GUARDIAN_TOKEN` travels on the ssh command line, so it appears in the host's process list (`set-guardian-token.yml:83-87`) |
| O-08 | Medium | The `agent-steps` worker has no heartbeat of its own; `/up/scheduler` proves only the main worker and the scheduler tick |

## 4. Verified sound (positive evidence)

**Tool gate and least privilege**
- Default deny in PHP: unknown, ungranted, unconnected and business-denied tools are refused, and the Assist level never writes. Ceilings always go to a person; business rules can only add a person (`ToolGate.php:32-127`).
- Only permitted tools are offered to the model (`ToolRuntime.php:41-54`). Arguments are strictly validated: unknown keys refused, types, enums, lengths and ranges checked (`ToolArguments.php:20-70`).

**Approvals**
- The approval card is written by the system from the real arguments, kept apart from the model's words (`ApprovalCard.php:20-36`).
- A SHA-256 hash of tool, version and arguments is checked just before running; edits are re-validated and re-hashed; only one answer can win; high and critical risk need a second person, and the starter cannot approve their own high-risk work (`ActionHash.php`; `ApprovalDecision.php:85-122`; `ToolRuntime.php:73-93`).

**Prompt injection**
- Tool results, memory, workflow inputs and webhook payloads are fenced as marked data, with tag-closing attempts escaped (`PromptAssembler.php:20-24,82`).
- Tainted runs need a person for any change, and the trifecta rule holds data-reading plus outbound calls (`ToolGate.php:76-84,114-117`). Memory written from tainted runs is only proposed; secrets are refused (`RememberFact.php`).

**Effects and runs**
- Idempotency key per call with a unique index; uncertain outcomes are never repeated unless the tool is safe to repeat (`ToolExecutor.php:35,96-115`).
- Atomic run lease (`RunLease.php:15-20`). Per-run limits checked against the database before every step (`RunGuard.php`). Delegation depth 3 with cycles refused. Test runs simulate writes.
- The scripted model can never be bound in production (`AgentServiceProvider.php:45`).

**SSRF**
- Web reads, custom API tools and knowledge websites go through `UrlGuard` and `SafeHttp`: private and odd numeric addresses blocked, DNS pinned, every redirect re-checked, host fixed against placeholders (`UrlGuard.php`; `ReadWebPage.php:44-62`; `CustomApiTool.php:85-89`).

**Tenancy**
- The organisation scope throws when no business is in context; context follows jobs and Livewire updates (`HasOrganizationScope.php`; `TenantContext.php`; `AppServiceProvider.php:47`). Ids are `#[Locked]` on most components; Livewire actions are default-deny for viewers.
- API keys are bound to one business with enforced abilities and a membership re-check (`OrganizationContextMiddleware.php`; `EnforceTokenAbility.php`).

**Secrets and audit**
- Encrypted casts and `$hidden` on trigger secrets, tool and skill headers, run input and output, effects, steps and memory; the webhook secret is shown once; exports leave secrets out (`AgentPackage.php`).
- The audit log is hash-chained and cannot be updated or deleted.

**SSO and webhooks**
- RS256 only; issuer, audience, nonce and lifetime checked; PKCE S256; one-time state; local sign-in refused, passkeys included (`TokenVerifier.php`; `RefuseLocalSignIn.php`). Verified live.
- Trigger webhooks: HMAC over timestamp and body, 5-minute window, 64 KB cap, `hash_equals`, throttle. Meta and Stripe signatures fail closed.

**Operations**
- Crontab writer with flock, retried read and verified read-back; deploy forces `APP_DEBUG=false`, smoke-tests for a debug page and probes the app folder; `permissions: contents: read` on deploy; scheduler watchdog; branded error pages.
- The nightly backup, when it runs, uses SQLite's online backup API (`BackupSqliteDatabase.php:54`).

## 5. Remediation plan

One PR per phase, each merged on green CI with the owner's go-ahead. Deploys:
- one at a time, never overlapping another Dot deploy;
- each preceded by InfoDot `backups.yml` for this app: mode=run, then mode=verify.

Phases run in the brief's priority order. Every fix carries a regression test, and each phase re-runs the full suite and checks that its fix adds no new problem (the Dot.Design lesson: a lock fix must not break concurrent saves). Design work in EA-6 goes through the installed design skills and ends with the Impeccable check.

| Phase | Scope | Findings |
| --- | --- | --- |
| **EA-1 Agent safety and security** | Webhook skills through `SafeHttp` with `UrlGuard` at save time. Taint stored on workflow executions (webhook, event, email, API) and carried into every step. Event-origin marker and depth on executions and runs, refusing to fire from event-originated work, plus a budget and quota check at workflow start. Business budget checked in `RunGuard` before every step. Bring the skills API and social replies under the gate, fencing and limits, or retire them. Lock the chat session id and restrict other people's chats. Webhook replay: sign the idempotency key. SafeHttp streaming cap and IPv6 pin. Immutability guards on approval events, steps and decision logs. Tighten CSP (`form-action`, `unsafe-eval` if Livewire allows), HSTS. `security.txt` and `SECURITY.md`. Remove `WebhookService` | S-01 to S-06, G-01 to G-06, D-03 |
| **EA-2 Privacy and POPIA** | Draft the privacy policy and terms for the owner's approval: real contact addresses on infodot.co.za, every model provider by name with its country and s72 basis, the other Dot services, retention periods that match the code. Erasure that also removes or anonymises messages, run input and output, step payloads and approval notes. Retention for runs, steps, effects, usage, workflow tables and failed jobs (Prunable, behind the cron decision). An optional PII-minimisation step before the provider. SSO-only profile page: hide password, 2FA and email change; email read-only and synced from the ID token | D-01, D-02, D-04, D-05, E-06, U-03 |
| **EA-3 Engine reliability** | With the owner's decision, add the engine jobs (`agents-fire-schedules`, `agents-sweep-runs`, `approvals:expire-overdue`, `agents-seal-audit`) to `essential`, and make `/up/scheduler` report them. Close the lost wake-ups in workflows and delegation; journal the tool result and the effect in one transaction; conditional approval expiry; atomic concurrency limit and sequence; webhook dedupe window. A heartbeat for the `agent-steps` worker | F-01 to F-06, F-08 to F-10, O-08 |
| **EA-4 Communication** | One notification surface: the bell reads (or is fed by) every in-app notification, with working links and mark-read. Notify a person on run failure, webhook failure, contract breach and budget limit. Fix the skill-approval listener. Real routes for, or removal of, the five dead email links. Plain-text parts and on-brand templates. Security notifications (API key created or revoked, member removed). Preflight fails on `log` mail in production; mail bodies redacted from logs. With the owner's go-ahead, one controlled test send | E-01, E-02, E-04, E-05, E-07 to E-10, U-02 |
| **EA-5 Deploy, database and backup safety** | Remove the log tail from `server-logs.yml` (or write it to a private artifact) and trim `server-inspect.yml`. Pin the deploy to the CI-tested SHA and refuse non-main runs. Consistent backup inside maintenance mode (`VACUUM INTO` or `.backup`, then `PRAGMA integrity_check`). `permissions:` blocks; pin actions. Queue timeout below `retry_after`. Measure WAL against the shared-host constraint and move sessions and cache off the main file if it helps. Measure response times and concurrency on the host | O-01 to O-07, P-01, P-03, P-05, M-01 |
| **EA-6 UX and accessibility** | Rendered pass at 1440, 768 and 390 px in both themes, with an axe sweep and a keyboard walk. Error association on every form field; control borders to 3:1 at the token; focus trap on the decision sheet; table `scope`. Social views onto the Signal system; one platform layout. Wire the axe sweep into CI | U-04, U-05, A-01 to A-05 |
| **EA-7 Code quality and CI** | Tighten the architecture test to the README's limits with a falling allowance; retire the dead legacy layer (or the legacy skills API, F-07). PHPStan, `npm audit` and accessibility in the deploy gate; shrink the baseline. Knowledge search ranking. Reconcile `.env.example`, the deploy header and the runbook with production | Q-01 to Q-04, F-07, F-11, P-04, O-06 |
| **EA-8 Independent re-score** | Three fresh reviewers who did not do the work, on the merged result. Fix what they find. Write `docs/programme/EA_FINAL_REPORT.md` with the Phase 12 scorecard and the Phase 13 deliverables | all |

## 6. Owner items (not done here)

| Item | Exact action |
| --- | --- |
| Engine cron | Decide whether `agents-fire-schedules`, `agents-sweep-runs`, `approvals:expire-overdue` and `agents-seal-audit` run as a recorded exception to the essential-only order. Without it, scheduled agents never run, approvals never expire and stuck runs are never recovered (F-01, F-02) |
| AI provider | Set `AI_PROVIDER` and a provider key on the host with a monthly budget, then approve one watched real run (F-12) |
| Legal contacts | Give the real privacy, security, legal and support addresses (on infodot.co.za or another domain the business owns) and approve the redrafted policy and terms (D-04) |
| Mail | Confirm the host `MAIL_*` (copy InfoDot's, as for Dot.Files and Dot.Design) and approve one test send to an address you name (E-08) |
| DMARC | Move `_dmarc.infodot.co.za` from `p=none` to `p=quarantine` with a `rua` address once mail is confirmed; tighten SPF from `~all` to `-all` |
| Retention | Approve retention periods for runs, steps and transcripts, and whether the purge runs under the cron exception (D-05) |
| Server logs workflow | Approve removing the log tail from `server-logs.yml` (EA-5); until then, avoid running it |
| Branch protection | Your call; not changed |
| Screen reader | A manual VoiceOver or NVDA pass by a person (none can be driven here) |
