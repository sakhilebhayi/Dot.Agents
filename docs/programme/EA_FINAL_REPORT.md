# Enterprise readiness audit: final report (Dot.Agents)

**Brief:** `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md` (owner, 2026-11-26). Baseline: `docs/programme/EA_ENTERPRISE_AUDIT.md` (EA-0, 2026-12-01).
Owner instruction, 2026-12-01: "go ahead with EA-1 and continue until everything is done."

## 1. Executive summary

| | |
| --- | --- |
| Baseline (EA-0, `c5615a9`) | **5.8 / 10**, no Critical, 12 High |
| Independent re-score (EA-8, `a9a332c`) | **7.2 / 10**, scored by three reviewers who did none of the work |
| After the re-score | Their two new Highs (N-01, F-N1) and 25 smaller findings fixed and retested in EA-8 (#69). Not re-scored again |
| Target | 9.5–10. **Not reached**, and not claimed |
| Live | `19e377b` (EA-8 included) deployed 2026-12-01 (run 46726460116), after InfoDot `backups.yml` run + verify. The first deploy of the audit work was `a9a332c` (run 46718921144) |

**Why the target is not reached.** Three things hold the score down, and none of them can be fixed in code alone:

1. **F-12: no real AI model has ever been called from this code.** Every model path is tested against a scripted stand-in. The core product workflow is unproven in production until the owner sets a provider key and a budget and watches one real run.
2. **F-01: the engine's own scheduled jobs are paused** by the owner's essential-only cron order. Scheduled triggers never fire, approvals never expire, the audit chain is not sealed, retention does not run. The platform now says so everywhere it matters, and one line in the host `.env` (`DOT_CRON_ENGINE=true`) turns them on.
3. **No off-host backup**, and no load figure for the production engine (SQLite on a shared host) with a real provider.

## 2. Phases delivered

| Phase | PR | What it closed |
| --- | --- | --- |
| EA-0 audit and plan | #61 | Baseline 5.8, findings register, plan |
| EA-1 agent safety and security | #62 | SSRF in webhook skills; taint for workflows started from outside; event-trigger loops; per-step business budget; chat isolation; webhook replay; SafeHttp caps; immutable governance records; CSP `form-action`; `security.txt` |
| EA-2 privacy and POPIA | #63 | Legal contacts on a parked third-party domain replaced; policy names every model provider and the s72 basis; erasure covers chats, run I/O, step payloads, approval notes; retention command; optional PII redaction; SSO-only profile |
| EA-3 engine reliability | #64 | Engine jobs behind `DOT_CRON_ENGINE` with honest UI; stuck-run recovery from the always-on heartbeat; lost wake-ups; effect/journal transaction; approval expiry race; agent-steps heartbeat |
| EA-4 communication | #66 | One notification surface; failure, breach and budget alerts; dead email links; shared email layout with plain text; `/ready` mail check; security notices; after-commit dispatch |
| EA-5 deploy and backup safety | #65 | No log lines in public Actions logs; deploy pinned to main and the CI-tested commit; consistent SQLite snapshot inside maintenance mode; `permissions:` blocks; token off argv |
| EA-6 UX and accessibility | #68 | Error association, 3:1 control borders, axe sweep in CI (204 states, 0 violations), focus traps, table scopes, Social pages on Signal, rendered pass |
| EA-7 code quality and CI | #67 | Size ratchet with per-file ceilings; dead legacy code removed; PHPStan, composer validate and npm audit in the deploy gate; baseline 189 → 99; a real policy bug found |
| EA-8 independent re-score and fixes | #69 | Re-score by three fresh reviewers; their findings fixed |

## 3. Final scorecard (Phase 12)

Scores are the independent reviewers' scores on `a9a332c`. EA-8 fixed their findings afterwards; those fixes are retested by the suite but were not re-scored, so the scores below are not raised for them.

| Area | Weight | Initial | Final | Status | Evidence |
| --- | ---: | ---: | ---: | --- | --- |
| Security and data protection | 20% | 6.5 | **7.2** | Fixed and retested; N-01 found and fixed after scoring | Each EA-1/EA-2 fix read end to end; full suite; a probe test that confirmed N-01 |
| Functional correctness | 15% | 5.5 | **6.5** | Partially verified: blocked by F-12 (no real model) and F-01 (owner cron order) | 2,028 tests green; engine race tests fail on the old code |
| UX/UI quality | 15% | 6.5 | **7.6** | Verified at 1440, 768 and 390 px in both themes | Reviewer's own render pass plus the axe sweep screenshots |
| Accessibility | 10% | 6.0 | **8.3** | Verified by automation and scripted keyboard tests; no screen-reader pass | axe 136 states, 0 violations; contrast computed from tokens |
| Email and notifications | 10% | 4.0 | **8.0** | Verified in code and tests; production mailer is `smtp` (server-inspect, 2026-12-01); no controlled test send yet | Mailable link test, after-commit rollback test, alert de-dup tests |
| Performance and scalability | 10% | 6.0 | **6.0** | Not tested on the host | No WAL, one SQLite file for everything, no host or provider measurement |
| Code quality and architecture | 10% | 6.5 | **7.5** | Verified | PHPStan, Pint, `composer validate --strict`, size ratchet all green and gating deploy |
| Infrastructure and operations | 10% | 4.5 | **6.5** | Verified; F-N1 found and fixed after scoring | Workflows read in full; host scripts pass `bash -n`; snapshot verified against a garbage and a real file |
| **Weighted total** | 100% | **5.8** | **7.2** | | |

**Gate.** No Critical is open. Of the 12 baseline Highs, 9 are fixed in code and retested. Three remain, and each needs the owner:

| High | Why it is still open | Owner action |
| --- | --- | --- |
| F-12 no real model | Code complete, never run against a provider | Provider key + budget, then one watched run |
| F-01 engine jobs paused | Owner's cron order; code is ready | `DOT_CRON_ENGINE=true` in the host `.env`, then `php artisan config:cache` |
| D-04 legal wording | Code and contacts fixed; wording is a legal decision | Read and approve the policy and terms; confirm the three mailboxes are answered |

The re-score's two new Highs are fixed in EA-8: N-01 (cross-tenant scorecard) and F-N1 (a failed pre-deploy snapshot reported as success). The 2026-12-01 deploy produced a real 3.1 MB snapshot with a passing integrity check, so F-N1 did not bite in practice.

## 4. Security and agent safety (Phase 2)

**Verified sound** (independent reviewer, end to end):
- default-deny tool gate in PHP; only permitted tools offered to the model; strict arguments;
- approvals written from the real arguments and hash-bound, re-checked just before execution; one answer wins; high risk needs a second person;
- taint on every run and workflow step started from outside (webhook, event, email, API, social), carried through delegation; the trifecta hold;
- event-started work never raises another event; budget checked at workflow start and before every step; delegation depth 3;
- SafeHttp for every tenant-supplied URL: address checks including NAT64/6to4/site-local, DNS pinned, no redirects followed, size cap on chunked bodies;
- fail-closed tenant scope; server-set Livewire ids locked; chats visible to their author and the business's owners and admins only;
- encrypted secrets; no secrets in exports; the log mail transport records recipients and subject only;
- hash-chained audit log; approval events, run steps and decision logs guarded against edits;
- SSO strict (RS256, nonce, PKCE, one-time state); local sign-in refused; the accessibility sign-in helper absent in production (live 404).

**Open:** N-02 (Medium): social auto-replies call the model outside the run budget and the usage ledger. Replies are fenced and held for approval unless the agent is autonomous. Trifecta protection relies on tenants flagging custom tools that read sensitive data.

**POPIA.** The policy names Anthropic, OpenAI and Google with their countries and the s72 basis. Contacts are on infodot.co.za. Erasure covers what a person authored, and since EA-8 it no longer erases trigger-started business runs. Retention periods are in config and the policy, and the page says at render time whether automatic deletion is paused. The optional PII redaction is off by default and is the business's choice.

## 5. Functional testing and regression (Phase 3)

- **Suite:** 1,904 tests at baseline; 2,070 after EA-8, all green on SQLite and PostgreSQL in CI.
- **Engine races:** regression tests for lost wake-ups (workflows, delegation), effect/journal atomicity, approval claim vs expiry, capacity lock and journal sequence. Each fails on the old code.
- **Not verified:** any run against a real model (F-12); scheduled triggers in production (F-01).

## 6. UX/UI (Phase 4)

Social pages moved onto the Signal system; rendered-pass defects fixed (Leads overflow at 390 px, inbox on phones, tab counts, empty states). Paused work is disclosed on the Run centre (Scheduled and Running tabs), the trigger form, the approval card and email, and the policy. Small copy fixes followed in EA-8. Evidence is in `docs/programme/ea6-screens/`.

## 7. Accessibility (Phase 5)

The axe sweep (`npm run a11y`, WCAG 2.2 A/AA) runs signed in, in CI, over 34 pages and states at three widths in both themes: 0 violations. Form errors are tied to their fields. Control borders are 3.1–4.0:1. Focus is trapped and returned in the decision sheet and the mobile drawer. Table headers are scoped. **Remaining:** a manual screen-reader pass, 200%/400% zoom and text spacing, and keyboard use of the drag-based workflow canvas.

## 8. Email (Phase 6) and notifications

The email inventory is 10 mailables plus the Jetstream invitation, all on one layout with plain-text parts. The link test fails the suite if any email link stops resolving. Production mail is `smtp`. There is one bell per business, with same-origin links and mark read. Run, trigger, breach and budget alerts are de-duplicated and silent for test runs. Failed mail jobs alert owners in the bell. Security notices go out for API keys created or revoked and members removed. **Remaining:** one controlled test send (owner), DMARC `p=none` (owner, DNS).

## 9. Performance and scalability (Phase 7)

Improvements: queue `retry_after` above the worker timeout; knowledge search ranked before its cap; chat limited to the latest 200 messages; retention code in place. **Open:** P-01, no WAL, and sessions, cache and locks share the database file. P-03, a web request can hold a PHP process for a run kick. M-01, no measurement on the host or with a real provider. These need a measured test on the shared host, not more code.

## 10. Code quality (Phase 8)

PHPStan level 5 with the baseline down from 193 to 98 suppressed errors. Pint passes. `composer validate --strict` passes. The size ratchet holds 11 named services with fixed ceilings; no controller or Livewire component is over its limit. Dead legacy code was removed. The legacy skills API says it is heuristic. **Open:** about 22 DTOs with no references stay, because a weak architecture test requires them; the legacy DIS, MEGA V2 and DWCA jobs are still scheduled (and paused).

## 11. Infrastructure and operations (Phase 10)

Deploy refuses any ref but main and stops if `origin/main` moved after CI tested it. A consistent SQLite snapshot is taken inside maintenance mode and its integrity is checked, and the release stops if that fails. The CI gate deploy runs covers PHPUnit (SQLite and Postgres), Pint, PHPStan, composer validate and audit, npm audit and axe. Every workflow has `permissions: contents: read`. No log lines go into the public Actions logs. The crontab writer uses flock with a verified read-back. Health endpoints: `/up`, `/ready` (with a mail check), and `/up/scheduler` (scheduler, queue and agent-steps heartbeats, plus the engine status). **Open:** no off-host backup; the nightly backup is paused; there is no automatic rollback (a documented choice).

## 12. Automated testing and CI/CD results

CI on every phase PR was green, including the axe job. Two production deploys, each after an InfoDot `backups.yml` run + verify (`agents-20261201-184634`, then `agents-20261201-192620`, integrity ok): `a9a332c` (snapshot 3.1 MB, integrity ok, smoke check passed, app folder not readable) and `19e377b` (EA-8, success). Live checks after the deploy: `/up` 200, `/ready` 200, `/login` 302 to SSO, `security.txt` 200, the policy shows infodot.co.za contacts, `/_a11y/sign-in` 404, and `/up/scheduler` ok with all three heartbeats fresh.

## 13. Outstanding risks and external dependencies (owner)

| Item | Exact action |
| --- | --- |
| AI provider (F-12) | Set `AI_PROVIDER`, the provider key and a business monthly budget on the host; approve one watched real run |
| Engine cron (F-01) | Decide on `DOT_CRON_ENGINE=true` in the host `.env` (runs fire-schedules, sweep-runs, expire-overdue, seal-audit, forget-expired, prune-history), then `php artisan config:cache` |
| Legal wording (D-04) | Read and approve the policy and terms; confirm privacy@, security@ and support@infodot.co.za are answered |
| Mail | Approve one controlled test send to an address you name |
| DMARC | Move `_dmarc.infodot.co.za` from `p=none` to `p=quarantine` with a `rua` address; tighten SPF to `-all` |
| Off-host backup | Choose where the encrypted archives go off the host |
| Screen reader | A manual VoiceOver or NVDA pass by a person |
| Branch protection | Your call; not changed |

## 14. Ongoing maintenance

- Every deploy: InfoDot `backups.yml` run + verify first, one Dot deploy at a time.
- CI is the gate. Do not loosen the size ratchet, the PHPStan baseline or the axe job to make a change pass.
- After the first real model run, measure run latency and cost on the host and record them here (M-01). Decide on WAL with that measurement (P-01).
- Remaining improvements, by component: social replies inside the run budget (`app/Services/Social`); orphan DTOs and their test (`tests/Architecture`); retire or move the paused legacy governance jobs (`routes/console.php`); off-host backup (InfoDot `backups.yml`).
