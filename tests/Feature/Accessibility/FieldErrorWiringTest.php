<?php

namespace Tests\Feature\Accessibility;

use App\Livewire\Workflows\WorkflowList;
use App\Models\Organization;
use App\Models\User;
use App\Support\FieldError;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\MessageBag;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ViewErrorBag;
use Livewire\Livewire;
use Tests\TestCase;

/** EA-6, A-01: a validation message is tied to its field with aria-invalid and aria-describedby. */
class FieldErrorWiringTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_invalid_livewire_field_points_at_its_message(): void
    {
        $user = User::factory()->create();
        $organization = Organization::factory()->create(['owner_id' => $user->id]);
        $organization->users()->attach($user->id, ['role' => 'admin', 'is_primary' => true]);
        session(['current_organization_id' => $organization->id]);
        Gate::before(fn () => true);
        $this->actingAs($user);

        $html = Livewire::test(WorkflowList::class)
            ->call('openCreateModal')
            ->set('newName', '')
            ->call('createWorkflow')
            ->assertHasErrors(['newName'])
            ->html();

        $this->assertMatchesRegularExpression('/<input[^>]*wire:model="newName"[^>]*aria-invalid="true" aria-describedby="error-newname"/', $html);
        $this->assertMatchesRegularExpression('/<p class="error" id="error-newname" role="alert">/', $html);
    }

    public function test_a_valid_field_carries_no_error_attributes(): void
    {
        $user = User::factory()->create();
        $organization = Organization::factory()->create(['owner_id' => $user->id]);
        $organization->users()->attach($user->id, ['role' => 'admin', 'is_primary' => true]);
        session(['current_organization_id' => $organization->id]);
        Gate::before(fn () => true);
        $this->actingAs($user);

        $html = Livewire::test(WorkflowList::class)->call('openCreateModal')->html();

        $this->assertStringNotContainsString('aria-invalid', $html);
    }

    public function test_the_input_component_keeps_its_own_description_and_adds_the_error(): void
    {
        $errors = (new ViewErrorBag)->put('default', new MessageBag(['state.email' => ['Taken.']]));

        View::share('errors', $errors);

        $html = Blade::render('<x-input id="email" error="state.email" aria-describedby="hint" /><x-input-error for="state.email" />');

        $this->assertStringContainsString('aria-invalid="true"', $html);
        $this->assertStringContainsString('aria-describedby="hint error-state-email"', $html);
        $this->assertStringContainsString('id="error-state-email"', $html);
    }

    public function test_one_field_can_answer_to_several_keys(): void
    {
        $errors = new MessageBag(['notes' => ['Too long.']]);

        $this->assertSame(
            ['aria-invalid' => 'true', 'aria-describedby' => 'error-notes'],
            FieldError::attributes($errors, ['responseForm.rejection_reason', 'notes']),
        );
        $this->assertSame([], FieldError::attributes(new MessageBag, 'notes'));
    }
}
