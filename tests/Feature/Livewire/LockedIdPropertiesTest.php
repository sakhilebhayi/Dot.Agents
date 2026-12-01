<?php

namespace Tests\Feature\Livewire;

use App\Livewire\Agents\AgentChat;
use App\Livewire\Agents\AgentTestBench;
use App\Livewire\Agents\DeploymentOverview;
use App\Livewire\Governance\DecisionLogViewer;
use App\Livewire\Organizations\DepartmentManager;
use App\Livewire\Organizations\KnowledgeManager;
use App\Livewire\Organizations\OrgMemberManager;
use App\Livewire\Social\SocialInbox;
use App\Livewire\Workflows\WorkflowExecutions;
use Livewire\Attributes\Locked;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Tests\TestCase;

/**
 * Ids the server sets in mount() or an action are locked, so the browser cannot point a component at another record.
 * Ids a person picks with wire:model (the test bench versions, the team supervisor, the agent owner) stay open and are
 * checked where they are used.
 */
class LockedIdPropertiesTest extends TestCase
{
    public static function serverSetIds(): array
    {
        return [
            [OrgMemberManager::class, 'removingUserId'],
            [DepartmentManager::class, 'editingId'],
            [DepartmentManager::class, 'deletingId'],
            [WorkflowExecutions::class, 'openId'],
            [WorkflowExecutions::class, 'openStepId'],
            [KnowledgeManager::class, 'activeBaseId'],
            [KnowledgeManager::class, 'editingArticleId'],
            [AgentTestBench::class, 'runIds'],
            [SocialInbox::class, 'activeConversationId'],
            [DecisionLogViewer::class, 'viewingId'],
            [AgentChat::class, 'pendingMessageId'],
            [DeploymentOverview::class, 'deploymentId'],
        ];
    }

    #[DataProvider('serverSetIds')]
    public function test_server_set_ids_are_locked(string $component, string $property): void
    {
        $this->assertNotEmpty((new ReflectionProperty($component, $property))->getAttributes(Locked::class), "{$component}::\${$property} must be #[Locked]");
    }
}
