<?php

namespace Tests\Feature\Accessibility;

use App\Http\Controllers\Testing\A11ySignInController;
use App\Models\Organization;
use App\Models\User;
use App\Support\OrgRoles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** EA-6, A-03: the sweep's sign-in exists only on a local or testing app with the flag on, never in production. */
class A11ySignInGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_route_is_not_registered_by_default(): void
    {
        $this->assertFalse(config('a11y.sign_in'));
        $this->assertFalse(Route::has('a11y.sign-in'));
        $this->get('/_a11y/sign-in')->assertNotFound();
    }

    public function test_the_controller_refuses_when_the_flag_is_off_or_the_app_is_production(): void
    {
        Route::get('/_a11y/probe', A11ySignInController::class)->middleware('web');

        $this->get('/_a11y/probe')->assertNotFound();

        config(['a11y.sign_in' => true]);
        $this->app['env'] = 'production';
        $this->get('/_a11y/probe')->assertNotFound();
        $this->assertGuest();
    }

    public function test_with_the_flag_on_it_signs_the_seeded_person_in_and_only_redirects_inside_the_app(): void
    {
        Route::get('/_a11y/probe', A11ySignInController::class)->middleware('web');
        config(['a11y.sign_in' => true, 'a11y.email' => 'a11y@example.test']);
        $person = User::factory()->create(['email' => 'a11y@example.test']);
        $acme = Organization::factory()->create(['owner_id' => $person->id]);
        $acme->users()->attach($person->id, ['role' => OrgRoles::OWNER, 'is_primary' => true, 'joined_at' => now()]);

        $this->get('/_a11y/probe?to=//evil.example/x')->assertRedirect('/dashboard');
        $this->get('/_a11y/probe?to='.urlencode('/\\evil.example/x'))->assertRedirect('/dashboard');
        $this->get('/_a11y/probe?to='.urlencode('https://evil.example/x'))->assertRedirect('/dashboard');
        $this->get('/_a11y/probe?to=/runs')->assertRedirect('/runs');
        $this->assertAuthenticatedAs($person);
        $this->assertSame($acme->id, session('current_organization_id'));
    }
}
