<?php

/*
 * Six processes work in the same business at the same moment. Everybody gets an answer they can understand, no limit is passed, nothing happens
 * twice and nothing is lost. The test suite cannot show this: it has one connection. It commits rows: never for a real database.
 */

use App\Actions\Agents\CreateAgentAction;
use App\Actions\Agents\DeployAgentAction;
use App\Actions\Agents\PublishAgentVersionAction;
use App\Actions\Agents\SaveAgentDraftAction;
use App\Actions\Agents\SaveBusinessTemplateAction;
use App\Actions\Agents\SaveCustomToolAction;
use App\Actions\Agents\StartRunAction;
use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Actions\Ecosystem\SyncTeamsFromInfoDot;
use App\Actions\Fortify\CreateNewUser;
use App\Actions\Governance\ProcessRetentionPurgeAction;
use App\Actions\Skills\RecordSkillScoreAction;
use App\DTOs\Agents\CreateAgentData;
use App\DTOs\Agents\DeployAgentData;
use App\DTOs\Agents\PublishAgentVersionData;
use App\DTOs\Agents\SaveAgentDraftData;
use App\DTOs\Agents\SaveBusinessTemplateData;
use App\DTOs\Agents\SaveCustomToolData;
use App\DTOs\Agents\StartRunData;
use App\DTOs\Governance\ProcessApprovalData;
use App\DTOs\Governance\ProcessRetentionPurgeData;
use App\Models\Agent;
use App\Models\AgentApproval;
use App\Models\AgentConfigVersion;
use App\Models\AgentDeployment;
use App\Models\AgentRun;
use App\Models\AgentSkill;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\RetentionPurgeProposal;
use App\Models\SubscriptionPlan;
use App\Models\UsageBudget;
use App\Models\User;
use App\Services\Agents\AgentConfig;
use App\Services\Approvals\ApprovalDecision;
use App\Services\Governance\AuditChain;
use App\Services\Insights\BudgetWatch;
use App\Services\Runs\Journal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
(require __DIR__.'/../../bootstrap/app.php')->make(Kernel::class)->bootstrap();
// Laravel shows an error it was not expecting and then ends with success: here that has to count as a failure.
set_exception_handler(function (Throwable $e): void {
    fwrite(STDERR, 'FAIL '.$e::class.': '.$e->getMessage().' at '.$e->getFile().':'.$e->getLine()."\n");
    exit(1);
});
app()->isProduction() && exit('never in production');

