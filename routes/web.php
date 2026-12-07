<?php

use App\Http\Controllers\Auth\EcosystemAuthController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\CspReportController;
use App\Http\Controllers\GuardianHealthController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\NotificationOpenController;
use App\Http\Controllers\PrivacyController;
use App\Http\Controllers\ReadyController;
use App\Http\Controllers\SchedulerProbeController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SocialAccountController;
use App\Http\Controllers\SocialOAuthController;
use App\Http\Controllers\SocialWebhookController;
use App\Http\Controllers\SwitchOrganizationController;
use App\Http\Controllers\Testing\A11ySignInController;
use App\Http\Middleware\AuthenticateGuardian;
use App\Models\AgentDeployment;
use App\Models\AgentRun;
use App\Models\AgentWorkflow;
use App\Models\User;
use App\Services\Agents\AgentPackage;
use App\Support\CentralSignIn;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Laravel\Fortify\Features;

// ── Health Checks ─────────────────────────────────────────────────────────────
// Public ping — used by load balancers and uptime monitors
Route::post('/auth/ecosystem', [EcosystemAuthController::class, 'handle'])
    ->middleware('throttle:30,1')
    ->withoutMiddleware(['Illuminate\Foundation\Http\Middleware\PreventRequestForgery', 'Illuminate\Foundation\Http\Middleware\VerifyCsrfToken', 'Illuminate\Foundation\Http\Middleware\ValidateCsrfToken'])->name('auth.ecosystem');

// Links minted before the token moved into a POST body carried it in the URL. They are no longer honoured:
// the visitor is sent to the normal sign-in page and the token in the URL is never read.
Route::get('/auth/ecosystem', [EcosystemAuthController::class, 'legacy']);

// Landing page

// EA-6 (A-03): the accessibility sweep signs in its seeded person. Local and testing only, and only with A11Y_SIGN_IN=true;
// production signs in through InfoDot alone. The controller checks both conditions again.
if (app()->environment('local', 'testing') && config('a11y.sign_in')) {
    Route::get('/_a11y/sign-in', A11ySignInController::class)->name('a11y.sign-in');
}

Route::get('/', function () {
    return Auth::check() ? redirect()->route('dashboard') : view('welcome');
});

// Guest-facing legal pages

Route::get('/terms', fn () => view('terms'))->name('terms.show');
Route::get('/policy', fn () => view('policy'))->name('policy.show');

// Consent routes — accessible to authenticated users regardless of consent status

Route::middleware(['auth:sanctum', config('jetstream.auth_session'), 'verified'])
    ->prefix('consent')
    ->name('consent.')
    ->group(function () {
        Route::get('/', fn () => view('consent.show'))->name('show');
        Route::post('/', function () {
            request()->validate(['accept' => ['accepted']]);

            /** @var User $user */
            $user = Auth::user();
            $records = $user->consent_records ?? [];
            $records['platform_terms'] = [
                'accepted_at' => now()->toIso8601String(),
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ];
            $user->update(['consent_records' => $records]);

            return redirect()->intended(route('dashboard'))
                ->with('success', 'Thank you for accepting the platform terms.');
        })->name('accept');
    });

// An invitation is opened by someone who may not belong to any business yet, so it sits outside the tenant group.
Route::get('/invitations/{token}', [InvitationController::class, 'show'])->middleware('throttle:30,1')->name('invitations.show');
Route::post('/invitations/{token}', [InvitationController::class, 'accept'])
    ->middleware(['auth:sanctum', config('jetstream.auth_session'), 'throttle:30,1'])->name('invitations.accept');

