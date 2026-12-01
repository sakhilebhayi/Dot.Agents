<?php

namespace Tests\Feature\Notifications;

use App\Jobs\SendPlatformNotification;
use App\Listeners\NotifyOnAgentRunContractBreach;
use App\Listeners\NotifyOnApprovalProcessed;
use App\Listeners\SendApprovalNotification;
use App\Models\Organization;
use App\Models\PlatformNotification;
use App\Models\User;
use App\Notifications\AgentAlertNotification;
use App\Notifications\PlatformMessage;
use App\Notifications\SecurityNoticeNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** E-10: notification work waits for the change that caused it to commit, without touching the queue connections. */
class AfterCommitTest extends TestCase
{
    use RefreshDatabase;

    public function test_queued_notifications_jobs_listeners_and_mailables_wait_for_commit(): void
    {
        $message = new PlatformMessage(1, 't', 'Title', 'Body');

        $this->assertTrue((new SendPlatformNotification(1, 1, 't', 'Title', 'Body'))->afterCommit);
        $this->assertTrue((new AgentAlertNotification($message))->afterCommit);
        $this->assertTrue((new SecurityNoticeNotification($message, 'S', []))->afterCommit);

        foreach ([SendApprovalNotification::class, NotifyOnApprovalProcessed::class, NotifyOnAgentRunContractBreach::class] as $listener) {
            $this->assertTrue((new \ReflectionClass($listener))->getProperty('afterCommit')->getDefaultValue(), $listener);
        }

        foreach (File::files(app_path('Mail')) as $file) {
            $class = 'App\\Mail\\'.$file->getFilenameWithoutExtension();
            if (is_subclass_of($class, ShouldQueue::class)) {
                $this->assertTrue((new \ReflectionClass($class))->newInstanceWithoutConstructor() instanceof Mailable);
                $this->assertStringContainsString('$this->afterCommit()', (string) file_get_contents($file->getRealPath()), $class);
            }
        }

        $this->assertNotTrue(config('queue.connections.database.after_commit'), 'the queue connection itself is left alone');
    }

    public function test_a_change_that_rolls_back_notifies_nobody(): void
    {
        $user = User::factory()->create();
        $organization = Organization::factory()->create(['owner_id' => $user->id]);

        try {
            DB::transaction(function () use ($user, $organization) {
                $user->notify(new SecurityNoticeNotification(new PlatformMessage($organization->id, 'security_x', 'Key made', 'Body'), 'Key made', []));
                throw new \RuntimeException('rolled back');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame(0, PlatformNotification::withoutGlobalScope('organization')->count());
        $this->assertCount(0, app('mailer')->getSymfonyTransport()->messages());
    }
}
