<?php

namespace App\Actions\Jetstream;

use App\Models\Team;
use App\Models\User;
use App\Services\Privacy\RunContentEraser;
use App\Support\TakeTurns;
use Laravel\Jetstream\Contracts\DeletesTeams;
use Laravel\Jetstream\Contracts\DeletesUsers;

class DeleteUser implements DeletesUsers
{
    /**
     * Create a new action instance.
     */
    public function __construct(protected DeletesTeams $deletesTeams, protected RunContentEraser $eraser) {}

    /**
     * Delete the given user. Jetstream's own account deletion is switched off here (the profile page erases through
     * EraseUserDataAction instead); if it is ever switched on, what the person wrote goes first, exactly as with
     * erasure, because their chats and runs outlive the user row (its foreign keys only null out).
     */
    public function delete(User $user): void
    {
        $this->eraser->forUser($user);

        TakeTurns::on($user, function () use ($user) {
            $this->deleteTeams($user);
            $user->deleteProfilePhoto();
            $user->tokens->each->delete();
            $user->delete();
        }, $user);
    }

    /**
     * Delete the teams and team associations attached to the user.
     */
    protected function deleteTeams(User $user): void
    {
        $user->teams()->detach();

        $user->ownedTeams->each(function (Team $team) {
            $this->deletesTeams->delete($team);
        });
    }
}
