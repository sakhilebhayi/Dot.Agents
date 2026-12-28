<?php

namespace Tests\Feature;

use App\Actions\Agents\PublishAgentVersionAction;
use App\Actions\Agents\SaveAgentDraftAction;
use App\Actions\Agents\StartRunAction;
use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\DTOs\Agents\PublishAgentVersionData;
use App\DTOs\Agents\SaveAgentDraftData;
use App\DTOs\Agents\StartRunData;
use App\Models\AgentConfigVersion;
use App\Models\AgentDeployment;
use App\Models\Organization;
use App\Models\UsageBudget;
use App\Models\User;
use App\Services\Agents\AgentConfig;
use App\Services\Governance\AuditChain;
use App\Services\Insights\BudgetWatch;
use App\Support\TakeTurns;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use PDOException;
use Tests\TestCase;

/**
 * What the second of two people in the same moment gets. The moment itself, with six processes, is tests/fixtures/agents-race.php.
 */
class SameMomentTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Organization $business;

    private AgentDeployment $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->business = Organization::factory()->create(['owner_id' => $this->owner->id]);
        $this->business->users()->attach($this->owner->id, ['role' => 'owner', 'is_primary' => true, 'joined_at' => now()]);
        session(['current_organization_id' => $this->business->id]);
        $this->actingAs($this->owner);
        $this->agent = AgentDeployment::factory()->create(['organization_id' => $this->business->id, 'responsibility' => 'Answers customers who ask where their order is']);
    }

    public function test_a_draft_published_on_another_screen_is_not_published_again(): void
    {
        $config = ['instructions' => 'You answer questions about orders. Look the order up first, say when it was sent, and ask a person when you do not know.'] + AgentConfig::defaults();
        $draft = app(SaveAgentDraftAction::class)->execute($this->agent, new SaveAgentDraftData($this->owner->id, $config));
        $stale = AgentConfigVersion::findOrFail($draft->id);
        app(PublishAgentVersionAction::class)->execute($draft, new PublishAgentVersionData($this->owner->id, 'First'));

        $this->assertThrows(fn () => app(PublishAgentVersionAction::class)->execute($stale, new PublishAgentVersionData($this->owner->id, 'Second')), InvalidArgumentException::class);
        $this->assertSame('First', $draft->fresh()->note);
    }

    public function test_people_are_told_about_the_budget_once_a_month(): void
    {
        UsageBudget::create(['organization_id' => $this->business->id, 'monthly_limit' => 10, 'warn_at_percent' => 50, 'stop_at_limit' => false]);
        app(StartRunAction::class)->execute($this->agent, new StartRunData('Do this', deferred: true))->forceFill(['cost' => 9])->saveQuietly();
        $told = fn () => DB::table('platform_notifications')->where('organization_id', $this->business->id)->where('type', 'budget_warning')->count();

        app(BudgetWatch::class)->check($this->business->id);
        app(BudgetWatch::class)->check($this->business->id);
        $this->assertSame(1, $told());

        // Next month starts again.
        $this->travel(6)->minutes();
        UsageBudget::query()->update(['warned_for' => now()->subMonthNoOverflow()->format('Y-m')]);
        app(BudgetWatch::class)->check($this->business->id);
        $this->assertSame(2, $told());
    }

    public function test_keys_from_outside_that_differ_in_capitals_or_accents_are_different_requests(): void
    {
        $start = fn (string $key) => app(StartRunAction::class)->execute($this->agent, new StartRunData('Do this', idempotencyKey: $key, deferred: true))->id;

        $this->assertSame($start('order-a'), $start('order-a'));
        $this->assertCount(3, array_unique([$start('order-a'), $start('ORDER-A'), $start('ordér-a')]));
    }

    public function test_an_entry_still_being_saved_is_not_sealed_past(): void
    {
        $entry = fn (int $id) => DB::table('audit_logs')->insert(['id' => $id, 'uuid' => "entry-{$id}", 'organization_id' => $this->business->id, 'event' => 'x', 'event_category' => 'system', 'description' => "Entry {$id}", 'created_at' => now(), 'updated_at' => now()]);
        DB::table('audit_logs')->delete();
        $entry(1000);
        app(AuditChain::class)->seal();
        $entry(1002); // 1001 is still on its way

        $this->assertSame(DB::getDriverName() === 'sqlite' ? 1 : 0, app(AuditChain::class)->seal());

        if (DB::getDriverName() !== 'sqlite') {
            $entry(1001);
            $this->assertSame(2, app(AuditChain::class)->seal());
        }
        $this->assertSame([], app(AuditChain::class)->verify());

        // A number that nothing will ever fill holds nobody up for longer than a minute.
        $entry(1010);
        $this->travel(2)->minutes();
        $this->assertSame(1, app(AuditChain::class)->seal());
        $this->assertSame([], app(AuditChain::class)->verify());
    }

    public function test_an_account_made_on_another_screen_a_moment_ago_is_used(): void
    {
        $uuid = '11111111-1111-4111-8111-111111111111';
        $made = app(ProvisionUserFromInfoDot::class)->create('new@example.test', 'New Person', $uuid);

        $this->assertTrue($made->is(app(ProvisionUserFromInfoDot::class)->create('new@example.test', 'New Person', $uuid)));
        // The same address with another InfoDot identity is not the same person.
        $this->assertThrows(fn () => app(ProvisionUserFromInfoDot::class)->create('new@example.test', 'Someone', '22222222-2222-4222-8222-222222222222'));
    }

    public function test_a_mariadb_copy_is_read_to_the_end_before_it_is_trusted(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'copy').'.sql.gz';
        $tables = ['migrations', 'users', 'organizations', 'agent_deployments', 'agent_config_versions', 'agent_runs', 'agent_run_steps', 'agent_effects', 'agent_approvals', 'audit_logs'];
        $write = fn (array $tables, string $secret, string $end) => file_put_contents($file, gzencode(implode("\n", array_map(fn ($name) => "CREATE TABLE `{$name}` (", $tables))."\nINSERT INTO `agent_runs` VALUES (1,'{$secret}');\n{$end}\n"));
        $end = '-- Dump completed on 2026-12-29  1:00:00';

        $write($tables, Crypt::encryptString('Hello'), $end);
        $this->artisan('agents:verify-restore', ['file' => $file])->assertSuccessful();
        $write($tables, Crypt::encryptString('Hello'), '-- half way');
        $this->artisan('agents:verify-restore', ['file' => $file])->expectsOutputToContain('not whole')->assertFailed();
        $write(array_slice($tables, 1), Crypt::encryptString('Hello'), $end);
        $this->artisan('agents:verify-restore', ['file' => $file])->expectsOutputToContain('migrations is missing')->assertFailed();
        $write($tables, 'eyJpdiI6bm90IG91cnM=', $end);
        $this->artisan('agents:verify-restore', ['file' => $file])->expectsOutputToContain('cannot read the data')->assertFailed();
        unlink($file);
    }

    /** On a database of its own: inside another transaction, as every other test here is, nothing is tried again. */
    public function test_a_change_the_database_ends_starts_again_and_is_saved(): void
    {
        config(['database.connections.turns' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('turns');

        try {
            Schema::create('things', function ($table) {
                $table->id();
                $table->string('name');
            });
            $thing = new class extends Model
            {
                protected $table = 'things';

                protected $guarded = [];

                public $timestamps = false;
            };
            $thing->fill(['name' => 'old'])->save();
            $tries = 0;

            TakeTurns::on($thing, function () use ($thing, &$tries) {
                $thing->update(['name' => 'new']);
                if (++$tries === 1) {
                    throw new QueryException('turns', 'update things', [], new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));
                }
            }, $thing);

            $this->assertSame(2, $tries);
            $this->assertSame('new', DB::table('things')->value('name'));
        } finally {
            DB::setDefaultConnection($default);
            DB::purge('turns');
        }
    }
}
