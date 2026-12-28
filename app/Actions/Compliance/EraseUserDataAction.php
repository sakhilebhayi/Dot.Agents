<?php

namespace App\Actions\Compliance;

use App\Events\UserDataErased;
use App\Models\AgentMemory;
use App\Models\User;
use App\Services\Governance\AuditService;
use App\Services\Privacy\RunContentEraser;
use App\Support\TakeTurns;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

class EraseUserDataAction
{
    public function __construct(
        private readonly AuditService $auditService,
        private readonly RunContentEraser $eraser,
    ) {}

    /**
     * Erase personal data for a user (POPIA s24, GDPR Article 17).
     *
     * The user record is pseudonymised rather than deleted, so the hash-chained audit trail, foreign keys and the cost
     * ledger stay whole. What the person wrote, and what their own chats and runs produced, is erased first, in short
     * chunks (RunContentEraser), so SQLite's writer is never held for long; a failure part-way leaves the account in
     * place and the request can simply be made again.
     *
     * @param  User  $requester  Actor requesting the erasure (must be the subject or an admin).
     * @param  User  $subject  The user whose personal data will be erased.
     *
     * @throws AuthorizationException When requester is not authorized.
     */
    public function execute(User $requester, User $subject): void
    {
        Gate::authorize('erase-own-data', [$requester, $subject]);

        $erased = $this->eraser->forUser($subject);

        TakeTurns::on($subject, function () use ($subject) {
            // .invalid is reserved (RFC 2606): mail to it can never be delivered to anyone.
            $anonymisedEmail = 'erased-'.$subject->id.'@erased.invalid';
            $anonymisedName = 'Erased User #'.$subject->id;

            // Pseudonymise the user record
            // Unlinked from InfoDot too: signing in there again starts a new account here, never this erased one.
            $subject->forceFill([
                'name' => $anonymisedName,
                'email' => $anonymisedEmail,
                'password' => bcrypt(str()->random(64)), // invalidates password
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'remember_token' => null,
                'profile_photo_path' => null,
                'infodot_user_uuid' => null,
                'erased_at' => now(),
            ])->save();

            // Delete active sessions
            DB::table('sessions')->where('user_id', $subject->id)->delete();

            // Revoke all API tokens
            $subject->tokens()->delete();

            // Anonymise notifications (may contain PII in data payload)
            $subject->notifications()->delete();

            // What agents kept about this person goes with them.
            AgentMemory::withoutGlobalScopes()->where('user_id', $subject->id)->forceDelete();
            $subject->favouriteAgents()->detach();
        }, $subject);

        $this->auditService->logUserAction(
            event: 'compliance.data_erased',
            description: "Erased the personal data of user {$subject->id}: {$erased['runs']} run(s), {$erased['messages']} message(s), {$erased['notes']} note(s), {$erased['workflows']} workflow run(s)",
            subject: $subject,
        );

        event(new UserDataErased($subject, $requester->id));

        Log::info('EraseUserDataAction: user erased', [
            'subject_id' => $subject->id,
            'requested_by' => $requester->id,
        ]);
    }
}
