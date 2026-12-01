<?php

namespace App\Services\Notifications;

use App\Models\Organization;
use App\Models\User;
use App\Notifications\PlatformMessage;
use App\Support\OrgRoles;
use App\Support\TenantContext;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * When a queued email or notification finally fails, the business's owners and administrators see it in the bell, at
 * most once an hour per business. Never by email: email is what failed. The log line names the job class only, never
 * the payload, which can hold addresses and message text.
 */
class DeliveryFailureWatch
{
    public const DELIVERY_JOBS = [SendQueuedMailable::class, SendQueuedNotifications::class];

    public function __construct(private readonly PlatformInbox $inbox) {}

    public function failed(JobFailed $event): void
    {
        $job = $event->job->resolveName();

        if (! in_array($job, self::DELIVERY_JOBS, true)) {
            return;
        }

        $organizationId = TenantContext::id();
        Log::error('A queued email or notification failed for good.', ['job' => $job, 'organization_id' => $organizationId]);

        if ($organizationId === null || ! Cache::add($key = "alerts:delivery-failed:{$organizationId}", true, 3600)) {
            return;
        }

        $people = $this->ownersAndAdmins($organizationId);
        if ($people === []) {
            Cache::forget($key);

            return;
        }

        $message = new PlatformMessage($organizationId, 'delivery_failed', 'An email or notification could not be sent', 'The platform tried and could not deliver an email or notification for this business. Someone may not have heard about an approval, an alert or an invitation. Check the people involved know, and tell the platform team if it keeps happening.', 'high');

        foreach ($people as $userId) {
            $this->inbox->deliver($userId, $message);
        }
    }

    /** @return list<int> */
    private function ownersAndAdmins(int $organizationId): array
    {
        $members = DB::table('organization_user')->where('organization_id', $organizationId)
            ->whereIn('role', [OrgRoles::OWNER, OrgRoles::ADMIN])->pluck('user_id');
        $owner = Organization::whereKey($organizationId)->value('owner_id');

        return User::whereKey($members->push($owner)->filter()->unique()->all())->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }
}