Route::middleware([
    'auth:sanctum',
    config('jetstream.auth_session'),
    'verified',
    'reverify',
    'consent.required',
    // R-81: the person's companies follow InfoDot during the session (off unless DOTCONNECT_ENABLED). It runs ahead of
    // `org.context` (bootstrap/app.php puts it there in the priority list), so the open business is one they still have.
    'follows',
    'org.context',
    'entitled', // R-50: the company must still hold Dot.Agents; sits before `writable` so a refusal wins
    'writable', // a read-only (viewer) role gets 403 on every non-GET request
])->group(function () {

    // Dashboard
    Route::get('/dashboard', fn () => view('dashboard'))->name('dashboard');

    // A bell item: marks it read and goes where it points (same-origin only)
    Route::get('/notifications/{notification}/open', NotificationOpenController::class)->whereUuid('notification')->name('notifications.open');

    // Search across this business (the header search submits here)
    Route::get('/search', [SearchController::class, 'index'])->middleware('throttle:60,1')->name('search');

    // Marketplace
    Route::get('/marketplace', fn () => view('marketplace.index'))->name('marketplace');

    // Active Agents (deployed workforce)
    Route::prefix('my-agents')->name('agents.')->group(function () {
        Route::get('/', fn () => view('agents.index'))->name('deployments');
        Route::get('/new', fn () => view('agents.create'))->name('create');
        Route::get('/teams', fn () => view('agents.teams'))->name('teams');
        Route::get('/{deployment}', function (AgentDeployment $deployment) {
            abort_unless(Gate::allows('view', $deployment), 403);

            return view('agents.show', compact('deployment'));
        })->name('show');
        Route::get('/{deployment}/setup', function (AgentDeployment $deployment) {
            abort_unless(Gate::allows('update', $deployment), 403);

            return view('agents.setup', compact('deployment'));
        })->name('setup');
        Route::get('/{deployment}/test', function (AgentDeployment $deployment) {
            abort_unless(Gate::allows('update', $deployment), 403);

            return view('agents.test', compact('deployment'));
        })->name('test');
        Route::get('/{deployment}/export', function (AgentDeployment $deployment) {
            abort_unless(Gate::allows('update', $deployment), 403);

            return response()->streamDownload(fn () => print (json_encode(AgentPackage::export($deployment), JSON_PRETTY_PRINT)), Str::slug($deployment->name).'.json', ['Content-Type' => 'application/json']);
        })->name('export');
        Route::get('/{deployment}/chat', function (AgentDeployment $deployment) {
            abort_unless(Gate::allows('chat', $deployment), 403);

            return view('agents.chat', compact('deployment'));
        })->name('chat')->middleware('throttle:agent-chat');
        Route::get('/{deployment}/scorecard', function (AgentDeployment $deployment) {
            abort_unless(Gate::allows('view', $deployment), 403);

            return view('agents.scorecard', compact('deployment'));
        })->name('scorecard');
    });

    // What agents are doing and what it costs
    Route::get('/runs', fn () => view('runs.index'))->name('runs.index');
    Route::get('/runs/{run}', function (AgentRun $run) {
        abort_unless(Gate::allows('view', $run), 403);

        return view('runs.show', compact('run'));
    })->name('runs.show');
    Route::get('/usage', fn () => view('usage.index'))->name('usage');

    // A person's own data
    Route::post('/privacy/export', [PrivacyController::class, 'export'])->middleware('throttle:5,60')->name('privacy.export');
    Route::post('/privacy/erase', [PrivacyController::class, 'erase'])->middleware('throttle:5,60')->name('privacy.erase');

    // Workflows
    Route::prefix('workflows')->name('workflows.')->group(function () {
        Route::get('/', fn () => view('workflows.index'))->name('index');
        Route::get('/{workflow}/builder', function (AgentWorkflow $workflow) {
            abort_unless(
                $workflow->organization_id === session('current_organization_id'),
                403
            );

            return view('workflows.builder', compact('workflow'));
        })->name('builder');
    });

    // Governance
    Route::prefix('governance')->name('governance.')->group(function () {
        Route::get('/approvals', fn () => view('governance.approvals'))->name('approvals');
        Route::get('/audit', fn () => view('governance.audit'))->name('audit');
        Route::get('/decisions', fn () => view('governance.decisions'))->name('decisions');
        Route::get('/retention-purges', fn () => view('governance.retention-purges'))->name('retention-purges');
    });

    // Security
    Route::get('/security', fn () => view('security.center'))->name('security.center');

    // Organization
    Route::prefix('organization')->name('org.')->group(function () {
        Route::get('/departments', fn () => view('org.departments'))->name('departments');
        Route::get('/members', fn () => view('org.members'))->name('members');
        Route::get('/knowledge', fn () => view('org.knowledge'))->name('knowledge');
        Route::get('/memory', fn () => view('org.memory'))->name('memory');
        Route::get('/skills', fn () => view('org.skills'))->name('skills');
        Route::get('/api-keys', fn () => view('org.api-keys'))->name('api-keys');
        Route::get('/settings', fn () => view('org.settings'))->name('settings');
    });

    // Billing
    Route::prefix('billing')->name('billing.')->group(function () {
        Route::get('/', fn () => view('billing.index'))->name('index');
        Route::get('/plans', fn () => view('billing.plans'))->name('plans');
        Route::get('/success', [BillingController::class, 'success'])->name('success');
        // Opens a Stripe billing-management session: a GET that acts, so `writable:any` refuses it for viewers.
        Route::get('/portal', [BillingController::class, 'portal'])->middleware('writable:any')->name('portal');
        Route::post('/checkout/{plan}', [BillingController::class, 'checkout'])->name('checkout');
        Route::get('/settings', fn () => view('billing.settings'))->name('settings.billing');
    });

    // Settings — canonical billing settings URL for Jetstream profile sidebar
    Route::get('/settings/billing', fn () => view('billing.settings'))->name('settings.billing.alt');

    // ── Social Commerce & Customer Success (SCCS) ─────────────────────────────
    Route::prefix('social')->name('social.')->group(function () {
        Route::get('/', fn () => view('social.dashboard'))->name('dashboard');
        Route::get('/inbox', fn () => view('social.inbox'))->name('inbox');
        Route::get('/leads', fn () => view('social.leads'))->name('leads');
        Route::get('/posts', fn () => view('social.posts'))->name('posts');
        Route::get('/sentiment', fn () => view('social.sentiment'))->name('sentiment');
        Route::get('/accounts', fn () => view('social.accounts'))->name('accounts');
        Route::get('/connect', fn () => view('social.connect'))->name('connect');
        Route::delete('/accounts/{socialAccount}', [SocialAccountController::class, 'destroy'])->name('accounts.destroy');

        // OAuth redirect + callback (platform = facebook|instagram|linkedin|twitter|tiktok)
        // Both GETs start or finish connecting an account, so `writable:any` refuses them for viewers.
        Route::get('/auth/{platform}/redirect', [SocialOAuthController::class, 'redirect'])->middleware('writable:any')->name('auth.redirect');
        Route::get('/auth/{platform}/callback', [SocialOAuthController::class, 'callback'])->middleware('writable:any')->name('auth.callback');
    });
});

