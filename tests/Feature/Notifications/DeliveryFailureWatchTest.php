<?php

namespace Tests\Feature\Notifications;

use App\Jobs\RunAgentStep;
use App\Models\Organization;
use App\Models\PlatformNotification;
use App\Models\User;
use App\Support\TenantContext;
use Exception;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Tests\TestCase;

/** E-R1: a queued email or notification that fails for good is seen in the bell by the business's owners and admins. */
class DeliveryFailureWatchTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $owner;

    private User $admin;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->admin = User::factory()->create();
        $this->operator = User::factory()->create();
        $this->organization = Organization::factory()->create(['owner_id' => $this->owner->id]);
        $this->organization->users()->attach($this->owner, ['role' => 'owner']);
        $this->organization->users()->attach($this->admin, ['role' => 'admin']);
        $this->organization->users()->attach($this->operator, ['role' => 'operator']);
    }

    private function jobFailed(string $class): void
    {
        $job = Mockery::mock(Job::class);
        $job->shouldReceive('resolveName')->andReturn($class);
        $job->shouldNotReceive('payload');

        TenantContext::forOrganization($this->organization->id, fn () => event(new JobFailed('database', $job, new Exception('SMTP refused'))));
    }

    private function bell(?User $user = null): int
    {
        return PlatformNotification::withoutGlobalScope('organization')->where('type', 'delivery_failed')->when($user, fn ($q) => $q->where('user_id', $user->id))->count();
    }

    public function test_a_failed_mail_job_reaches_owners_and_admins_once_an_hour_without_mail(): void
    {
        Mail::fake();
        Log::spy();

        $this->jobFailed(SendQueuedMailable::class);
        $this->jobFailed(SendQueuedNotifications::class);

        $this->assertSame(1, $this->bell($this->owner));
        $this->assertSame(1, $this->bell($this->admin));
        $this->assertSame(0, $this->bell($this->operator));
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Log::shouldHaveReceived('error')->withArgs(fn ($message, $context) => $context['job'] === SendQueuedMailable::class && ! array_key_exists('payload', $context));

        $this->travel(61)->minutes();
        $this->jobFailed(SendQueuedNotifications::class);
        $this->assertSame(2, $this->bell($this->owner));
    }

    public function test_other_failed_jobs_are_left_alone(): void
    {
        $this->jobFailed(RunAgentStep::class);

        $this->assertSame(0, $this->bell());
    }
}
