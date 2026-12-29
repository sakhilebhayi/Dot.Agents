<?php

namespace App\Actions\Ecosystem;

use App\Models\Team;
use App\Models\User;
use App\Support\TakeTurns;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Applies the companies InfoDot says a person belongs to, on every sign-in.
 *
 * A company here is a team linked to an InfoDot team by uuid. Rules:
 * - Only people InfoDot lists as owner or admin of a company create its team here;
 *   an ordinary member is attached once it exists, so a member can never become
 *   the local owner of someone else's company.
 * - Membership and role follow InfoDot (owner and admin become admin, editor stays
 *   editor, viewer and anything this app does not recognise become the read-only
 *   viewer role, so an unknown role never gains write access). The role is rewritten
 *   on every sign-in, so a person changed or demoted in InfoDot is corrected here.
 * - Companies InfoDot no longer lists for the person are detached, so removing
 *   someone in InfoDot removes their access here at their next sign-in.
 * - The company InfoDot says is active becomes the person's current team.
 * - Personal teams are never linked or removed.
 * - R-50: a company InfoDot marks `entitled: false` for this platform is left exactly as it is here: not created,
 *   not renamed, no membership or role change, and it is not selected as the current company. A company without
 *   the key (an InfoDot from before R-50) is treated as it always was.
 * - Each company also gets an organization here, with the person's role in it,
 *   because the data policies check organizations (see SyncOrganizationsFromInfoDot).
 */
class SyncTeamsFromInfoDot
{
    /**
     * @param  array<string, mixed>  $identity  the redeem response
     * @param  bool  $followActive  what belongs to a sign-in: the company InfoDot says is active becomes the current
     *                              team and the open business (R-81: false when the same rules are applied during a
     *                              session, where the person stays where they are working)
     */
    public function __invoke(User $user, array $identity, bool $followActive = true): void
    {
        $named = collect($identity['teams'] ?? [])
            ->filter(fn ($t) => is_array($t) && filled($t['uuid'] ?? null) && ! ($t['personal'] ?? false))
            ->keyBy('uuid');

        // Present and anything but exactly true is a refusal; absent is not.
        $refused = $named->filter(fn ($t) => array_key_exists('entitled', $t) && $t['entitled'] !== true);
        $listed = $named->diffKeys($refused);

        TakeTurns::on($user, function () use ($user, $named, $listed, $identity, $followActive) {
            foreach ($listed as $uuid => $info) {
                $this->apply($user, (string) $uuid, $info);
                $this->forgetCachedTeams($user);
            }

            // Revocation is about companies InfoDot no longer lists at all; a listed company that does not hold
            // this platform keeps whatever membership it has here.
            $this->revoke($user, $named->keys()->map(fn ($uuid) => (string) $uuid)->all());
            $this->forgetCachedTeams($user);

            $active = $identity['current_team_uuid'] ?? null;
            $team = $active && $listed->has($active) ? Team::where('infodot_team_uuid', $active)->first() : null;

            if ($followActive && $team && $user->belongsToTeam($team)) {
                $user->switchTeam($team);
            }

            app(SyncOrganizationsFromInfoDot::class)($user, $listed, is_string($active) ? $active : null, $named->keys()->map(fn ($uuid) => (string) $uuid)->all(), $followActive);
        }, $user);
    }

    /** Membership checks read relations cached on the model; reload after changing them. */
    private function forgetCachedTeams(User $user): void
    {
        $user->unsetRelation('teams')->unsetRelation('ownedTeams')->unsetRelation('currentTeam');
    }

    /**
     * @param  array<string, mixed>  $info
     */
    private function apply(User $user, string $uuid, array $info): void
    {
        $role = (string) ($info['role'] ?? '');
        $team = Team::where('infodot_team_uuid', $uuid)->first();

        if (! $team) {
            if (! in_array($role, ['owner', 'admin'], true)) {
                return;
            }

            try {
                $team = DB::transaction(fn () => Team::forceCreate([
                    'user_id' => $user->id,
                    'name' => (string) ($info['name'] ?? 'Company'),
                    'personal_team' => false,
                    'infodot_team_uuid' => $uuid,
                ]));
            } catch (UniqueConstraintViolationException) {
                // A colleague signed in at the same moment and made it: this person joins it.
                $team = Team::where('infodot_team_uuid', $uuid)->firstOrFail();
            }
        } elseif (filled($info['name'] ?? null) && $team->name !== $info['name']) {
            $team->forceFill(['name' => $info['name']])->save();
        }

        if ($team->user_id === $user->id) {
            return; // the local owner needs no membership row
        }

        $localRole = $this->localRole($role);

        if ($user->belongsToTeam($team)) {
            $team->users()->updateExistingPivot($user->id, ['role' => $localRole]);
        } else {
            $team->users()->attach($user->id, ['role' => $localRole]);
        }
    }

    /**
     * @param  list<string>  $keep
     */
    private function revoke(User $user, array $keep): void
    {
        $stale = $user->allTeams()->filter(fn ($team) => filled($team->infodot_team_uuid) && ! in_array($team->infodot_team_uuid, $keep, true));

        foreach ($stale as $team) {
            if ($team->user_id === $user->id) {
                // Cannot detach a team's owner; surface it instead of leaving it silent.
                Log::warning('InfoDot no longer lists a company this person owns locally.', ['team_id' => $team->id, 'user_id' => $user->id]);

                continue;
            }

            $team->users()->detach($user->id);

            if ($user->current_team_id === $team->id) {
                $user->forceFill(['current_team_id' => null])->save();
            }
        }
    }

    /** Least privilege: only owner/admin and editor are recognised; everything else is read-only. */
    public function localRole(string $infodotRole): string
    {
        return match ($infodotRole) {
            'owner', 'admin' => 'admin',
            'editor' => 'editor',
            default => 'viewer',
        };
    }
}
