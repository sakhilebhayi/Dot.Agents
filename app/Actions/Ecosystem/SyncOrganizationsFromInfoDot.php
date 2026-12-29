<?php

namespace App\Actions\Ecosystem;

use App\Models\Organization;
use App\Models\User;
use App\Support\TakeTurns;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Gives every InfoDot company one organization here and keeps the person's
 * role in it in step with InfoDot, on every sign-in.
 *
 * Every data policy in this app checks organization membership, while
 * SyncTeamsFromInfoDot only handles Jetstream teams, so without this a company
 * would have no data of its own and its viewers would be read-only nowhere that
 * matters. It is called by SyncTeamsFromInfoDot with the same set of companies.
 *
 * - Only organizations that carry an infodot_team_uuid are ever created, changed
 *   or left. A personal organization, or one someone was added to by hand, is
 *   never touched.
 * - As with teams, only people InfoDot lists as owner or admin create the company
 *   organization; an ordinary member is attached once it exists.
 * - Role follows InfoDot and is rewritten at every sign-in (owner -> owner,
 *   admin -> admin, editor -> member, viewer and anything unrecognised -> the
 *   read-only viewer role, so an unknown role never gains write access).
 * - A company InfoDot no longer lists for the person is detached from them.
 * - When the sign-in's current company has an organization the person belongs
 *   to, it becomes the session's current organization (a viewer lands read-only).
 */
class SyncOrganizationsFromInfoDot
{
    /**
     * @param  Collection<int|string, mixed>  $listed  non-personal companies that hold this platform, keyed by uuid
     * @param  list<string>|null  $named  every company InfoDot listed, entitled or not (R-50); a listed company that
     *                                    does not hold this platform is never revoked or changed here. Null: $listed.
     * @param  bool  $followActive  what belongs to a sign-in: the company InfoDot says is active becomes the open
     *                              business (R-81: false when the same rules are applied during a session, where the
     *                              person stays in the business they have open unless they lose it)
     */
    public function __invoke(User $user, Collection $listed, ?string $currentUuid, ?array $named = null, bool $followActive = true): void
    {
        $named ??= $listed->keys()->map(fn ($k) => (string) $k)->all();

        TakeTurns::on($user, function () use ($user, $listed, $currentUuid, $named, $followActive) {
            foreach ($listed as $uuid => $info) {
                if (is_array($info)) {
                    $this->apply($user, (string) $uuid, $info);
                }
            }

            $this->revoke($user, $named);

            if ($followActive) {
                $this->selectCurrent($user, $currentUuid, $listed, collect($named));
            }
        }, $user);
    }

    /**
     * @param  array<string, mixed>  $info
     */
    private function apply(User $user, string $uuid, array $info): void
    {
        $role = (string) ($info['role'] ?? '');
        $organization = Organization::where('infodot_team_uuid', $uuid)->first();

        if (! $organization) {
            if (! in_array($role, ['owner', 'admin'], true)) {
                return;
            }

            try {
                $organization = DB::transaction(fn () => $this->create($user, $uuid, (string) ($info['name'] ?? 'Company')));
            } catch (UniqueConstraintViolationException) {
                // A colleague signed in at the same moment and made it: this person joins it. Or another company took the short name just now.
                $organization = Organization::where('infodot_team_uuid', $uuid)->first() ?? $this->create($user, $uuid, (string) ($info['name'] ?? 'Company'));
            }
        } elseif (filled($info['name'] ?? null) && $organization->name !== $info['name']) {
            $organization->forceFill(['name' => Str::limit((string) $info['name'], 255, '')])->save();
        }

        $localRole = $this->localRole($role);

        if ($organization->users()->where('users.id', $user->id)->exists()) {
            $organization->users()->updateExistingPivot($user->id, ['role' => $localRole]);
        } else {
            $organization->users()->attach($user->id, ['role' => $localRole, 'is_primary' => false, 'joined_at' => now()]);
        }
    }

    private function create(User $creator, string $uuid, string $name): Organization
    {
        $name = Str::limit(trim($name) !== '' ? trim($name) : 'Company', 255, '');
        $base = Str::slug($name) ?: 'company';
        $slug = $base;

        while (Organization::withTrashed()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.Str::lower(Str::random(6));
        }

        // Like CreateOrganizationAction, but without OrganizationCreated: that event
        // sends a welcome email to the creator, and a company is not their sign-up.
        return Organization::forceCreate([
            'name' => $name,
            'slug' => $slug,
            'owner_id' => $creator->id,
            'plan' => 'starter',
            'status' => 'active',
            'timezone' => 'UTC',
            'currency' => 'USD',
            'trial_ends_at' => now()->addDays(14),
            'infodot_team_uuid' => $uuid,
        ]);
    }

    /**
     * @param  list<string>  $keep
     */
    private function revoke(User $user, array $keep): void
    {
        $stale = $user->organizations()
            ->whereNotNull('organizations.infodot_team_uuid')
            ->whereNotIn('organizations.infodot_team_uuid', $keep)
            ->get();

        foreach ($stale as $organization) {
            if ($organization->owner_id === $user->id) {
                // Access follows membership, not the owner_id column, so they lose it all the same.
                Log::notice('InfoDot no longer lists a company whose organization this person created here.', ['organization_id' => $organization->id, 'user_id' => $user->id]);
            }

            $organization->users()->detach($user->id);
            $user->tokens()->where('organization_id', $organization->id)->delete();

            if ((int) session('current_organization_id') === $organization->id) {
                session()->forget('current_organization_id');
            }
        }
    }

    private function selectCurrent(User $user, ?string $currentUuid, Collection $listed, Collection $named): void
    {
        $organization = filled($currentUuid) && $listed->has($currentUuid)
            ? $user->organizations()->where('organizations.infodot_team_uuid', $currentUuid)->first()
            : null;

        if ($organization) {
            session(['current_organization_id' => $organization->id]);

            return;
        }

        // R-50: InfoDot's current company does not hold this platform. Do not let it become the open business by
        // default: open an entitled company the person belongs to, else leave it unset.
        if (filled($currentUuid) && ! $listed->has($currentUuid) && $named->contains($currentUuid)) {
            $other = $user->organizations()->whereIn('organizations.infodot_team_uuid', $listed->keys()->map(fn ($k) => (string) $k)->all())->first();

            if ($other) {
                session(['current_organization_id' => $other->id]);
            }
        }
    }

    /** Least privilege: only owner, admin and editor are recognised; everything else is read-only. */
    public function localRole(string $infodotRole): string
    {
        return match ($infodotRole) {
            'owner' => 'owner',
            'admin' => 'admin',
            'editor' => 'operator',
            default => 'viewer',
        };
    }
}
