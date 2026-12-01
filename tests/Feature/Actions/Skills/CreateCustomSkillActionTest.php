<?php

namespace Tests\Feature\Actions\Skills;

use App\Actions\Skills\CreateCustomSkillAction;
use App\DTOs\Skills\CreateCustomSkillData;
use App\Models\Organization;
use App\Models\User;
use App\Services\Http\UrlGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CreateCustomSkillActionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(UrlGuard::class, new UrlGuard(fn (string $host) => match ($host) {
            'rebinding.example' => ['192.168.1.20'],
            default => ['93.184.216.34'],
        }));
    }

    public function test_creates_a_webhook_skill_scoped_to_the_organization(): void
    {
        $org = Organization::factory()->create();
        $admin = User::factory()->create();
        $org->users()->attach($admin->id, ['role' => 'admin', 'is_primary' => true, 'joined_at' => now()]);
        $this->actingAs($admin);

        $skill = app(CreateCustomSkillAction::class)->execute(new CreateCustomSkillData(
            organizationId: $org->id,
            name: 'Inventory Lookup',
            description: 'Looks up stock levels.',
            webhookUrl: 'https://example.test/skills/inventory',
        ));

        $this->assertSame($org->id, $skill->organization_id);
        $this->assertSame('Inventory Lookup', $skill->name);
        $this->assertSame('https://example.test/skills/inventory', $skill->webhook_url);
        $this->assertFalse($skill->is_built_in);
        $this->assertTrue($skill->is_active);
        $this->assertNotEmpty($skill->key);
    }

    public function test_generates_distinct_keys_when_two_orgs_pick_the_same_skill_name(): void
    {
        $orgA = Organization::factory()->create();
        $orgB = Organization::factory()->create();
        $admin = User::factory()->create();
        $orgA->users()->attach($admin->id, ['role' => 'admin', 'is_primary' => true, 'joined_at' => now()]);
        $orgB->users()->attach($admin->id, ['role' => 'admin', 'is_primary' => true, 'joined_at' => now()]);
        $this->actingAs($admin);

        $action = app(CreateCustomSkillAction::class);

        $skillA = $action->execute(new CreateCustomSkillData($orgA->id, 'Lead Scorer', null, 'https://a.test/hook'));
        $skillB = $action->execute(new CreateCustomSkillData($orgB->id, 'Lead Scorer', null, 'https://b.test/hook'));

        $this->assertNotSame($skillA->key, $skillB->key);
    }

    public function test_a_user_with_no_org_role_cannot_create_a_custom_skill(): void
    {
        $org = Organization::factory()->create();
        $outsider = User::factory()->create();
        $this->actingAs($outsider);

        $this->expectException(AuthorizationException::class);

        app(CreateCustomSkillAction::class)->execute(new CreateCustomSkillData(
            organizationId: $org->id,
            name: 'Should Not Exist',
            description: null,
            webhookUrl: 'https://example.test/hook',
        ));

        $this->assertDatabaseMissing('agent_skills', ['name' => 'Should Not Exist']);
    }

    /** @return array<string, array{0: string}> */
    public static function privateTargets(): array
    {
        return [
            'loopback' => ['http://127.0.0.1:8080/hook'],
            'localhost name' => ['http://0x7f000001/hook'],
            'link-local metadata' => ['http://169.254.169.254/latest/meta-data/'],
            'private range' => ['https://172.16.4.4/hook'],
            'name that resolves private' => ['https://rebinding.example/hook'],
        ];
    }

    #[DataProvider('privateTargets')]
    public function test_a_webhook_pointing_at_a_private_address_is_refused_at_save(string $url): void
    {
        $org = Organization::factory()->create();
        $admin = User::factory()->create();
        $org->users()->attach($admin->id, ['role' => 'admin', 'is_primary' => true, 'joined_at' => now()]);
        $this->actingAs($admin);

        try {
            app(CreateCustomSkillAction::class)->execute(new CreateCustomSkillData($org->id, 'Probe', null, $url));
            $this->fail('A private webhook address was saved.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('webhook_url', $e->errors());
        }

        $this->assertDatabaseMissing('agent_skills', ['name' => 'Probe']);
    }
}
