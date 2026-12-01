<?php

namespace App\Models;

use App\Support\CentralSignIn;
use App\Support\OrgRoles;
use App\Support\TenantContext;
// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Jetstream\HasProfilePhoto;
use Laravel\Jetstream\HasTeams;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\PasskeyAuthenticatable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable implements PasskeyUser
{
    use HasApiTokens;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use HasProfilePhoto;
    use HasRoles;
    use HasTeams {
        HasTeams::teams insteadof HasRoles;
        HasRoles::teams as spatieTeamsScope;
    }
    use Notifiable;
    use PasskeyAuthenticatable;
    use TwoFactorAuthenticatable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'consent_records',
        'erased_at',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'remember_token',
        'profile_photo_path',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_recovery_codes',
        'two_factor_secret',
    ];

    protected $casts = [
        'consent_records' => 'array',
        'erased_at' => 'datetime',
    ];

    /**
     * Whether this person's identity belongs to InfoDot: linked to an InfoDot account, or on a host where InfoDot is the
     * only way in (ECOSYSTEM_SSO_ONLY or the central sign-in), which is every person in production. Their email,
     * password and second factor are InfoDot's to manage, so this app neither offers nor accepts changes to them: a local
     * email change would also stop the sign-in package matching them to InfoDot by email.
     */
    public function signsInThroughInfoDot(): bool
    {
        return filled($this->infodot_user_uuid) || (bool) config('ecosystem.sso_only') || CentralSignIn::active();
    }

    /** @return BelongsToMany<AgentDeployment, $this> */
    public function favouriteAgents(): BelongsToMany
    {
        return $this->belongsToMany(AgentDeployment::class, 'agent_favourites')->withTimestamps();
    }

    /** @return BelongsToMany<Organization, $this> */
    public function organizations(): BelongsToMany
    {
        return $this->belongsToMany(Organization::class)
            ->withPivot(['role', 'department', 'job_title', 'is_primary', 'joined_at'])
            ->withTimestamps();
    }

    public function currentOrganization(): ?Organization
    {
        return $this->organizations()->wherePivot('is_primary', true)->first()
            ?? $this->organizations()->first();
    }

    /** The role held in a business, in the seven-role vocabulary. Null when the person is not a member. */
    public function roleInOrganization(?int $organizationId = null): ?string
    {
        $organizationId ??= TenantContext::id() ?? $this->currentOrganization()?->id;

        return OrgRoles::normalise($this->organizations()->where('organizations.id', $organizationId)->first()?->pivot->role);
    }

    public function canInOrganization(string $capability, ?int $organizationId = null): bool
    {
        return OrgRoles::allows($this->roleInOrganization($organizationId), $capability);
    }

    /** @return HasMany<PlatformNotification, $this> */
    public function platformNotifications(): HasMany
    {
        return $this->hasMany(PlatformNotification::class);
    }

    /** @return HasMany<AuditLog, $this> */
    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }

    /** Unread bell items for the business this person has open, the same set the bell counts. */
    public function unreadNotificationsCount(?int $organizationId = null): int
    {
        $organizationId ??= TenantContext::id() ?? $this->currentOrganization()?->id;

        return $this->platformNotifications()->withoutGlobalScope('organization')
            ->where('platform_notifications.organization_id', $organizationId)->whereNull('read_at')->count();
    }

    public function pendingApprovals()
    {
        return AgentApproval::where('requested_from', $this->id)
            ->where('status', 'pending')
            ->get();
    }

    /**
     * The accessors to append to the model's array form.
     *
     * @var list<string>
     */
    protected $appends = [
        'profile_photo_url',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }
}
