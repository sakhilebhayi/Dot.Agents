<?php

namespace Tests\Feature\Sso;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Jetstream\Http\Livewire\UpdatePasswordForm;
use Laravel\Jetstream\Http\Livewire\UpdateProfileInformationForm;
use Livewire\Livewire;
use Tests\TestCase;

/** EA-2 U-03: an InfoDot identity's email, password and second factor are InfoDot's to manage. */
class InfoDotIdentityProfileTest extends TestCase
{
    use RefreshDatabase;

    private function person(?string $uuid = 'infodot-uuid-1'): User
    {
        $person = User::factory()->create([
            'email' => 'naledi@example.com',
            'infodot_user_uuid' => $uuid,
            'consent_records' => ['platform_terms' => ['accepted_at' => now()->toISOString()]],
        ]);
        $organization = Organization::factory()->create(['owner_id' => $person->id]);
        $organization->users()->attach($person->id, ['role' => 'owner', 'is_primary' => true, 'joined_at' => now()]);
        session(['current_organization_id' => $organization->id]);

        return $person;
    }

    public function test_who_counts_as_an_infodot_identity(): void
    {
        config(['ecosystem.sso_only' => false, 'dotsso.enabled' => false]);
        $this->assertTrue($this->person()->signsInThroughInfoDot());
        $local = User::factory()->create();
        $this->assertFalse($local->signsInThroughInfoDot());

        config(['ecosystem.sso_only' => true]);
        $this->assertTrue($local->signsInThroughInfoDot());
    }

    public function test_the_profile_page_offers_no_password_or_two_factor_forms_to_an_infodot_identity(): void
    {
        $this->actingAs($this->person())->get('/user/profile')
            ->assertOk()
            ->assertSee('You sign in through InfoDot')
            ->assertDontSee('Current password')
            ->assertDontSee('Use a long, random password.')
            ->assertDontSee('At each sign-in you enter a one-time code')
            ->assertSee('Erase my account');
    }

    public function test_a_local_account_still_gets_the_password_form(): void
    {
        config(['ecosystem.sso_only' => false, 'dotsso.enabled' => false]);

        $this->actingAs($this->person(null))->get('/user/profile')
            ->assertOk()
            ->assertSee('Current password')
            ->assertDontSee('You sign in through InfoDot. Change your password');
    }

    public function test_an_infodot_identity_cannot_change_its_email_here_but_can_change_its_name(): void
    {
        $this->actingAs($person = $this->person());

        Livewire::test(UpdateProfileInformationForm::class)
            ->set('state', ['name' => 'Naledi M', 'email' => 'someone-else@example.com'])
            ->call('updateProfileInformation')
            ->assertHasErrors('email');
        $this->assertSame('naledi@example.com', $person->fresh()->email);

        Livewire::test(UpdateProfileInformationForm::class)
            ->set('state', ['name' => 'Naledi M', 'email' => 'naledi@example.com'])
            ->call('updateProfileInformation')
            ->assertHasNoErrors();
        $this->assertSame('Naledi M', $person->fresh()->name);
    }

    public function test_an_infodot_identity_cannot_set_a_local_password(): void
    {
        $this->actingAs($person = $this->person());
        $before = $person->password;

        Livewire::test(UpdatePasswordForm::class)
            ->set('state', ['current_password' => 'password', 'password' => 'new-password-123!', 'password_confirmation' => 'new-password-123!'])
            ->call('updatePassword')
            ->assertHasErrors('password');

        $this->assertSame($before, $person->fresh()->password);
    }
}
