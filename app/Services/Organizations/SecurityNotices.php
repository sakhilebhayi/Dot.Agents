<?php

namespace App\Services\Organizations;

use App\Models\Organization;
use App\Models\User;
use App\Notifications\PlatformMessage;
use App\Notifications\SecurityNoticeNotification;
use App\Support\OrgRoles;
use Illuminate\Support\Facades\Notification;

/**
 * The security notices every person gets whatever they have turned off: a key that can act for them was made or
 * revoked, or someone was taken out of a business. Each is said once, by email and in the bell.
 */
class SecurityNotices
{
    /** @param  list<string>  $abilities */
    public function apiKeyCreated(User $person, int $organizationId, string $name, array $abilities): void
    {
        $business = (string) (Organization::whereKey($organizationId)->value('name') ?? 'your business');

        Notification::send($person, new SecurityNoticeNotification(
            new PlatformMessage($organizationId, 'security_api_key_created', 'A new API key was made', "An API key named \"{$name}\" was made on your account for {$business}. Anything holding it can act as you through the API until it expires or is revoked.", 'high', route('org.api-keys', absolute: false), 'Review API keys'),
            "A new Dot.Agents API key was made for {$business}",
            ['Key name' => $name, 'Business' => $business, 'It may' => $abilities === [] ? 'Nothing beyond reading' : implode(', ', $abilities), 'When' => now()->format('j M Y, H:i T')],
        ));
    }

    public function apiKeyRevoked(User $person, int $organizationId, string $name): void
    {
        $business = (string) (Organization::whereKey($organizationId)->value('name') ?? 'your business');

        Notification::send($person, new SecurityNoticeNotification(
            new PlatformMessage($organizationId, 'security_api_key_revoked', 'An API key was revoked', "The API key named \"{$name}\" on your account for {$business} was revoked. Anything still using it is now refused.", 'warning', route('org.api-keys', absolute: false), 'Review API keys'),
            "A Dot.Agents API key was revoked for {$business}",
            ['Key name' => $name, 'Business' => $business, 'When' => now()->format('j M Y, H:i T')],
        ));
    }

    /** Every owner of the business hears it, including the one who did it, so a removal never goes unseen. */
    public function memberRemoved(Organization $organization, User $removed, User $by): void
    {
        $owners = $organization->users()->wherePivot('role', OrgRoles::OWNER)->get()
            ->merge(User::whereKey($organization->owner_id)->get())->unique('id');

        Notification::send($owners, new SecurityNoticeNotification(
            new PlatformMessage($organization->id, 'security_member_removed', "{$removed->name} was removed from {$organization->name}", "{$by->name} removed {$removed->name} ({$removed->email}) from {$organization->name}. They can no longer open this business.", 'high', route('org.members', absolute: false), 'Review members'),
            "{$removed->name} was removed from {$organization->name}",
            ['Removed' => "{$removed->name} ({$removed->email})", 'Removed by' => $by->name, 'Business' => $organization->name, 'When' => now()->format('j M Y, H:i T')],
        ));

        // The person removed hears it too, by email only: they can no longer open this business's bell.
        if ($owners->doesntContain('id', $removed->id)) {
            Notification::send($removed, new SecurityNoticeNotification(
                new PlatformMessage($organization->id, 'security_removed_you', "You were removed from {$organization->name}", "{$by->name} removed you from {$organization->name} on Dot.Agents. You can no longer open its agents, runs or data. If you did not expect this, contact the business's owner.", 'high', route('dashboard', absolute: false), 'Open Dot.Agents'),
                "You were removed from {$organization->name} on Dot.Agents",
                ['Business' => $organization->name, 'Removed by' => $by->name, 'When' => now()->format('j M Y, H:i T')],
                bell: false,
            ));
        }
    }
}
