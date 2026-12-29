<?php

namespace Tests\Feature;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Http\Middleware\EnsureCompanyEntitled;
use App\Http\Middleware\FollowBusinessContext;
use App\Http\Middleware\OrganizationContextMiddleware;
use App\Http\Middleware\ReverifyWithInfoDot;
use App\Listeners\ApplyConnectEvent;
use App\Models\AgentDeployment;
use App\Models\AgentRun;
use App\Models\AgentTrigger;
use App\Models\Organization;
use App\Models\OrganizationSocialCredential;
use App\Models\Team;
use App\Models\UsageBudget;
use App\Models\User;
use App\Services\Models\ScriptedGateway;
use App\Sso\AgentsProvisioner;
use App\Support\TenantContext;
use Dot\Connect\Events\ConnectEventReceived;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Livewire\Mechanisms\PersistentMiddleware\PersistentMiddleware;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * R-81: with Dot Connect on, a person's companies and roles in Dot.Agents follow InfoDot while they work, and InfoDot's
 * changes arrive as events that make this app ask InfoDot again. A company here is a Jetstream team and an
 * organization; joining and leaving both go through the sync the older sign-in uses (SyncTeamsFromInfoDot, which calls
 * SyncOrganizationsFromInfoDot), so a company is left exactly one way. When a person leaves, nothing about the
 * company's agents, schedules, runs, budgets or credentials changes. The public pages, the webhooks, the API and the
 * pages' own timers never follow. With Connect off (the default) nothing is read and nothing changes.
 */
class ConnectBusinessContextTest extends TestCase
{
    use RefreshDatabase;

    private const PERSON = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const ACME = '11111111-1111-4111-8111-111111111111';

    private const GLOBEX = '22222222-2222-4222-8222-222222222222';

    private FakeHub $hub;

    private User $user;

    /** The person's own workspace, as OrganizationContextMiddleware makes it. */
    private Organization $own;

    /** @var list<string> every statement that changed the database while counting */
    private array $writes = [];

    private bool $counting = false;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config([
            // The older company check is not what is tested here.
            'ecosystem.infodot.entitlement_check' => false,
            'ecosystem.infodot.platform' => 'agents',
            'ecosystem.infodot.secret' => Str::random(40),
            'ecosystem.infodot.redeem_url' => 'https://infodot.test/api/ecosystem/redeem',
            'dotconnect.enabled' => true,
            'dotconnect.platform' => 'agents',
            'dotconnect.hub' => FakeHub::URL,
            'dotconnect.secret' => Str::random(40),
        ]);

        $this->hub = (new FakeHub)->install();
        // Anything else this app asks InfoDot gets no answer, and nothing leaves the machine.
        Http::fake(['*' => Http::response('', 503)]);

        DB::listen(function ($query): void {
            if ($this->counting && preg_match('/^\s*(insert|update|delete)\b/i', $query->sql) === 1) {
                $this->writes[] = $query->sql;
            }
        });

