<?php

namespace App\Services\InfoDot;

use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Actions\Ecosystem\SyncTeamsFromInfoDot;
use App\Exceptions\ClaimRequired;
use App\Http\Middleware\EnsureCompanyEntitled;
use App\Models\User;
use App\Support\EntitlementRefusal;
use Dot\SsoClient\Support\ClaimService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The InfoDot half of the ecosystem sign-in: ask InfoDot to prove a token, refuse when no company holds this platform,
 * provision or claim the local account, sync teams and remember the personal workspace's entitlement. The controller
 * keeps the HTTP edges (Origin check, local shared-database token, session login, redirect).
 */
class InfoDotSignIn
{
    public function __construct(
        private readonly IdentityClient $infoDot,
        private readonly ProvisionUserFromInfoDot $provision,
        private readonly SyncTeamsFromInfoDot $syncTeams,
    ) {}

    public function enabled(): bool
    {
        return $this->infoDot->enabled();
    }

    /**
     * A signed-in-ready user, a response to send instead (entitlement refusal or the claim flow), or null when InfoDot
     * does not vouch for the token. Aborts 503 when InfoDot cannot be reached.
     *
     * @param  string|null  $claimRedirect  an already-checked in-app path to return to after a claim, or null
     */
    public function redeem(Request $request, string $token, ?string $claimRedirect): User|Response|null
    {
        try {
            $identity = $this->infoDot->redeem($token);
        } catch (InfoDotUnavailable) {
            abort(503, 'Sign-in through InfoDot is unavailable right now. Please try again in a moment.');
        }

        if (! $identity) {
            return null;
        }

        // R-50: InfoDot marks each company with whether it holds this platform. When it says none does, nobody
        // is signed in and nothing is created: the person gets the plain page that says so.
        if (($refusal = $this->nothingEntitled($identity)) !== null) {
            return EntitlementRefusal::response($refusal['reason'], $refusal['company']);
        }

        try {
            $user = ($this->provision)($identity);
        } catch (ClaimRequired $claim) {
            // R-54: an unverified or unlinked local account holds this address. Its password is NOT replaced; the
            // person proves the address with a code first (the shared package's claim flow).
            return app(ClaimService::class)->begin($request, $claim->user, $claim->claims, $claimRedirect, '');
        }

        if ($user) {
            ($this->syncTeams)($user, $identity);
            $this->rememberPersonal($request, $identity);
        }

        return $user;
    }

    /** What InfoDot said about the person's personal workspace for this platform; nothing is remembered when it said nothing. */
    private function rememberPersonal(Request $request, array $identity): void
    {
        $personal = collect($identity['teams'] ?? [])->first(fn ($t) => is_array($t) && ($t['personal'] ?? false) && is_bool($t['entitled'] ?? null));

        if ($personal) {
            $request->session()->put(EnsureCompanyEntitled::PERSONAL, $personal['entitled']);
        }
    }

    /**
     * The reason and company to name when InfoDot answered and no company in the answer holds this platform. Null
     * when at least one does, or when any company comes without the `entitled` key (an InfoDot from before R-50,
     * where absence is not a refusal).
     *
     * @param  array<string, mixed>  $identity
     * @return array{reason: string, company: ?string}|null
     */
    private function nothingEntitled(array $identity): ?array
    {
        $teams = collect($identity['teams'] ?? [])->filter(fn ($t) => is_array($t))->values();

        if ($teams->isEmpty() || $teams->contains(fn ($t) => ! array_key_exists('entitled', $t) || $t['entitled'] === true)) {
            return null;
        }

        // Speak about the company the person was working in at InfoDot, else their first real company.
        $active = $identity['current_team_uuid'] ?? null;
        $about = $teams->first(fn ($t) => $active !== null && ($t['uuid'] ?? null) === $active && ! ($t['personal'] ?? false))
            ?? $teams->first(fn ($t) => ! ($t['personal'] ?? false))
            ?? $teams->first();

        return [
            'reason' => is_string($about['access'] ?? null) ? $about['access'] : '',
            'company' => ($about['personal'] ?? false) || ! is_string($about['name'] ?? null) ? null : $about['name'],
        ];
    }
}
