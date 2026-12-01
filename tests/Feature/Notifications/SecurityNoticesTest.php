<?php

namespace Tests\Feature\Notifications;

use App\Livewire\Organizations\ApiKeyManager;
use App\Livewire\Organizations\OrgMemberManager;
use App\Models\Organization;
use App\Models\PlatformNotification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/** E-09: key and membership changes are always told, by email and in the bell. */
class SecurityNoticesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['name' => 'Thandi']);
        $this->organization = Organization::factory()->create(['owner_id' => $this->owner->id, 'name' => 'Acme']);
        $this->organization->users()->attach($this->owner, ['role' => 'owner', 'is_primary' => true]);
        session(['current_organization_id' => $this->organization->id]);
    }

    /** @return list<Email> */
    private function mails(): array
    {
        return app('mailer')->getSymfonyTransport()->messages()->map(fn ($sent) => $sent->getOriginalMessage())->values()->all();
    }

    private function bell(string $type, User $user): ?PlatformNotification
    {
        return PlatformNotification::withoutGlobalScope('organization')->where(['type' => $type, 'user_id' => $user->id, 'organization_id' => $this->organization->id])->first();
    }

    public function test_making_and_revoking_an_api_key_tells_the_person_both_ways(): void
    {
        $component = Livewire::actingAs($this->owner)->test(ApiKeyManager::class)->set('newKeyName', 'Zapier')->call('createToken');

        $created = $this->bell('security_api_key_created', $this->owner);
        $this->assertNotNull($created);
        $this->assertStringContainsString('"Zapier"', $created->body);
        $this->assertSame('/organization/api-keys', $created->action_url);
        $this->assertCount(1, $this->mails());
        $this->assertStringContainsString('API key was made', $this->mails()[0]->getSubject());
        $this->assertStringContainsString('Security notice', $this->mails()[0]->getHtmlBody());
        $this->assertNotEmpty($this->mails()[0]->getTextBody());
        $this->assertStringNotContainsString((string) $component->get('plainTextToken'), $this->mails()[0]->getHtmlBody());

        $component->call('revokeToken', $this->owner->tokens()->first()->id);

        $this->assertNotNull($this->bell('security_api_key_revoked', $this->owner));
        $this->assertCount(2, $this->mails());
    }

    public function test_removing_a_member_tells_every_owner_and_emails_the_person_removed(): void
    {
        $coOwner = User::factory()->create();
        $leaver = User::factory()->create(['name' => 'Sipho']);
        $this->organization->users()->attach($coOwner, ['role' => 'owner']);
        $this->organization->users()->attach($leaver, ['role' => 'member']);

        Livewire::actingAs($this->owner)->test(OrgMemberManager::class)->call('confirmRemove', $leaver->id)->call('removeMember');

        $this->assertFalse($this->organization->users()->whereKey($leaver->id)->exists());
        $this->assertNotNull($this->bell('security_member_removed', $this->owner));
        $this->assertNotNull($this->bell('security_member_removed', $coOwner));
        $this->assertNull(PlatformNotification::withoutGlobalScope('organization')->where('user_id', $leaver->id)->first());
        $to = collect($this->mails())->map(fn ($mail) => $mail->getTo()[0]->getAddress())->sort()->values()->all();
        $this->assertSame(collect([$this->owner->email, $coOwner->email, $leaver->email])->sort()->values()->all(), $to);
        $theirs = collect($this->mails())->first(fn ($mail) => $mail->getTo()[0]->getAddress() === $leaver->email);
        $this->assertStringContainsString('You were removed from', (string) $theirs->getSubject());
    }
}
