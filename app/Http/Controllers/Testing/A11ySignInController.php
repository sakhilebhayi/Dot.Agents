<?php

namespace App\Http\Controllers\Testing;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Signs the accessibility sweep's seeded person in (EA-6, A-03). Production signs in only through InfoDot; this exists
 * for the axe sweep on a local or CI machine. The route is registered only in local/testing with A11Y_SIGN_IN=true, and
 * the controller checks both again, so a cached route list can never carry it into production.
 */
class A11ySignInController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        abort_unless(app()->environment('local', 'testing') && config('a11y.sign_in'), 404);

        $user = User::query()->where('email', (string) config('a11y.email'))->firstOrFail();
        $organization = $user->currentOrganization();

        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put('current_organization_id', $organization?->id);

        $to = (string) $request->query('to', '/dashboard');

        // A path on this site only: one leading slash, not followed by another slash or a backslash.
        return redirect(preg_match('#^/(?![/\\\\])#', $to) === 1 ? $to : '/dashboard');
    }
}
