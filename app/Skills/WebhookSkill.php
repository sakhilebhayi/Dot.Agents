<?php

namespace App\Skills;

use App\Models\AgentSkill;
use App\Services\Http\SafeHttp;
use App\Services\Http\UnsafeUrl;
use App\Skills\DTOs\SkillResult;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * WebhookSkill
 *
 * Executes an organization's own custom skill by calling out to the
 * endpoint they configured on the AgentSkill row (webhook_url), instead of
 * invoking a platform-authored PHP class. This is what lets a tenant wire
 * their own API/Flow/automation into an agent's skill pipeline without
 * shipping code to this platform -- see SkillRegistryService::resolve().
 *
 * The endpoint is expected to respond with:
 *   { "status": "completed"|"failed"|"skipped",
 *     "output": {...}, "confidence": 0-100,
 *     "findings": [...], "recommendations": [...] }
 * A non-2xx response, a timeout, or a malformed body all become a
 * SkillResult::failed() rather than an exception -- the same failure shape
 * SkillExecutionPipeline already expects from a built-in skill.
 *
 * The call goes through SafeHttp: the address is checked by UrlGuard on every
 * call (not only when it was saved), the connection is pinned to the address
 * that passed, and a redirect is never followed. A failure says only that the
 * call failed, never the remote status or error, so the skill cannot be used
 * to map which internal ports answer.
 */
class WebhookSkill extends BaseSkill
{
    public function __construct(private readonly AgentSkill $skillRecord) {}

    public function execute(array $input, array $context = []): SkillResult
    {
        if (! $this->skillRecord->webhook_url) {
            return SkillResult::failed("Skill [{$this->skillRecord->key}] has no webhook_url configured.");
        }

        try {
            $response = app(SafeHttp::class)->send(
                'POST',
                $this->skillRecord->webhook_url,
                (array) ($this->skillRecord->webhook_headers ?? []),
                [
                    'skill_key' => $this->skillRecord->key,
                    'input' => $input,
                    'context' => $this->safeContext($context),
                ],
                (int) ($this->skillRecord->webhook_timeout_seconds ?: 15),
            );

            if (! $response->successful()) {
                return $this->unreachable('http_'.$response->status());
            }

            return $this->parseResponse((array) ($response->json() ?? []));
        } catch (UnsafeUrl $e) {
            return $this->unreachable('unsafe_url: '.$e->getMessage());
        } catch (Throwable $e) {
            return $this->unreachable($e->getMessage());
        }
    }

    /** The reason goes to the log for the people who run the platform; the result says only that the call failed. */
    private function unreachable(string $reason): SkillResult
    {
        Log::warning('[WebhookSkill] Call failed', [
            'skill_key' => $this->skillRecord->key,
            'organization_id' => $this->skillRecord->organization_id,
            'error' => $reason,
        ]);

        return SkillResult::failed("The webhook for skill [{$this->skillRecord->key}] could not be reached or did not answer successfully.");
    }

    public function key(): string
    {
        return $this->skillRecord->key;
    }

    public function layer(): string
    {
        return $this->skillRecord->layer ?: 'workforce';
    }

    /**
     * Only send JSON-safe scalars/arrays from the runtime context -- it may
     * contain Eloquent models (deployment, task) that shouldn't be dumped
     * wholesale to a third-party endpoint.
     */
    private function safeContext(array $context): array
    {
        return [
            'phase' => $context['phase'] ?? null,
            'deployment_id' => $context['deployment']->id ?? null,
            'task_id' => $context['task']->id ?? null,
        ];
    }

    private function parseResponse(array $body): SkillResult
    {
        $status = $body['status'] ?? 'completed';

        return match ($status) {
            'failed' => SkillResult::failed($body['output']['error'] ?? 'Webhook skill reported failure.'),
            'skipped' => SkillResult::skipped($body['output']['reason'] ?? 'Webhook skill skipped.'),
            default => SkillResult::completed(
                output: $body['output'] ?? [],
                confidence: (float) ($body['confidence'] ?? 100.0),
                findings: $body['findings'] ?? [],
                recommendations: $body['recommendations'] ?? [],
            ),
        };
    }
}
