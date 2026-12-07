<?php

namespace App\Http\Middleware;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Models\User;
use Closure;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Support\Connect;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use Symfony\Component\HttpFoundation\Response;

/**
 * R-81: while a person works here, their companies and roles follow InfoDot within about a minute, instead of only
 * at sign-in.
 *
 * Does nothing unless DOTCONNECT_ENABLED is on, the request has the browser session, carries no bearer token, someone
 * is signed in with that session and their account is linked to InfoDot.
 *
 * It sits where the business is decided and checked: on the signed-in route group (routes/web.php, `follows`), ahead
 * of `org.context` and `entitled`, and among Livewire's persistent middleware (AppServiceProvider), so a component
 * update from one of those pages follows too. `org.context` is in the framework's priority list (it must run before
 * route model binding), so this class is put in that list one place ahead of it (bootstrap/app.php): the open
 * business, the company check and the read-only check therefore always read a membership the person still has. It is
 * deliberately NOT in the web group and not on the API: the home page, sign-in, the hand-off receiver, the legal
 * pages, an invitation, the Stripe and social webhooks, the scheduler and readiness probes, the CSP report, the
 * guardian report, POST /api/hooks/{uuid}, /api/v1/* (bearer tokens, no session) and Dot Connect's own routes never
 * reach this class: nobody is looked up, nothing is read from the cache, InfoDot is not asked and nothing is written.
 * Dot.Agents has no page where an agent is used without signing in.
 *
 * Passed through before anyone is looked up:
 * - a person's own data rights (OWN_DATA), exactly the routes the company check never blocks;
 * - the calls an open page makes by itself on a timer (POLL_METHODS): a running agent's test bench, a run, a workflow
 *   run and a chat waiting for its reply ask every 1.5 to 5 seconds, the dashboard and the run centre every 10 to 30.
 *   They must never wait on InfoDot. Nothing is missed by that: every one of them still passes `org.context`, which
 *   asks the database on each request whether the person belongs to the open business and refuses when they do not,
 *   and a lost membership is applied by InfoDot's event and by the person's next ordinary request.
 * Dot.Agents has no streamed or server-sent response; the three downloads (an agent's export, the audit export, a
 * person's own data) are ordinary requests.
 *
 * When InfoDot cannot be reached the request carries on with what is already known here: Dot.Agents is not one of the
 * platforms that close when the answer is unknown (R-81 decision 4 names Finance, HR and Files). The failure is
 * logged once and InfoDot is not asked again for that person for a minute, so an outage costs one slow request a
 * minute and not every one. A person InfoDot has suspended is signed out.
 */
class FollowBusinessContext
{
    /** A person's own data rights stay behind sign-in and their own policy alone (as in EnsureCompanyEntitled). */
    public const OWN_DATA = ['privacy.export', 'privacy.erase'];

    /**
     * Livewire calls a page makes by itself, on a timer, that never follow:
     * - refresh: an agent's test bench (2 seconds), a run and a workflow run (3 seconds) while one is working;
     * - pollForReply: a chat waiting for the agent's reply (1.5 seconds, or 5 while it is held for approval).
     * The dashboard's and the run centre's timers (30 and 10 seconds) call nothing at all and are passed through the
     * same way.
     *
     * A component update follows as usual when it carries anything else: another call, or a changed field.
     */
    public const POLL_METHODS = ['refresh', 'pollForReply'];

    /** How long InfoDot is left alone for a person after it could not be reached. */
    public const UNREACHABLE_SECONDS = 60;

    public function __construct(private readonly FollowInfoDotContext $follow) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! Connect::enabled() || ! $request->hasSession() || filled($request->bearerToken())
            || $request->routeIs(...self::OWN_DATA) || $this->isPoll($request)) {
            return $next($request);
        }

        // The browser session's person: the signed-in routes use `auth:sanctum`, and only a session counts here.
        $user = Auth::guard('web')->user();

        if (! $user instanceof User || blank($user->infodot_user_uuid)) {
            return $next($request);
        }

        $unreachable = self::unreachableKey($user);

        if (Cache::has($unreachable)) {
            return $next($request);
        }

        try {
            $outcome = ($this->follow)($user);
        } catch (ConnectUnavailable $e) {
            Cache::put($unreachable, true, self::UNREACHABLE_SECONDS);
            Log::warning('Dot Connect: the business context could not be read; carrying on with what is known here.', ['reason' => $e->reason]);

            return $next($request);
        }

        if ($outcome === FollowInfoDotContext::ENDED) {
            return $this->signOut($request);
        }

        if ($outcome === FollowInfoDotContext::APPLIED) {
            // The person may have just lost the company they were working in. The sync has cleared it as their
            // current team and as the open business; `org.context`, next, opens one they still have.
            $user->unsetRelation('currentTeam');
        }

        return $next($request);
    }

    /** Where "InfoDot could not be reached just now" is kept for a person. */
    public static function unreachableKey(User $user): string
    {
        return 'dotconnect:unreachable:'.$user->getKey();
    }

    /**
     * A Livewire update that is nothing but a page's own timer: every component in it changes no field and calls
     * only POLL_METHODS, or nothing. Read from the update itself, because every Livewire call arrives at one path.
     */
    private function isPoll(Request $request): bool
    {
        if (! $this->isLivewire($request)) {
            return false;
        }

        $components = request()->input('components');

        if (! is_array($components) || $components === []) {
            return false;
        }

        foreach ($components as $component) {
            $calls = is_array($component) ? ($component['calls'] ?? null) : null;

            if (! is_array($calls) || ! empty($component['updates'])) {
                return false;
            }

            foreach ($calls as $call) {
                if (! is_array($call) || ! in_array($call['method'] ?? null, self::POLL_METHODS, true)) {
                    return false;
                }
            }
        }

        return true;
    }

    /** As EnsureCompanyEntitled tells it: Livewire hands a persistent middleware a copy of the page's request. */
    private function isLivewire(Request $request): bool
    {
        return $request->headers->has('X-Livewire') || request()->headers->has('X-Livewire');
    }

    private function signOut(Request $request): Response
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // Livewire throws away any answer of a persistent middleware that is not a redirect (see
        // EnsureCompanyEntitled), so only an exception stops the update; a 401 tells it the session is over.
        if (app(HandleRequests::class)->isLivewireRoute()) {
            abort(401, 'Unauthenticated.');
        }

        if ($request->expectsJson() || $this->isLivewire($request)) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return redirect()->route('login');
    }
}
