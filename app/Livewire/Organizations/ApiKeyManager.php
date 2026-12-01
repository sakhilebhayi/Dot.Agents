<?php

namespace App\Livewire\Organizations;

use App\Actions\Organizations\RevokeApiTokenAction;
use App\Models\PersonalAccessToken;
use App\Services\Governance\AuditService;
use App\Services\Organizations\SecurityNotices;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * ApiKeyManager
 *
 * Organization-level API key management.
 * Lists, creates, and revokes Sanctum API tokens scoped to the current org.
 */
class ApiKeyManager extends Component
{
    public const DAYS_VALID = 90;

    /** @var list<string> */
    public array $newKeyAbilities = ['read'];

    public string $newKeyName = '';

    public ?string $plainTextToken = null;

    // ── Computed ─────────────────────────────────────────────────────────────

    #[Computed]
    public function tokens()
    {
        return Auth::user()
            ->tokens()
            ->where('organization_id', session('current_organization_id'))
            ->orderByDesc('created_at')
            ->get()
            ->map(fn ($token) => [
                'id' => $token->id,
                'name' => $token->name,
                'abilities' => $token->abilities,
                'last_used_at' => $token->last_used_at?->diffForHumans(),
                'created_at' => $token->created_at->toDateString(),
            ]);
    }

    // ── Actions ───────────────────────────────────────────────────────────────

    public function createToken(): void
    {
        $this->validate([
            'newKeyName' => ['required', 'string', 'min:3', 'max:60'],
        ]);

        $orgId = session('current_organization_id');
        abort_if(! $orgId, 403, 'No active organization context.');

        abort_unless(Auth::user()->canInOrganization('api.manage', (int) $orgId), 403);

        $tokenName = "org-{$orgId}:{$this->newKeyName}";

        $newToken = Auth::user()->createToken(
            $tokenName,
            array_values(array_intersect($this->newKeyAbilities, array_keys(PersonalAccessToken::ABILITIES))),
            now()->addDays(self::DAYS_VALID),
        );
        $newToken->accessToken->forceFill(['organization_id' => (int) $orgId])->save();

        $this->plainTextToken = $newToken->plainTextToken;
        $this->newKeyName = '';

        app(AuditService::class)->logUserAction(
            event: 'api_key.created',
            description: "API key created: {$tokenName}",
        );

        app(SecurityNotices::class)->apiKeyCreated(Auth::user(), (int) $orgId, $this->displayName($tokenName), $newToken->accessToken->abilities);

        $this->dispatch('token-created');
    }

    public function revokeToken(int $tokenId): void
    {
        $token = Auth::user()->tokens()->where('organization_id', session('current_organization_id'))->find($tokenId);

        if (! $token) {
            return;
        }

        app(RevokeApiTokenAction::class)->execute($token);
        app(SecurityNotices::class)->apiKeyRevoked(Auth::user(), (int) $token->organization_id, $this->displayName($token->name));

        if ($this->plainTextToken !== null) {
            $this->plainTextToken = null;
        }

        unset($this->tokens);
    }

    /** "org-12:Zapier" is stored; people know the key as "Zapier". */
    private function displayName(string $tokenName): string
    {
        return (string) preg_replace('/^org-\d+:/', '', $tokenName);
    }

    public function dismissToken(): void
    {
        $this->plainTextToken = null;
    }

    // ── Render ────────────────────────────────────────────────────────────────

    public function render()
    {
        return view('livewire.organizations.api-key-manager');
    }
}