if (isset($argv[1])) {
    $n = (int) $argv[2];
    $id = json_decode($argv[4], true);
    $owner = User::findOrFail($id['owner']);
    Auth::setUser($owner);
    session(['current_organization_id' => $id['business']]);
    $agent = AgentDeployment::withoutGlobalScopes()->findOrFail($id['agent']);
    $draft = isset($id['draft']) ? AgentConfigVersion::withoutGlobalScopes()->findOrFail($id['draft']) : null;
    $approval = isset($id['approval']) ? AgentApproval::withoutGlobalScopes()->findOrFail($id['approval']) : null;
    $run = isset($id['run']) ? AgentRun::withoutGlobalScopes()->findOrFail($id['run']) : null;
    $purge = isset($id['purge']) ? RetentionPurgeProposal::findOrFail($id['purge']) : null;
    $argv[1] === 'purge' && Gate::before(fn () => true);
    $do = match ($argv[1]) {
        'draft' => fn () => app(SaveAgentDraftAction::class)->execute($agent, new SaveAgentDraftData($owner->id, ['instructions' => "You answer questions about orders for our customers. Look the order up first, say when it was sent, and ask a person when you do not know. Version {$n}."] + AgentConfig::defaults())),
        'publish' => fn () => app(PublishAgentVersionAction::class)->execute($draft, new PublishAgentVersionData($owner->id)),
        'tool' => fn () => app(SaveCustomToolAction::class)->execute(new SaveCustomToolData($owner, $id['business'], 'look_up', 'Look up', 'Looks up', 'GET', 'https://8.8.8.8/orders', [], ['type' => 'object', 'properties' => []])),
        'template' => fn () => app(SaveBusinessTemplateAction::class)->execute($agent, new SaveBusinessTemplateData($owner, 'Our helper')),
        'create' => fn () => app(CreateAgentAction::class)->execute(new CreateAgentData($id['business'], $owner->id, "Made {$n}", 'Helper')),
        'limit' => fn () => app(DeployAgentAction::class)->execute(new DeployAgentData($id['catalogue'], $id['business'], $owner->id, "More {$n}", 'advisory')),
        'request' => fn () => app(StartRunAction::class)->execute($agent, new StartRunData('Do this', idempotencyKey: 'same-key', deferred: true)),
        'case' => fn () => app(StartRunAction::class)->execute($agent, new StartRunData('Do this', idempotencyKey: ['key-a', 'KEY-A', 'Key-a', 'key-A', 'kéy-a', 'key-ä'][$n], deferred: true)),
        'journal' => fn () => app(Journal::class)->write($run, 'system', "Line {$n}"),
        'approve' => fn () => app(ApprovalDecision::class)->apply($approval, $owner, new ProcessApprovalData($approval->id, 'approved')),
        'purge' => fn () => app(ProcessRetentionPurgeAction::class)->execute($purge, new ProcessRetentionPurgeData($purge->id, 'approved')),
        'score' => fn () => app(RecordSkillScoreAction::class)->execute($id['skill'], $agent->id, $id['business'], 'completed', 80.0, 100),
        'budget' => fn () => app(BudgetWatch::class)->check($id['business']),
        // Five save an entry and take their time to finish; the sixth seals meanwhile.
        'audit' => function () use ($n, $id) {
            if ($n === 5) {
                for ($i = 0; $i < 12; $i++) {
                    app(AuditChain::class)->seal();
                    usleep(40000);
                }

                return;
            }
            usleep($n * 20000);
            DB::transaction(function () use ($n, $id) {
                AuditLog::factory()->create(['organization_id' => $id['business'], 'event' => "race.{$n}"]);
                usleep((5 - $n) * 60000);
            }, 5);
        },
        'company' => fn () => app(SyncTeamsFromInfoDot::class)(User::findOrFail($id['people'][$n]), ['teams' => [['uuid' => $id['uuid'], 'name' => 'New company', 'role' => 'admin', 'entitled' => true]], 'current_team_uuid' => $id['uuid']]),
        'person' => fn () => app(ProvisionUserFromInfoDot::class)->create("new{$id['business']}@example.test", 'New Person', $id['uuid']),
        'register' => fn () => app(CreateNewUser::class)->create(['name' => "Thandi{$id['business']} {$n}", 'email' => "t{$n}.{$id['business']}@example.test", 'password' => $id['secret'], 'password_confirmation' => $id['secret'], 'terms' => true]),
    };
    DB::connection()->getPdo();
    while (microtime(true) < (float) $argv[3]) {
        usleep(200);
    }
    try {
        $do();
        echo 'fine';
    } catch (ValidationException|AuthorizationException|InvalidArgumentException $e) {
        echo 'refused';
    } catch (RuntimeException $e) {
        if (! str_contains($e->getMessage(), 'is already approved')) {
            throw $e;
        }
        echo 'refused';
    }
    exit(0);
}

/** @return array<string, int> what the six said */
function six(string $what, array $ids): array
{
    $start = sprintf('%.4F', microtime(true) + 1.4);
    $all = array_map(fn (int $n): Process => new Process([PHP_BINARY, __FILE__, $what, (string) $n, $start, json_encode($ids)], timeout: 60, env: [
        'APP_ENV' => 'testing', 'AI_PROVIDER' => 'mock', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'AGENTS_QUEUE_CONNECTION' => 'sync',
        'MAIL_MAILER' => 'array', 'BROADCAST_CONNECTION' => 'null', 'ALLOW_REGISTRATION' => 'true',
    ]), range(0, 5));
    array_walk($all, fn (Process $p) => $p->start());
    array_walk($all, fn (Process $p) => $p->wait());

    return array_count_values(array_map(fn (Process $p): string => $p->isSuccessful() ? $p->getOutput() : 'ERROR '.trim(preg_replace('/\s+/', ' ', mb_substr(preg_replace('/ in \/.*/s', '', $p->getErrorOutput().$p->getOutput()), 0, 260))), $all));
}