        $this->user = User::factory()->withPersonalTeam()->create([
            'infodot_user_uuid' => self::PERSON,
            'consent_records' => ['platform_terms' => ['accepted_at' => now()->toISOString()]],
        ]);
        $this->own = Organization::factory()->create(['name' => 'Ada\'s Organization', 'owner_id' => $this->user->id, 'infodot_team_uuid' => null]);
        $this->own->users()->attach($this->user->id, ['role' => 'owner', 'is_primary' => true, 'joined_at' => now()]);
    }

    // ---- helpers ---------------------------------------------------------------------------------

    /**
     * One company in InfoDot's answer about a person.
     *
     * @return array<string, mixed>
     */
    private function listed(string $uuid, string $name, string $role, bool $allowed = true, bool $personal = false): array
    {
        return [
            'uuid' => $uuid, 'name' => $name, 'personal' => $personal, 'role' => $role, 'infodot_role' => $role === 'editor' ? 'member' : $role,
            'access' => ['allowed' => $allowed, 'reason' => $allowed ? null : 'not_activated'],
        ];
    }

    /**
     * What InfoDot says about the person from now on.
     *
     * @param  list<array<string, mixed>>  $companies
     */
    private function infodotSays(array $companies, ?string $active = null, string $status = 'active'): void
    {
        $this->hub->people[self::PERSON] = [
            'contract' => 1,
            'platform' => 'agents',
            'person' => ['uuid' => self::PERSON, 'status' => $status, 'name' => 'Ada'],
            'active_company_uuid' => $active,
            'companies' => $status === 'active' ? $companies : [],
        ];
    }

    private function open(): TestResponse
    {
        return $this->signedIn()->get(route('dashboard'));
    }

    /**
     * The person's browser session, for one request. A test keeps one application for all its requests, and the
     * guards would otherwise hand a later request the person as an earlier one left them; a real request starts new,
     * with the session guard.
     */
    private function signedIn(): static
    {
        Auth::forgetGuards();

        return $this->actingAs($this->user->fresh(), 'web');
    }

    /** The business the person's session has open. */
    private function working(Organization $organization): void
    {
        session(['current_organization_id' => $organization->id]);
    }

    /**
     * A company that already exists here (its team and its organization), created by someone else, with the person in it.
     *
     * @return array{Team, Organization}
     */
    private function memberOf(string $uuid, string $name, string $teamRole = 'editor', string $orgRole = 'operator'): array
    {
        [$team, $organization] = $this->company($uuid, $name);
        $team->users()->attach($this->user->id, ['role' => $teamRole]);
        $organization->users()->attach($this->user->id, ['role' => $orgRole, 'is_primary' => false, 'joined_at' => now()]);

        return [$team, $organization];
    }

    /**
     * A company that exists here without the person.
     *
     * @return array{Team, Organization}
     */
    private function company(string $uuid, string $name): array
    {
        $creator = User::factory()->withPersonalTeam()->create();
        $team = Team::forceCreate(['user_id' => $creator->id, 'name' => $name, 'personal_team' => false, 'infodot_team_uuid' => $uuid]);
        $organization = Organization::factory()->create(['name' => $name, 'owner_id' => $creator->id, 'infodot_team_uuid' => $uuid]);
        $organization->users()->attach($creator->id, ['role' => 'owner', 'is_primary' => true, 'joined_at' => now()]);

        return [$team, $organization];
    }

    private function teamRole(Team $team): ?string
    {
        return DB::table('memberships')->where('team_id', $team->id)->where('user_id', $this->user->id)->value('role');
    }

    private function orgRole(Organization $organization): ?string
    {
        return DB::table('organization_user')->where('organization_id', $organization->id)->where('user_id', $this->user->id)->value('role');
    }

    private function inOrganization(Organization $organization): bool
    {
        return $this->orgRole($organization) !== null;
    }

    /**
     * A company at work: an agent the person deployed, a schedule they made for it that is due, a run they started, a
     * spending limit they set and a credential of the business they saved.
     *
     * @return array{organization: Organization, team: Team, agent: AgentDeployment, schedule: AgentTrigger, run: AgentRun}
     */
    private function acmeAtWork(): array
    {
        [$team, $organization] = $this->memberOf(self::ACME, 'Acme', 'admin', 'admin');

        return TenantContext::system(function () use ($team, $organization) {
            $agent = AgentDeployment::factory()->create(['organization_id' => $organization->id, 'status' => 'active', 'enable_memory' => false, 'deployed_by' => $this->user->id, 'name' => 'Invoice checker']);
            $schedule = AgentTrigger::create([
                'organization_id' => $organization->id, 'target_type' => 'agent', 'target_id' => $agent->id, 'kind' => AgentTrigger::SCHEDULE, 'name' => 'Daily summary',
                'instruction' => 'Write the daily summary.', 'is_active' => true, 'settings' => ['frequency' => 'daily', 'time' => '08:00', 'timezone' => 'UTC'],
                'next_run_at' => now()->subMinute(), 'created_by' => $this->user->id,
            ]);
            $run = AgentRun::create([
                'organization_id' => $organization->id, 'agent_deployment_id' => $agent->id, 'config_version_id' => $agent->published_version_id, 'trigger_type' => 'manual',
                'status' => AgentRun::FINISHED[0], 'summary' => 'Check the invoices', 'input' => 'x', 'limits' => [], 'started_at' => now()->subMinutes(2), 'finished_at' => now(),
                'initiated_by' => $this->user->id,
            ]);
            UsageBudget::create(['organization_id' => $organization->id, 'monthly_limit' => 50, 'warn_at_percent' => 80, 'stop_at_limit' => true, 'updated_by' => $this->user->id]);
            OrganizationSocialCredential::factory()->create(['organization_id' => $organization->id, 'updated_by' => $this->user->id]);

            return ['organization' => $organization, 'team' => $team, 'agent' => $agent, 'schedule' => $schedule, 'run' => $run];
        });
    }

    /**
     * Everything the company's agents run on, table by table, as it is now.
     *
     * @return array<string, string>
     */
    private function agentsAsTheyAre(): array
    {
        $state = [];

        foreach (['agent_deployments', 'agent_config_versions', 'agent_triggers', 'agent_runs', 'agent_run_steps', 'usage_budgets', 'organization_social_credentials', 'organizations', 'teams'] as $table) {
            $state[$table] = hash('sha256', (string) json_encode(DB::table($table)->orderBy('id')->get()));
        }

        return $state;
    }

    /** The snapshot of one Livewire component on a page, as the browser holds it. */
    private function snapshot(TestResponse $page, string $component): string
    {
        preg_match_all('/wire:snapshot="([^"]+)"/', (string) $page->getContent(), $all);

        foreach ($all[1] as $candidate) {
            $decoded = html_entity_decode($candidate, ENT_QUOTES);

            if ((json_decode($decoded, true)['memo']['name'] ?? null) === $component) {
                return $decoded;
            }
        }

        $this->fail("the $component component is not on the page");
    }

    /** The bell in the header of every signed-in page, as the browser holds it. */
    private function bell(): string
    {
        return $this->snapshot($this->open()->assertOk(), 'notification-bell');
    }

    /**
     * A real Livewire update request (the test harness skips persistent middleware): the bell doing $calls.
     *
     * @param  list<string>  $calls
     */
    private function press(string $snapshot, array $calls = ['markAllAsRead']): TestResponse
    {
        $this->signedIn();

        return $this->postJson(Livewire::getUpdateUri(), ['components' => [[
            'snapshot' => $snapshot,
            'updates' => [],
            'calls' => array_map(fn (string $method) => ['path' => '', 'method' => $method, 'params' => []], $calls),
        ]]], ['X-Livewire' => 'true']);
    }

    /** Every Dot Connect cache key read or written while $work ran. */
    private function connectCacheKeys(callable $work): array
    {
        $keys = [];
        $note = function ($event) use (&$keys): void {
            if (str_starts_with($event->key, 'dotconnect:')) {
                $keys[] = $event->key;
            }
        };
        Event::listen([CacheHit::class, CacheMissed::class, KeyWritten::class], $note);
        $work();

        return $keys;
    }

    /** @param  array<string, mixed>  $data */
    private function deliver(string $type, ?string $company, ?string $person, array $data = [], ?string $id = null): TestResponse
    {
        return $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->hub->pass(['aud' => 'agents']), 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', [
                'id' => $id ?? (string) Str::uuid(), 'type' => $type, 'version' => 1, 'sequence' => (int) (microtime(true) * 1_000_000),
                'company_uuid' => $company, 'person_uuid' => $person, 'occurred_at' => now()->toIso8601String(), 'data' => $data,
            ]);
    }

    /** @return list<string> the statements that removed a membership row (team or organization) while $work ran */
    private function membershipRemovals(callable $work): array
    {
        $this->writes = [];
        $this->counting = true;
        $work();
        $this->counting = false;

        // MariaDB writes names between backticks.
        $writes = array_map(fn (string $sql) => str_replace('`', '"', $sql), $this->writes);

        return array_values(array_filter($writes, fn (string $sql) => preg_match('/^\s*delete from "(memberships|organization_user)"/i', $sql) === 1));
    }

    /** One request by the signed-in person, with the browser session, handed straight to the middleware as if it had arrived at $route. */
    private function throughTheMiddleware(RoutingRoute $route): Response
    {
        Auth::forgetGuards();
        Auth::guard('web')->setUser($this->user->fresh());

        $request = Request::create('/'.preg_replace('/\{[^}]+\}/', '1', $route->uri()), $route->methods()[0]);
        $request->setLaravelSession(app('session.store'));
        $request->setRouteResolver(fn () => $route);

        return app(FollowBusinessContext::class)->handle($request, fn () => response('passed'));
    }

    // ---- off by default --------------------------------------------------------------------------

    public function test_the_switch_is_off_by_default_and_agents_names_itself_as_it_already_does_with_infodot(): void
    {
        $shipped = require base_path('packages/dot-connect/config/dotconnect.php');
        $own = require config_path('dotconnect.php');

        $this->assertFalse($shipped['enabled']);
        $this->assertArrayNotHasKey('enabled', $own);
        $this->assertSame('agents', $own['platform']);
        $this->assertSame((require config_path('ecosystem.php'))['infodot']['platform'], $own['platform']);
        $this->assertStringContainsString('DOTCONNECT_ENABLED=false', (string) file_get_contents(base_path('.env.example')));
    }

    public function test_with_connect_off_infodot_is_never_asked_and_events_are_not_received(): void
    {
        config(['dotconnect.enabled' => false]);
        [$team, $organization] = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);

        $keys = $this->connectCacheKeys(function (): void {
            $this->open()->assertOk();
            $this->press($this->bell())->assertOk();
        });

        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
        $this->deliver('member.removed', self::ACME, self::PERSON)->assertNotFound();
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertTrue($this->inOrganization($organization));
        $this->assertFalse(Cache::has(FollowInfoDotContext::appliedKey($this->user)));
    }

    public function test_with_connect_off_the_central_sign_in_reads_no_context_and_joins_no_company(): void
    {
        config(['dotconnect.enabled' => false]);
        [, $organization] = $this->company(self::ACME, 'Acme');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'admin')], self::ACME);
        $this->working($organization);

        app(AgentsProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON]);

        $this->assertSame(0, $this->hub->hits['context']);
        $this->assertSame(0, $this->user->fresh()->teams()->count());
        $this->assertFalse($this->inOrganization($organization));
        // What the sign-in already did is still done.
        $this->assertNull(session('current_organization_id'));
        $this->assertNotNull(session(ReverifyWithInfoDot::VERIFIED_AT));
    }

    public function test_an_account_not_linked_to_infodot_is_left_alone(): void
    {
        $local = User::factory()->create(['consent_records' => ['platform_terms' => ['accepted_at' => now()->toISOString()]]]);

        $this->actingAs($local, 'web')->get(route('dashboard'))->assertOk();

        $this->assertSame(0, $this->hub->hits['context']);
    }

    public function test_a_guest_is_left_alone(): void
    {
        $this->get(route('login'))->assertOk();
        $this->get(route('dashboard'))->assertRedirect();

        $this->assertSame(0, $this->hub->hits['context']);
    }

    public function test_a_person_infodot_does_not_know_is_left_alone(): void
    {
        [$team, $organization] = $this->memberOf(self::ACME, 'Acme');

        $this->open()->assertOk();

        $this->assertSame(1, $this->hub->hits['context']);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertTrue($this->inOrganization($organization));
    }

    // ---- where it sits ---------------------------------------------------------------------------

    public function test_the_context_is_followed_on_signed_in_pages_and_their_livewire_updates_before_the_business_is_decided(): void
    {
        $router = app('router');

        // Not in the web group: the home page, sign-in, the hand-off receiver, the legal pages and the webhooks are in it.
        $this->assertNotContains(FollowBusinessContext::class, $router->getMiddlewareGroups()['web']);
        $this->assertNotContains(FollowBusinessContext::class, $router->getMiddlewareGroups()['api']);
        $this->assertNotContains(FollowBusinessContext::class, app(HttpKernel::class)->getGlobalMiddleware());

        foreach (['dashboard', 'search', 'marketplace', 'agents.deployments', 'agents.chat', 'runs.index', 'runs.show', 'workflows.index', 'governance.audit', 'org.members', 'org.api-keys', 'billing.index', 'social.inbox'] as $name) {
            $route = $router->getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            // As the framework runs them: sorted by the priority list, where `org.context` stands before route model binding.
            $stack = $router->gatherRouteMiddleware($route);
            $follow = array_search(FollowBusinessContext::class, $stack, true);

            $this->assertNotFalse($follow, $name);
            $this->assertLessThan(array_search(OrganizationContextMiddleware::class, $stack, true), $follow, $name);
            $this->assertLessThan(array_search(SubstituteBindings::class, $stack, true), $follow, $name);
            $this->assertLessThan(array_search(EnsureCompanyEntitled::class, $stack, true), $follow, $name);
            // After the sign-in check and the session, never before them.
            $this->assertGreaterThan(array_search('Illuminate\Auth\Middleware\Authenticate:sanctum', $stack, true), $follow, $name);
        }

        // Every route that carries the company check carries the follow, and the other way round.
        foreach ($router->getRoutes() as $route) {
            $stack = $router->gatherRouteMiddleware($route);

            $this->assertSame(in_array(EnsureCompanyEntitled::class, $stack, true), in_array(FollowBusinessContext::class, $stack, true), $route->uri());
        }

        // Livewire runs a page's persistent middleware in the page's own order, so the follow is first there too.
        $persistent = app(PersistentMiddleware::class)->getPersistentMiddleware();
        $this->assertContains(FollowBusinessContext::class, $persistent);
        $this->assertContains(OrganizationContextMiddleware::class, $persistent);
        $this->assertContains(EnsureCompanyEntitled::class, $persistent);
    }

    public function test_public_and_machine_routes_do_not_carry_the_follow(): void
    {
        $router = app('router');
        $livewire = collect($router->getRoutes()->getRoutes())->filter(fn ($route) => str_starts_with($route->uri(), 'livewire'))->map->getName()->filter()->values()->all();
        $api = collect($router->getRoutes()->getRoutes())->filter(fn ($route) => str_starts_with($route->uri(), 'api/'))->map->getName()->filter()->values()->all();
        $this->assertNotEmpty($livewire);
        $this->assertContains('api.hooks', $api);
        $this->assertContains('api.v1.me', $api);
        $this->assertContains('api.v1.runs.show', $api);
        $this->assertContains('dotconnect.events', $api);

        $named = [
            'auth.ecosystem', 'terms.show', 'policy.show', 'invitations.show', 'invitations.accept', 'consent.show', 'organization.switch',
            'stripe.webhook', 'social.webhooks.verify', 'social.webhooks.receive', 'up.scheduler', 'ready', 'csp.report', 'guardian.health',
            'login', 'logout', 'profile.show', 'current-team.update', 'dotsso.callback', 'dotsso.backchannel', ...$api, ...$livewire,
        ];

        foreach ($named as $name) {
            $route = $router->getRoutes()->getByName($name);

            $this->assertNotNull($route, $name);
            $this->assertNotContains(FollowBusinessContext::class, $router->gatherRouteMiddleware($route), $name);
        }

        foreach (['/', 'up'] as $uri) {
            $route = collect($router->getRoutes()->getRoutes())->first(fn ($route) => $route->uri() === $uri && in_array('GET', $route->methods(), true));
            $this->assertNotNull($route, $uri);
            $this->assertNotContains(FollowBusinessContext::class, $router->gatherRouteMiddleware($route), $uri);
        }
    }

    // ---- following InfoDot during a session ------------------------------------------------------

    public function test_a_company_the_person_owns_in_infodot_appears_here_without_a_new_sign_in(): void
    {
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'owner')], self::ACME);

        $this->open()->assertOk();

        $team = Team::where('infodot_team_uuid', self::ACME)->first();
        $organization = Organization::where('infodot_team_uuid', self::ACME)->first();
        $this->assertNotNull($team);
        $this->assertNotNull($organization);
        $this->assertSame($this->user->id, $team->user_id);
        $this->assertSame('owner', $this->orgRole($organization));
        // During a session the person stays in the workspace they are working in.
        $this->assertTrue($this->user->fresh()->currentTeam->personal_team);
        $this->assertSame($this->own->id, session('current_organization_id'));
    }

    public function test_someone_added_to_an_existing_company_joins_its_team_and_its_organization_with_the_role_infodot_gives(): void
    {
        [$team, $organization] = $this->company(self::ACME, 'Acme');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')]);

        $this->open()->assertOk();

        $this->assertSame('editor', $this->teamRole($team));
        $this->assertSame('operator', $this->orgRole($organization));
    }

    public function test_an_ordinary_member_never_creates_someone_elses_company(): void
    {
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')]);

        $this->open()->assertOk();

        $this->assertSame(0, Team::where('infodot_team_uuid', self::ACME)->count());
        $this->assertSame(0, Organization::where('infodot_team_uuid', self::ACME)->count());
    }

    public function test_a_company_that_may_not_use_agents_is_not_created_and_keeps_its_members_where_they_are(): void
    {
        [$globexTeam, $globex] = $this->memberOf(self::GLOBEX, 'Globex');
        $this->working($globex);
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'owner', allowed: false), $this->listed(self::GLOBEX, 'Globex', 'admin', allowed: false)]);

        $this->open()->assertOk();

        $this->assertSame(0, Organization::where('infodot_team_uuid', self::ACME)->count());
        $this->assertSame('editor', $this->teamRole($globexTeam));
        $this->assertSame('operator', $this->orgRole($globex));
        // Nobody is moved during a session: the company check says what happened to this business.
        $this->assertSame($globex->id, session('current_organization_id'));
    }

    public function test_someone_removed_in_infodot_loses_the_business_within_a_minute_and_opens_their_own_workspace(): void
    {
        $acme = $this->acmeAtWork();
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'admin')]);
        $this->working($acme['organization']);
        $this->open()->assertOk();
        $this->signedIn()->get(route('runs.show', $acme['run']))->assertOk();
        $this->assertSame($acme['organization']->id, session('current_organization_id'));

        $this->infodotSays([]);
        $this->travel(61)->seconds();
        // The very request that applies the removal already answers from a business they still have: the run is the
        // company's, so it is not found for them.
        $this->signedIn()->get(route('runs.show', $acme['run']))->assertNotFound();

        $this->assertFalse($this->user->fresh()->belongsToTeam($acme['team']));
        $this->assertFalse($this->inOrganization($acme['organization']));
        $this->open()->assertOk();
        $this->assertSame($this->own->id, session('current_organization_id'));
    }

    public function test_nothing_about_the_companys_agents_changes_when_the_person_who_made_them_leaves(): void
    {
        config(['prism.default_provider' => 'scripted']);
        app(ScriptedGateway::class)->say('Summary.');
        $acme = $this->acmeAtWork();
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'admin')]);
        $this->working($acme['organization']);
        $this->open()->assertOk();
        $before = $this->agentsAsTheyAre();

        $this->infodotSays([]);
        $this->travel(61)->seconds();
        $this->open()->assertOk();
        $this->assertFalse($this->inOrganization($acme['organization']));

        // Byte for byte: the agent, its setup, the schedule, the run, the spending limit, the credential, the company.
        $this->assertSame($before, $this->agentsAsTheyAre());
        $this->assertSame($this->user->id, DB::table('agent_deployments')->where('id', $acme['agent']->id)->value('deployed_by'));
        $this->assertSame('active', DB::table('agent_deployments')->where('id', $acme['agent']->id)->value('status'));
        $this->assertSame($this->user->id, DB::table('agent_triggers')->where('id', $acme['schedule']->id)->value('created_by'));
        $this->assertSame($this->user->id, DB::table('agent_runs')->where('id', $acme['run']->id)->value('initiated_by'));

        // And the schedule the person made still fires for the company, as it did before.
        $this->artisan('agents:fire-schedules')->assertSuccessful();

        $started = TenantContext::system(fn () => AgentRun::where('trigger_type', 'schedule')->get());
        $this->assertCount(1, $started);
        $this->assertSame($acme['organization']->id, $started[0]->organization_id);
        $this->assertSame($acme['agent']->id, $started[0]->agent_deployment_id);
        $schedule = TenantContext::system(fn () => $acme['schedule']->fresh());
        $this->assertTrue((bool) $schedule->is_active);
        $this->assertTrue($schedule->next_run_at->isFuture());
    }

    public function test_the_api_keys_the_person_made_for_that_business_go_with_the_membership_as_at_the_older_sign_in(): void
    {
        [, $acme] = $this->memberOf(self::ACME, 'Acme');
        [, $globex] = $this->memberOf(self::GLOBEX, 'Globex');
        $forAcme = $this->user->createToken('acme', ['agents:read'])->accessToken;
        $forAcme->forceFill(['organization_id' => $acme->id])->save();
        $forGlobex = $this->user->createToken('globex', ['agents:read'])->accessToken;
        $forGlobex->forceFill(['organization_id' => $globex->id])->save();
        $someoneElses = User::factory()->create()->createToken('other', ['agents:read'])->accessToken;
        $someoneElses->forceFill(['organization_id' => $acme->id])->save();
        $this->infodotSays([$this->listed(self::GLOBEX, 'Globex', 'editor')]);

        $this->open()->assertOk();

        // The sync's own rule (SyncOrganizationsFromInfoDot::revoke): only this person's keys, only for the business they left.
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $forAcme->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $forGlobex->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $someoneElses->id]);
    }

    public function test_a_removal_goes_through_the_sign_in_syncs_own_revocation_exactly_once(): void
    {
        [$acmeTeam, $acme] = $this->memberOf(self::ACME, 'Acme');
        [$globexTeam, $globex] = $this->memberOf(self::GLOBEX, 'Globex');
        $this->infodotSays([$this->listed(self::GLOBEX, 'Globex', 'editor')]);

        $removals = $this->membershipRemovals(function (): void {
            $this->open()->assertOk();
            $this->open()->assertOk();
            $this->travel(61)->seconds();
            $this->open()->assertOk();
        });

        // One row from the team and one from the organization, each once.
        $this->assertCount(2, $removals);
        $this->assertCount(1, array_filter($removals, fn (string $sql) => str_contains($sql, '"memberships"')));
        $this->assertCount(1, array_filter($removals, fn (string $sql) => str_contains($sql, '"organization_user"')));
        $this->assertFalse($this->user->fresh()->belongsToTeam($acmeTeam));
        $this->assertFalse($this->inOrganization($acme));
        $this->assertTrue($this->user->fresh()->belongsToTeam($globexTeam));
        $this->assertTrue($this->inOrganization($globex));
        // Nothing but the membership goes: the company, its link to InfoDot and its other people stay.
        $this->assertSame(self::ACME, $acme->fresh()->infodot_team_uuid);
        $this->assertSame(1, $acme->users()->count());
    }

    public function test_the_only_removal_in_the_follow_is_the_syncs_own(): void
    {
        foreach (['Actions/Ecosystem/FollowInfoDotContext.php', 'Http/Middleware/FollowBusinessContext.php', 'Listeners/ApplyConnectEvent.php'] as $file) {
            $source = php_strip_whitespace(app_path($file)); // the code, without its comments

            foreach (['detach(', 'removeUser(', '->delete(', 'RemoveTeamMember', 'tokens(', 'AgentDeployment', 'AgentTrigger', 'AgentRun', 'UsageBudget', 'Credential'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $source, "$file must leave removal to the sign-in sync and the company's agents alone");
            }
        }
    }

    public function test_a_team_the_person_owns_here_is_never_left(): void
    {
        $team = Team::forceCreate(['user_id' => $this->user->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->user->switchTeam($team);
        $this->infodotSays([]);
        $refusals = 0;
        Log::listen(function ($logged) use (&$refusals, $team): void {
            $refusals += $logged->message === 'InfoDot no longer lists a company this person owns locally.' && ($logged->context['team_id'] ?? null) === $team->id && ($logged->context['user_id'] ?? null) === $this->user->id ? 1 : 0;
        });

        $removals = $this->membershipRemovals(function (): void {
            $this->open()->assertOk();
            $this->open()->assertOk();
        });

        // The sync's own words for it, once: the existing path was taken, and it refused.
        $this->assertSame(1, $refusals);
        $this->assertSame([], $removals);
        $this->assertSame($this->user->id, $team->fresh()->user_id);
        $this->assertSame($team->id, $this->user->fresh()->current_team_id);
    }

    public function test_the_person_who_created_a_companys_organization_here_follows_infodot_exactly_as_at_the_older_sign_in(): void
    {
        // The sync's own, existing rule (SyncOrganizationsFromInfoDot::revoke): access follows membership, not the
        // owner_id column. The organization keeps its creator on record and everything in it; it is said in the log.
        $organization = Organization::factory()->create(['name' => 'Acme', 'owner_id' => $this->user->id, 'infodot_team_uuid' => self::ACME]);
        $organization->users()->attach($this->user->id, ['role' => 'owner', 'is_primary' => false, 'joined_at' => now()]);
        $agent = TenantContext::system(fn () => AgentDeployment::factory()->create(['organization_id' => $organization->id, 'deployed_by' => $this->user->id]));
        $this->infodotSays([]);
        $notices = 0;
        Log::listen(function ($logged) use (&$notices, $organization): void {
            $notices += $logged->message === 'InfoDot no longer lists a company whose organization this person created here.' && ($logged->context['organization_id'] ?? null) === $organization->id && ($logged->context['user_id'] ?? null) === $this->user->id ? 1 : 0;
        });

        $this->open()->assertOk();
        $this->open()->assertOk();

        $this->assertSame(1, $notices);
        $this->assertFalse($this->inOrganization($organization));
        $this->assertSame($this->user->id, $organization->fresh()->owner_id);
        $this->assertNull($organization->fresh()->deleted_at);
        $this->assertSame('active', DB::table('agent_deployments')->where('id', $agent->id)->value('status'));
        // Their own workspace, which InfoDot knows nothing about, is never touched.
        $this->assertSame('owner', $this->orgRole($this->own));
    }

    public function test_a_role_changed_in_infodot_is_followed_and_an_unknown_role_gets_the_least_this_app_has(): void
    {
        [$team, $organization] = $this->memberOf(self::ACME, 'Acme', 'admin', 'admin');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'something_new')]);

        $this->open()->assertOk();

        $this->assertSame('viewer', $this->teamRole($team));
        $this->assertSame('viewer', $this->orgRole($organization));
    }

    public function test_a_renamed_company_is_renamed_here(): void
    {
        [$team, $organization] = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->listed(self::ACME, 'Acme Holdings', 'editor')]);

        $this->open()->assertOk();

        $this->assertSame('Acme Holdings', $team->fresh()->name);
        $this->assertSame('Acme Holdings', $organization->fresh()->name);
    }

    public function test_infodot_is_asked_once_a_minute_and_an_unchanged_answer_is_not_applied_again(): void
    {
        [, $organization] = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')]);

        $this->open()->assertOk();
        $this->open()->assertOk();
        $this->assertSame(1, $this->hub->hits['context']);

        // A change made here by hand survives an unchanged answer: the sync did not run again.
        $organization->users()->updateExistingPivot($this->user->id, ['role' => 'admin']);
        $this->travel(61)->seconds();
        $this->open()->assertOk();

        $this->assertSame(2, $this->hub->hits['context']);
        $this->assertSame('admin', $this->orgRole($organization));
    }

    public function test_an_unchanged_answer_writes_nothing_to_the_database_or_the_session(): void
    {
        [, $organization] = $this->memberOf(self::ACME, 'Acme');
        $this->working($organization);
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')]);
        $this->open()->assertOk();
        $session = session()->all();

        // The page's own writes, with Connect out of the way...
        config(['dotconnect.enabled' => false]);
        $this->writes = [];
        $this->counting = true;
        $this->open()->assertOk();
        $without = $this->writes;

        // ...and the same page with Connect following an answer it has already applied.
        config(['dotconnect.enabled' => true]);
        $this->writes = [];
        $keys = $this->connectCacheKeys(fn () => $this->open()->assertOk());
        $this->counting = false;

        $this->assertSame($without, $this->writes);
        $this->assertSame($session, session()->all());
        $this->assertSame(1, $this->hub->hits['context']);
        // Three cache reads (was InfoDot unreachable just now, the answer the package holds, the fingerprint applied last) and no cache write.
        $this->assertCount(3, $keys);
        $this->assertSame([FollowBusinessContext::unreachableKey($this->user), FollowInfoDotContext::appliedKey($this->user)], [$keys[0], $keys[2]]);
    }

    public function test_what_infodot_says_about_the_personal_workspace_is_kept_for_the_session(): void
    {
        $this->infodotSays([$this->listed('99999999-9999-4999-8999-999999999999', 'Ada', 'owner', allowed: true, personal: true)]);

        $this->open()->assertOk()->assertSessionHas(EnsureCompanyEntitled::PERSONAL, true);
    }

    public function test_when_infodot_cannot_be_reached_the_person_carries_on_and_it_is_logged_once_a_minute(): void
    {
        [$team, $organization] = $this->memberOf(self::ACME, 'Acme');
        $this->working($organization);
        $this->hub->down = true;
        $warnings = 0;
        Log::listen(function ($logged) use (&$warnings): void {
            $warnings += $logged->level === 'warning' && str_starts_with($logged->message, 'Dot Connect: the business context could not be read') ? 1 : 0;
        });

        $this->open()->assertOk();
        $this->open()->assertOk();
        $this->open()->assertOk();

        // One attempt and one line, not one per page.
        $this->assertCount(1, $this->hub->requests);
        $this->assertSame(1, $warnings);

        $this->travel(20)->minutes();
        $this->open()->assertOk();

        $this->assertCount(2, $this->hub->requests);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertTrue($this->inOrganization($organization));
        $this->assertSame($organization->id, session('current_organization_id'));
    }

    public function test_once_infodot_is_back_its_answer_is_followed_again(): void
    {
        [, $organization] = $this->memberOf(self::ACME, 'Acme');
        $this->hub->down = true;
        $this->open()->assertOk();

        $this->hub->down = false;
        $this->infodotSays([]);
        $this->open()->assertOk();
        $this->assertTrue($this->inOrganization($organization), 'InfoDot is left alone for a minute after it could not be reached');

        $this->travel(FollowBusinessContext::UNREACHABLE_SECONDS + 1)->seconds();
        $this->open()->assertOk();

        $this->assertFalse($this->inOrganization($organization));
    }

    public function test_a_person_infodot_has_suspended_is_signed_out(): void
    {
        [$team, $organization] = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([], null, 'suspended');

        $this->open()->assertRedirect(route('login'));

        $this->assertGuest('web');
        $this->assertTrue($this->user->fresh()->belongsToTeam($team), 'suspension ends the session, it does not rewrite the company');
        $this->assertTrue($this->inOrganization($organization));
    }

    public function test_a_suspended_person_working_through_livewire_is_told_they_are_signed_out(): void
    {
        $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')]);
        $bell = $this->bell();

        $this->infodotSays([], null, 'unverified');
        $this->travel(61)->seconds();
        $response = $this->press($bell);

        // The update is stopped before any component runs.
        $response->assertUnauthorized();
        $this->assertStringNotContainsString('"components"', (string) $response->getContent());
        $this->assertGuest('web');
    }

    // ---- Livewire, the pages' own timers and the public routes -----------------------------------

    public function test_a_livewire_action_follows_before_the_action_runs(): void
    {
        [, $organization] = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')]);
        $bell = $this->bell();

        $this->infodotSays([]);
        $this->travel(61)->seconds();
        $this->press($bell)->assertOk()->assertJsonStructure(['components']);

        $this->assertFalse($this->inOrganization($organization));
        $this->assertSame(2, $this->hub->hits['context']);
    }

    public function test_a_pages_own_timer_is_passed_straight_through_and_does_not_wait_on_infodot(): void
    {
        [, $organization] = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')]);
        $bell = $this->bell();
        $this->infodotSays([]); // InfoDot no longer lists the company: a followed request would remove the person
        $this->hub->down = true; // and a followed request would wait on it
        $this->travel(61)->seconds();
        $asked = count($this->hub->requests);

        $keys = $this->connectCacheKeys(function () use ($bell): void {
            // The timers that name a method, and the ones that call nothing at all (the dashboard, the run centre).
            $this->press($bell, ['refresh'])->assertOk()->assertJsonStructure(['components']);
            $this->press($bell, [])->assertOk()->assertJsonStructure(['components']);
        });

        $this->assertSame([], $keys, 'no cache read or write');
        $this->assertCount($asked, $this->hub->requests);
        $this->assertTrue($this->inOrganization($organization));
        $this->assertFalse(Cache::has(FollowBusinessContext::unreachableKey($this->user)));

        // The same update follows as soon as it carries anything else.
        $this->hub->down = false;
        $this->press($bell, ['refresh', 'markAllAsRead'])->assertOk();
        $this->assertFalse($this->inOrganization($organization));
    }

    public function test_a_timer_is_still_refused_from_the_database_once_the_membership_is_gone(): void
    {
        [, $organization] = $this->memberOf(self::ACME, 'Acme');
        $this->working($organization);
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')]);
        $bell = $this->bell();

        // Removed some other way (InfoDot's event, an administrator): no page is opened in between.
        $organization->users()->detach($this->user->id);

        // `org.context` asks the database on every update, so a page left open stops answering.
        $this->press($bell, ['refresh'])->assertForbidden();
    }

    public function test_the_pages_own_timers_are_the_ones_named_and_nothing_else_polls(): void
    {
        $polling = [];
        $views = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'), \FilesystemIterator::SKIP_DOTS));

        foreach ($views as $view) {
            $source = (string) file_get_contents($view->getPathname());

            // A timer with no method calls nothing; one with a method names it.
            if (preg_match_all('/wire:poll(?:\.[a-z0-9]+)*="([^"(]+)/', $source, $found) > 0) {
                array_push($polling, ...$found[1]);
            }

            foreach (['EventSource', 'text/event-stream', 'setInterval('] as $other) {
                $this->assertStringNotContainsString($other, $source, $view->getPathname());
            }
        }

        $polling = array_values(array_unique($polling));
        sort($polling);
        $expected = FollowBusinessContext::POLL_METHODS;
        sort($expected);
        $this->assertSame($expected, $polling, 'a new timer follows on every tick until its method is named in FollowBusinessContext::POLL_METHODS on purpose');
    }

    public function test_a_persons_own_data_rights_are_passed_straight_through(): void
    {
        [, $organization] = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([], null, 'suspended'); // a followed request would sign the person out
        $router = app('router');

        $keys = $this->connectCacheKeys(function () use ($router): void {
            foreach (FollowBusinessContext::OWN_DATA as $name) {
                $route = $router->getRoutes()->getByName($name);
                $this->assertNotNull($route, $name);
                $this->assertSame('passed', $this->throughTheMiddleware($route)->getContent(), $name);
            }
        });

        $this->assertSame([], $keys);
        $this->assertSame([], $this->hub->requests);
        $this->assertTrue($this->inOrganization($organization));

        // The same request at any other address in the group follows.
        $this->assertNotSame('passed', $this->throughTheMiddleware($router->getRoutes()->getByName('dashboard'))->getContent());
    }

    public function test_public_and_machine_endpoints_do_no_work_even_for_a_signed_in_member_or_a_remembered_browser(): void
    {
        [, $organization] = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]); // a followed request would remove the person
        $this->user->forceFill(['remember_token' => Str::random(60)])->save();
        $recaller = $this->user->id.'|'.$this->user->remember_token.'|'.$this->user->password;
        $run = TenantContext::system(fn () => AgentRun::create([
            'organization_id' => $organization->id, 'agent_deployment_id' => ($agent = AgentDeployment::factory()->create(['organization_id' => $organization->id]))->id,
            'config_version_id' => $agent->published_version_id, 'trigger_type' => 'manual', 'status' => AgentRun::FINISHED[0], 'summary' => 's', 'input' => 'x', 'limits' => [],
        ]));

        $visit = function () use ($run): void {
            $this->get('/');
            $this->get(route('terms.show'))->assertOk();
            $this->get(route('policy.show'))->assertOk();
            $this->get('/up');
            $this->get(route('up.scheduler'));
            $this->get(route('ready'));
            $this->get(route('login'));
            $this->get('/no-such-page')->assertNotFound();
            $this->get(route('invitations.show', ['token' => 'nothing']));
            // Each refuses in its own way (no signature, no token, wrong origin): what matters is that none of them follows.
            $this->post(route('auth.ecosystem'), ['token' => 'nothing']);
            $this->get('/auth/ecosystem');
            $this->post(route('stripe.webhook'), []);
            $this->get(route('social.webhooks.verify', ['platform' => 'facebook']));
            $this->post(route('social.webhooks.receive', ['platform' => 'facebook']), []);
            $this->postJson(route('csp.report'), ['csp-report' => ['effective-directive' => 'img-src', 'blocked-uri' => 'https://example.test']]);
            $this->get(route('guardian.health'));
            $this->postJson('/api/hooks/'.Str::uuid(), ['x' => 1]);
            $this->getJson('/api/v1/me');
            $this->getJson('/api/v1/runs/'.$run->getRouteKey());
            $this->getJson('/api/v1/deployments');
            $this->getJson('/api/connect/v1/health');
        };

        $keys = $this->connectCacheKeys(function () use ($visit, $recaller): void {
            // A browser that carries a "remember me" cookie from this site, and no session.
            $this->withCookie(Auth::guard('web')->getRecallerName(), $recaller);
            $visit();

            // A member of the company, signed in.
            $this->signedIn();
            $visit();
        });

        $this->assertSame([], array_values(array_filter($keys, fn (string $key) => ! str_starts_with($key, 'dotconnect:jwks'))), 'no cache read or write for the person');
        $this->assertSame(0, $this->hub->hits['context']);
        $this->assertTrue($this->inOrganization($organization));
    }

    public function test_a_request_with_an_api_key_does_not_follow(): void
    {
        [, $organization] = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);
        $token = $this->user->createToken('reader', ['read']);
        $token->accessToken->forceFill(['organization_id' => $organization->id])->save();

        $this->withToken($token->plainTextToken)->get(route('dashboard'));
        $this->withToken($token->plainTextToken)->getJson('/api/v1/me')->assertOk();
        $this->withToken($token->plainTextToken)->getJson('/api/v1/deployments');

        $this->assertSame([], $this->hub->requests);
        $this->assertTrue($this->inOrganization($organization));
    }

    // ---- central sign-in -------------------------------------------------------------------------

    public function test_at_sign_in_the_person_joins_the_companies_infodot_lists_and_opens_in_the_one_they_are_working_in(): void
    {
        [$acmeTeam, $acme] = $this->company(self::ACME, 'Acme');
        [$globexTeam, $globex] = $this->company(self::GLOBEX, 'Globex');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor'), $this->listed(self::GLOBEX, 'Globex', 'admin')], self::GLOBEX);

        app(AgentsProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON]);

        $this->assertSame('editor', $this->teamRole($acmeTeam));
        $this->assertSame('operator', $this->orgRole($acme));
        $this->assertSame('admin', $this->teamRole($globexTeam));
        $this->assertSame('admin', $this->orgRole($globex));
        $this->assertSame($globexTeam->id, $this->user->fresh()->current_team_id);
        $this->assertSame($globex->id, session('current_organization_id'));
        $this->assertNotNull(session(ReverifyWithInfoDot::VERIFIED_AT));
    }

    public function test_at_sign_in_the_answer_is_applied_even_when_it_is_the_one_applied_last(): void
    {
        [$team, $acme] = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')], self::ACME);
        $this->open()->assertOk();
        $this->assertSame($this->own->id, session('current_organization_id'));

        app(AgentsProvisioner::class)->afterSignIn($this->user->fresh(), ['sub' => self::PERSON]);

        $this->assertSame($acme->id, session('current_organization_id'));
        $this->assertSame($team->id, $this->user->fresh()->current_team_id);
    }

    public function test_sign_in_still_completes_when_infodot_cannot_be_asked(): void
    {
        [$team, $organization] = $this->memberOf(self::ACME, 'Acme');
        $this->hub->down = true;
        $warnings = 0;
        Log::listen(function ($logged) use (&$warnings): void {
            $warnings += $logged->level === 'warning' && $logged->message === 'Dot Connect: the business context could not be read at sign-in.' ? 1 : 0;
        });

        app(AgentsProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON]);

        $this->assertSame(1, $warnings);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertTrue($this->inOrganization($organization));
        $this->assertNotNull(session(ReverifyWithInfoDot::VERIFIED_AT));
    }

    // ---- events from InfoDot ---------------------------------------------------------------------

    public function test_an_event_is_applied_once(): void
    {
        $listeners = Event::getRawListeners()[ConnectEventReceived::class] ?? [];

        // Registered by hand in EventServiceProvider, and not found a second time: this app does not discover listeners.
        $this->assertSame([ApplyConnectEvent::class], $listeners);
    }

    public function test_a_removal_event_asks_infodot_now_and_the_person_leaves_at_once_with_the_agents_untouched(): void
    {
        $acme = $this->acmeAtWork();
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'admin')]);
        $this->working($acme['organization']);
        $this->open()->assertOk();
        $before = $this->agentsAsTheyAre();

        $this->infodotSays([]);
        $this->deliver('member.removed', self::ACME, self::PERSON)->assertOk()->assertExactJson(['status' => 'accepted']);

        $this->assertFalse($this->user->fresh()->belongsToTeam($acme['team']));
        $this->assertFalse($this->inOrganization($acme['organization']));
        $this->assertSame($before, $this->agentsAsTheyAre());

        // No page was opened in between, and InfoDot is not asked again. The session still names the business they
        // left, so the next page is refused by `org.context` as for any removed member, and the one after opens
        // their own workspace.
        $asked = $this->hub->hits['context'];
        $this->flushHeaders();
        $this->working($acme['organization']);
        $this->signedIn()->get(route('runs.show', $acme['run']))->assertForbidden();
        $this->open()->assertOk();
        $this->assertSame($this->own->id, session('current_organization_id'));
        $this->assertSame($asked, $this->hub->hits['context']);
    }

    public function test_an_event_delivered_twice_is_applied_once(): void
    {
        [$team, $organization] = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);
        $id = (string) Str::uuid();

        $removals = $this->membershipRemovals(function () use ($id): void {
            $this->deliver('member.removed', self::ACME, self::PERSON, id: $id)->assertOk()->assertExactJson(['status' => 'accepted']);
            $this->deliver('member.removed', self::ACME, self::PERSON, id: $id)->assertOk()->assertExactJson(['status' => 'duplicate']);
            // The same change under a new id (InfoDot sent it again after a failure it only thought it had).
            $this->deliver('member.removed', self::ACME, self::PERSON)->assertOk();
        });

        $this->assertCount(2, $removals); // the team row and the organization row, each once
        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
        $this->assertFalse($this->inOrganization($organization));
        $this->assertSame(1, DB::table('dotconnect_events')->where('event_id', $id)->count());
    }

    public function test_a_removal_event_infodot_does_not_bear_out_removes_nobody(): void
    {
        [$team, $organization] = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')]);

        $this->deliver('member.removed', self::ACME, self::PERSON)->assertOk();

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertTrue($this->inOrganization($organization));
    }

    public function test_a_removal_event_never_detaches_the_teams_owner_here(): void
    {
        $team = Team::forceCreate(['user_id' => $this->user->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->infodotSays([]);

        $this->deliver('member.removed', self::ACME, self::PERSON)->assertOk();

        $this->assertSame($this->user->id, $team->fresh()->user_id);
        $this->assertTrue($this->user->fresh()->ownsTeam($team->fresh()));
    }

    public function test_an_added_or_role_change_event_is_followed_at_once(): void
    {
        [$team, $organization] = $this->company(self::ACME, 'Acme');

        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')]);
        $this->deliver('member.added', self::ACME, self::PERSON, ['role' => 'editor'])->assertOk();
        $this->assertSame('editor', $this->teamRole($team));
        $this->assertSame('operator', $this->orgRole($organization));

        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'admin')]);
        $this->deliver('member.role_changed', self::ACME, self::PERSON, ['role' => 'admin'])->assertOk();
        $this->assertSame('admin', $this->teamRole($team));
        $this->assertSame('admin', $this->orgRole($organization));
    }

    public function test_an_event_that_cannot_be_checked_with_infodot_is_refused_so_it_is_sent_again(): void
    {
        [, $organization] = $this->memberOf(self::ACME, 'Acme');
        $jwt = $this->hub->pass(['aud' => 'agents']);
        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$jwt, 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => (string) Str::uuid(), 'type' => 'company.updated', 'version' => 1, 'sequence' => 1, 'company_uuid' => self::GLOBEX, 'occurred_at' => now()->toIso8601String()])
            ->assertOk(); // the signing key is now held

        $this->hub->down = true;
        $id = (string) Str::uuid();
        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$jwt, 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => $id, 'type' => 'member.removed', 'version' => 1, 'sequence' => 2, 'company_uuid' => self::ACME, 'person_uuid' => self::PERSON, 'occurred_at' => now()->toIso8601String()])
            ->assertStatus(500);

        $this->assertTrue($this->inOrganization($organization));
        $this->assertDatabaseMissing('dotconnect_events', ['event_id' => $id]);
    }

    public function test_a_renamed_company_arrives_as_an_event(): void
    {
        [$team, $organization] = $this->memberOf(self::ACME, 'Acme');

        $this->deliver('company.updated', self::ACME, null, ['name' => 'Acme Holdings', 'changed' => ['name']])->assertOk();

        $this->assertSame('Acme Holdings', $team->fresh()->name);
        $this->assertSame('Acme Holdings', $organization->fresh()->name);
    }

    public function test_an_event_about_a_company_or_person_unknown_here_or_a_closed_company_changes_nothing(): void
    {
        $acme = $this->acmeAtWork();
        $before = $this->agentsAsTheyAre();

        $this->deliver('member.removed', self::ACME, 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb')->assertOk();
        $this->deliver('company.updated', self::GLOBEX, null, ['name' => 'Globex'])->assertOk();
        $this->deliver('company.closed', self::ACME, null)->assertOk();

        $this->assertSame('admin', $this->orgRole($acme['organization']));
        $this->assertSame(self::ACME, $acme['organization']->fresh()->infodot_team_uuid);
        $this->assertSame(0, Organization::where('infodot_team_uuid', self::GLOBEX)->count());
        $this->assertSame($before, $this->agentsAsTheyAre());
    }

    public function test_only_infodot_may_deliver_events(): void
    {
        [, $organization] = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);

        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->hub->pass(['aud' => 'agents', 'azp' => 'files']), 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => (string) Str::uuid(), 'type' => 'member.removed', 'version' => 1, 'sequence' => 1, 'company_uuid' => self::ACME, 'person_uuid' => self::PERSON, 'occurred_at' => now()->toIso8601String()])
            ->assertForbidden();
        $this->flushHeaders()->postJson('/api/connect/v1/events', [])->assertUnauthorized();

        $this->assertTrue($this->inOrganization($organization));
    }
}
