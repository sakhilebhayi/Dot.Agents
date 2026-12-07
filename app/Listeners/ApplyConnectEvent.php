<?php

namespace App\Listeners;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Models\Organization;
use App\Models\Team;
use App\Models\User;
use Dot\Connect\Events\ConnectEventReceived;
use Illuminate\Support\Str;

/**
 * A change InfoDot has just told Dot.Agents about (R-81).
 *
 * Anything about a person known here (added, removed, another role): the package has already dropped what it held for
 * them, so InfoDot is asked now and the answer is applied as it is during a session (FollowInfoDotContext, and through
 * it the sign-in sync). The event is the prompt, never the authority: nobody gains or loses a company on an event
 * alone. If InfoDot cannot be asked this fails, and InfoDot sends the event again later. A person InfoDot has
 * suspended is not touched here: their next request signs them out. A company's new name is taken as it is, for its
 * team and its organization, as the sync writes it.
 *
 * A closed company changes nothing here by itself: its agents, schedules, runs, budgets and credentials stay exactly
 * as they are, and each person leaves as InfoDot stops listing them. No event writes anything about an agent, a
 * schedule, a run, a budget or a credential.
 *
 * Registered once, by hand, in EventServiceProvider: this app does not discover listeners (bootstrap/app.php).
 */
class ApplyConnectEvent
{
    public function __construct(private readonly FollowInfoDotContext $follow) {}

    public function handle(ConnectEventReceived $event): void
    {
        if (str_starts_with($event->type, 'member.') && filled($event->personUuid)) {
            $user = User::query()->where('infodot_user_uuid', $event->personUuid)->first();

            if ($user) {
                ($this->follow)($user);
            }

            return;
        }

        $name = $event->data['name'] ?? null;

        if ($event->type !== ConnectEventReceived::COMPANY_UPDATED || blank($event->companyUuid) || ! is_string($name) || trim($name) === '') {
            return;
        }

        $team = Team::query()->where('infodot_team_uuid', $event->companyUuid)->first();

        if ($team && $team->name !== $name) {
            $team->forceFill(['name' => $name])->save();
        }

        $organization = Organization::query()->where('infodot_team_uuid', $event->companyUuid)->first();

        if ($organization && $organization->name !== $name) {
            $organization->forceFill(['name' => Str::limit($name, 255, '')])->save();
        }
    }
}
