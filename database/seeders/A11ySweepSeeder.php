<?php

namespace Database\Seeders;

use App\Models\AgentApproval;
use App\Models\AgentDeployment;
use App\Models\AgentMemory;
use App\Models\AgentRun;
use App\Models\AgentWorkflow;
use App\Models\AuditLog;
use App\Models\DecisionLog;
use App\Models\Organization;
use App\Models\PlatformNotification;
use App\Models\SocialAccount;
use App\Models\SocialConversation;
use App\Models\SocialLead;
use App\Models\User;
use App\Support\OrgRoles;
use App\Support\TenantContext;
use Illuminate\Database\Seeder;

/**
 * The accessibility sweep's business (EA-6, A-03): one person, one company and a record behind every main page, so axe
 * sees each page with content rather than its empty state. Never in production.
 *
 *   php artisan db:seed --class=A11ySweepSeeder
 */
class A11ySweepSeeder extends Seeder
{
    public const EMAIL = 'a11y@example.test';

    public function run(): void
    {
        abort_if(app()->isProduction(), 500, 'The accessibility sweep is never seeded in production.');

        $person = User::factory()->create([
            'name' => 'Thandiwe Mokoena',
            'email' => self::EMAIL,
            'consent_records' => ['platform_terms' => ['accepted_at' => now()->toISOString()]],
        ]);
        $acme = Organization::factory()->create(['name' => 'Acme Ltd', 'owner_id' => $person->id]);
        $acme->users()->attach($person->id, ['role' => OrgRoles::OWNER, 'is_primary' => true, 'joined_at' => now()]);

        TenantContext::system(function () use ($acme, $person) {
            $agent = AgentDeployment::factory()->create(['organization_id' => $acme->id, 'status' => 'active', 'name' => 'Invoice checker']);
            AgentDeployment::factory()->create(['organization_id' => $acme->id, 'status' => 'paused', 'name' => 'Supplier follow-up']);

            foreach (['completed', 'failed', 'waiting_approval', 'running'] as $i => $status) {
                AgentRun::create([
                    'organization_id' => $acme->id, 'agent_deployment_id' => $agent->id, 'config_version_id' => $agent->published_version_id,
                    'trigger_type' => 'manual', 'status' => $status, 'summary' => ['Check the March invoices', 'Reconcile supplier statement', 'Pay the Globex invoice', 'Draft the April statements'][$i],
                    'input' => 'Check the invoices', 'limits' => [], 'started_at' => now()->subMinutes(10 - $i),
                    'finished_at' => in_array($status, AgentRun::FINISHED, true) ? now()->subMinutes(5 - $i) : null,
                ]);
            }

            AgentApproval::factory()->create(['organization_id' => $acme->id, 'agent_deployment_id' => $agent->id, 'requested_from' => $person->id, 'title' => 'Pay the Globex invoice']);
            AgentWorkflow::factory()->create(['organization_id' => $acme->id, 'name' => 'Month-end close']);
            DecisionLog::factory()->count(3)->create(['organization_id' => $acme->id, 'agent_deployment_id' => $agent->id]);
            AuditLog::factory()->count(3)->create(['organization_id' => $acme->id]);
            AgentMemory::factory()->count(2)->create(['organization_id' => $acme->id, 'agent_deployment_id' => $agent->id]);
            PlatformNotification::factory()->count(3)->create(['organization_id' => $acme->id, 'user_id' => $person->id]);

            $account = SocialAccount::factory()->create(['organization_id' => $acme->id, 'platform' => 'facebook', 'status' => 'active']);
            SocialConversation::factory()->count(2)->create(['organization_id' => $acme->id, 'social_account_id' => $account->id]);
            SocialLead::factory()->count(2)->create(['organization_id' => $acme->id]);
        });
    }
}