$bad = 0;
$say = function (string $what, int $round, bool $ok, array $said, string $found, array $want = ['fine' => 6]) use (&$bad): void {
    ksort($said);
    $ok = $ok && $said === $want;
    $bad += $ok ? 0 : 1;
    echo $ok ? 'ok   ' : 'FAIL ', "round {$round}, {$what}: {$found}; ", json_encode($said), "\n";
};

for ($round = 1; $round <= 2; $round++) {
    $owner = User::factory()->create(['email' => 'race-'.str()->uuid().'@example.test']);
    $business = Organization::factory()->create(['owner_id' => $owner->id, 'plan' => 'race', 'domain' => Str::uuid().'.test']);
    $business->users()->attach($owner->id, ['role' => 'owner', 'is_primary' => true, 'joined_at' => now()]);
    session(['current_organization_id' => $business->id]);
    Auth::setUser($owner);
    $agent = AgentDeployment::factory()->create(['organization_id' => $business->id, 'responsibility' => 'Answers customers who ask where their order is']);
    $ids = ['owner' => $owner->id, 'business' => $business->id, 'agent' => $agent->id];
    $versions = fn () => DB::table('agent_config_versions')->where('agent_deployment_id', $agent->id);

    $said = six('draft', $ids);
    $found = $versions()->where('state', 'draft')->count();
    $say('one agent changed by six', $round, $found === 1, $said, "{$found} draft");

    $said = six('publish', $ids + ['draft' => $versions()->where('state', 'draft')->min('id')]);
    $found = [$versions()->where('state', 'published')->count(), DB::table('audit_logs')->where('organization_id', $business->id)->where('event', 'agent.version_published')->count()];
    $say('one draft published six times', $round, $found === [1, 1], $said, "{$found[0]} live version, written down {$found[1]} time", ['fine' => 1, 'refused' => 5]);

    $said = six('tool', $ids);
    $found = DB::table('custom_tools')->where('organization_id', $business->id)->orderBy('version')->pluck('version')->map(fn ($v) => (int) $v)->all();
    $say('six versions of one tool', $round, $found === range(1, 6), $said, implode(' ', $found));

    $said = six('template', $ids);
    $found = DB::table('business_templates')->where('organization_id', $business->id)->orderBy('version')->pluck('version')->map(fn ($v) => (int) $v)->all();
    $say('six versions of one template', $round, $found === range(1, 6), $said, implode(' ', $found));

    DB::table('agent_categories')->where('slug', 'business-own')->update(['slug' => "own-{$business->id}"]);
    DB::table('agent_departments')->where('slug', 'business-own')->update(['slug' => "own-{$business->id}"]);
    $said = six('create', $ids);
    $found = DB::table('agent_deployments')->where('organization_id', $business->id)->where('name', 'like', 'Made %')->count();
    $say('six first agents of their own', $round, $found === 6, $said, "{$found} agents");

    SubscriptionPlan::query()->updateOrCreate(['slug' => 'race'], SubscriptionPlan::factory()->make(['slug' => 'race', 'max_agents' => 3])->getAttributes());
    $said = six('limit', $ids + ['catalogue' => Agent::factory()->create(['status' => 'published'])->id]);
    $found = DB::table('agent_deployments')->where('organization_id', $business->id)->whereIn('status', ['active', 'paused'])->count();
    $say('six more agents with two places left', $round, $found === 3, $said, "{$found} of 3", ['fine' => 2, 'refused' => 4]);
    SubscriptionPlan::where('slug', 'race')->update(['max_agents' => -1]);

    $said = six('request', $ids);
    $found = DB::table('agent_runs')->where('organization_id', $business->id)->where('idempotency_key', 'same-key')->count();
    $say('one request sent six times', $round, $found === 1, $said, "{$found} run");

    $before = DB::table('agent_runs')->where('organization_id', $business->id)->count();
    $said = six('case', $ids);
    $found = DB::table('agent_runs')->where('organization_id', $business->id)->count() - $before;
    $say('six keys that differ in capitals and accents', $round, $found === 6, $said, "{$found} runs");

    $run = DB::table('agent_runs')->where('organization_id', $business->id)->min('id');
    $said = six('journal', $ids + ['run' => $run]);
    $found = DB::table('agent_run_steps')->where('agent_run_id', $run)->orderBy('sequence')->pluck('sequence')->map(fn ($v) => (int) $v)->all();
    $say('six lines in one journal', $round, $found === range(1, 6), $said, implode(' ', $found));

    $approval = AgentApproval::factory()->create(['organization_id' => $business->id, 'agent_deployment_id' => $agent->id, 'requested_from' => $owner->id, 'risk_level' => 'low']);
    $said = six('approve', $ids + ['approval' => $approval->id]);
    $found = DB::table('agent_approval_events')->where('agent_approval_id', $approval->id)->count();
    $say('one question answered six times', $round, $found === 1, $said, "{$found} answer", ['fine' => 1, 'refused' => 5]);

    $purge = RetentionPurgeProposal::forceCreate(['model_class' => AuditLog::class, 'eligible_count' => 0, 'retention_summary' => 'Old entries', 'status' => 'pending']);
    $said = six('purge', $ids + ['purge' => $purge->id]);
    $found = DB::table('audit_logs')->where('auditable_id', $purge->id)->where('event', 'retention_purge.approved')->count();
    $say('one clean-up approved six times', $round, $found === 1, $said, "done {$found} time", ['fine' => 1, 'refused' => 5]);

    $skill = AgentSkill::factory()->create();
    $said = six('score', $ids + ['skill' => $skill->id]);
    $score = DB::table('agent_skill_scores')->where('skill_id', $skill->id)->get();
    $say('six results of one skill', $round, $score->count() === 1 && (int) $score[0]->successful_executions === 6 && (float) $score[0]->success_rate === 100.0, $said, $score->count().' score of '.($score[0]->successful_executions ?? 0).' results');

    UsageBudget::create(['organization_id' => $business->id, 'monthly_limit' => 10, 'warn_at_percent' => 50, 'stop_at_limit' => false]);
    DB::table('agent_runs')->where('id', $run)->update(['cost' => 9]);
    $told = DB::table('platform_notifications')->where('organization_id', $business->id)->where('type', 'budget_warning')->count();
    $said = six('budget', $ids);
    $found = DB::table('platform_notifications')->where('organization_id', $business->id)->where('type', 'budget_warning')->count() - $told;
    $say('the budget warning is due six times', $round, $found === 1, $said, "told {$found} time");

    app(AuditChain::class)->seal();
    $said = six('audit', $ids);
    $found = DB::table('audit_logs')->where('organization_id', $business->id)->where('event', 'like', 'race.%')->count();
    Carbon::setTestNow(now()->addMinutes(2));
    while (app(AuditChain::class)->seal() > 0) {
        continue;
    }
    Carbon::setTestNow();
    $wrong = count(app(AuditChain::class)->verify());
    $say('entries saved while others are sealed', $round, $found === 5 && $wrong === 0, $said, "{$found} entries, {$wrong} breaks in the chain");

    $people = array_map(fn () => User::factory()->create(['email' => 'race-'.str()->uuid().'@example.test'])->id, range(0, 5));
    $uuid = (string) Str::uuid();
    $said = six('company', $ids + ['people' => $people, 'uuid' => $uuid]);
    $found = [DB::table('teams')->where('infodot_team_uuid', $uuid)->count(), DB::table('organizations')->where('infodot_team_uuid', $uuid)->count(), DB::table('organization_user')->whereIn('user_id', $people)->count()];
    $say('six people of a new company sign in', $round, $found === [1, 1, 6], $said, "{$found[1]} company, {$found[2]} people");

    $said = six('person', $ids + ['uuid' => (string) Str::uuid()]);
    $found = DB::table('users')->where('email', "new{$business->id}@example.test")->count();
    $say('one new person signs in on six screens', $round, $found === 1, $said, "{$found} account");

    $said = six('register', $ids + ['secret' => Str::password(20)]);
    $found = DB::table('organizations')->where('slug', 'like', "thandi{$business->id}%")->count();
    $say('six people with one first name register', $round, $found === 6, $said, "{$found} businesses");
}
exit($bad === 0 ? 0 : 1);