// Switching to another business the person belongs to (R-50). Outside the entitled group: it is how a person whose
// current company was refused reaches one that is not.
Route::post('/organization/current', SwitchOrganizationController::class)
    ->middleware(['auth:sanctum', config('jetstream.auth_session'), 'verified', 'throttle:30,1'])->name('organization.switch');

// Stripe webhook — must be outside auth middleware + CSRF exempt (handled in VerifyCsrfToken)

Route::post('/webhooks/stripe', [BillingController::class, 'webhook'])->middleware('throttle:120,1')->name('stripe.webhook');

// Social platform webhooks — must be outside auth middleware + CSRF exempt (handled in VerifyCsrfToken)

Route::get('/social/webhooks/{platform}', [SocialWebhookController::class, 'verify'])->name('social.webhooks.verify');
Route::post('/social/webhooks/{platform}', [SocialWebhookController::class, 'receive'])->middleware('throttle:300,1')->name('social.webhooks.receive');

// Public liveness probe for the cron scheduler and queue worker, watched from GitHub every
// 15 minutes by .github/workflows/scheduler-watchdog.yml.
Route::get('/up/scheduler', SchedulerProbeController::class)->name('up.scheduler');
Route::get('/ready', ReadyController::class)->name('ready');

// Violation reports need no session or forgery token. The controller keeps only the directive and blocked host.
Route::post('/csp-report', CspReportController::class)
    ->withoutMiddleware([PreventRequestForgery::class, StartSession::class, ShareErrorsFromSession::class])
    ->middleware('throttle:60,1,csp-report')
    ->name('csp.report');

// Guardian observability report for Dot.Brain (dot-guardian/v1): operational
// detail, so behind a bearer token (fails closed with 503 when none is
// configured) rather than public like /up and /up/scheduler.
Route::get('/guardian/health', GuardianHealthController::class)
    ->middleware(AuthenticateGuardian::class)
    ->name('guardian.health');

// Public sign-up is closed (accounts are created by InfoDot at first sign-in). Keep the named route so any link or
// invitation email that points at it lands on the login page instead of failing.
if (! Features::enabled(Features::registration())) {
    Route::get('/register', function () {
        if (CentralSignIn::active()) {
            return redirect()->to(CentralSignIn::register('/login'));
        }

        $infodot = (string) config('ecosystem.platforms.infodot.url', '');

        return $infodot !== '' && config('ecosystem.sso_only')
            ? redirect()->away(rtrim($infodot, '/').'/register')
            : redirect('/login');
    })->name('register');
}
