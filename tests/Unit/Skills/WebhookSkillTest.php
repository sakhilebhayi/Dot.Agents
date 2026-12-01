<?php

namespace Tests\Unit\Skills;

use App\Models\AgentDeployment;
use App\Models\AgentSkill;
use App\Models\AgentTask;
use App\Models\Organization;
use App\Services\Http\UrlGuard;
use App\Skills\WebhookSkill;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WebhookSkillTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // No real DNS in tests: every name is public unless a test says otherwise.
        $this->app->instance(UrlGuard::class, new UrlGuard(fn (string $host) => match ($host) {
            'rebinding.example' => ['10.0.0.5'],
            default => ['93.184.216.34'],
        }));
    }

    private function skillRecord(array $overrides = []): AgentSkill
    {
        return AgentSkill::factory()->webhook(organizationId: Organization::factory()->create()->id)->create($overrides);
    }

    public function test_successful_response_maps_to_a_completed_result(): void
    {
        $skill = $this->skillRecord();

        Http::fake([
            $skill->webhook_url => Http::response([
                'status' => 'completed',
                'output' => ['sku_count' => 42],
                'confidence' => 88.5,
                'findings' => ['low stock on SKU-1'],
                'recommendations' => ['reorder SKU-1'],
            ], 200),
        ]);

        $result = (new WebhookSkill($skill))->execute(['query' => 'low stock']);

        $this->assertSame('completed', $result->status);
        $this->assertSame(['sku_count' => 42], $result->output);
        $this->assertSame(88.5, $result->confidence);
        $this->assertSame(['low stock on SKU-1'], $result->findings);
    }

    public function test_webhook_reported_failure_maps_to_a_failed_result(): void
    {
        $skill = $this->skillRecord();

        Http::fake([
            $skill->webhook_url => Http::response([
                'status' => 'failed',
                'output' => ['error' => 'inventory API unreachable'],
            ], 200),
        ]);

        $result = (new WebhookSkill($skill))->execute([]);

        $this->assertSame('failed', $result->status);
        $this->assertSame('inventory API unreachable', $result->output['error']);
    }

    public function test_non_2xx_response_maps_to_a_failed_result_not_an_exception(): void
    {
        $skill = $this->skillRecord();

        Http::fake([$skill->webhook_url => Http::response('Internal Server Error', 500)]);

        $result = (new WebhookSkill($skill))->execute([]);

        $this->assertSame('failed', $result->status);
        $this->assertStringNotContainsString('500', $result->output['error']);
    }

    public function test_connection_exception_maps_to_a_failed_result_not_an_uncaught_throw(): void
    {
        $skill = $this->skillRecord();

        Http::fake([$skill->webhook_url => fn () => throw new ConnectionException('timed out')]);

        $result = (new WebhookSkill($skill))->execute([]);

        $this->assertSame('failed', $result->status);
    }

    public function test_request_body_includes_skill_key_input_and_safe_context_only(): void
    {
        $skill = $this->skillRecord();
        $deployment = AgentDeployment::factory()->create();
        $task = AgentTask::factory()->create(['agent_deployment_id' => $deployment->id]);

        Http::fake([$skill->webhook_url => Http::response(['status' => 'completed', 'output' => []], 200)]);

        (new WebhookSkill($skill))->execute(
            ['query' => 'hi'],
            ['deployment' => $deployment, 'task' => $task, 'phase' => 'pre_task']
        );

        Http::assertSent(function ($request) use ($skill, $deployment, $task) {
            return $request->url() === $skill->webhook_url
                && $request['skill_key'] === $skill->key
                && $request['input'] === ['query' => 'hi']
                && $request['context']['deployment_id'] === $deployment->id
                && $request['context']['task_id'] === $task->id
                && $request['context']['phase'] === 'pre_task';
        });
    }

    public function test_key_and_layer_come_from_the_underlying_skill_record(): void
    {
        $skill = $this->skillRecord(['key' => 'my-custom-skill', 'layer' => 'workforce']);

        $webhookSkill = new WebhookSkill($skill);

        $this->assertSame('my-custom-skill', $webhookSkill->key());
        $this->assertSame('workforce', $webhookSkill->layer());
    }

    /** @return array<string, array{0: string}> */
    public static function privateTargets(): array
    {
        return [
            'loopback' => ['http://127.0.0.1:6379/'],
            'link-local metadata' => ['http://169.254.169.254/latest/meta-data/'],
            'private range' => ['https://10.1.2.3/hook'],
            'ipv6 loopback' => ['http://[::1]/hook'],
            'name that resolves private' => ['https://rebinding.example/hook'],
        ];
    }

    #[DataProvider('privateTargets')]
    public function test_a_private_target_is_refused_at_call_time_without_sending_anything(string $url): void
    {
        $skill = $this->skillRecord(['webhook_url' => $url]);
        Http::fake();

        $result = (new WebhookSkill($skill))->execute([]);

        $this->assertSame('failed', $result->status);
        Http::assertNothingSent();
    }

    public function test_a_redirect_is_never_followed_so_it_cannot_reach_a_private_address(): void
    {
        $skill = $this->skillRecord();
        Http::fake([
            $skill->webhook_url => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data/']),
            '169.254.169.254/*' => Http::response(['status' => 'completed', 'output' => ['secret' => 'leaked']]),
        ]);

        $result = (new WebhookSkill($skill))->execute([]);

        $this->assertSame('failed', $result->status);
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '169.254.169.254'));
    }

    public function test_a_failure_does_not_reveal_the_remote_status_or_error(): void
    {
        $skill = $this->skillRecord();
        Http::fake([$skill->webhook_url => fn () => throw new ConnectionException('cURL error 7: Failed to connect to 10.0.0.9 port 22')]);

        $result = (new WebhookSkill($skill))->execute([]);

        $this->assertStringNotContainsString('port 22', $result->output['error']);
    }
}
