<?php

namespace App\Models;

use App\Models\Concerns\HasOrganizationScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/**
 * One thing that happened to an approval. Together they are its history, so a line is written once and never changed.
 * The one exception is erasure of a person's data: eraseNotesBy() blanks the notes they wrote, through the query builder,
 * and leaves who did what and when.
 */
class AgentApprovalEvent extends Model
{
    use HasOrganizationScope;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new RuntimeException('Approval history is immutable and cannot be updated.'));
        static::deleting(fn () => throw new RuntimeException('Approval history is immutable and cannot be deleted.'));
    }

    /** Blank every note the given person wrote. Only RunContentEraser calls this. */
    public static function eraseNotesBy(int $userId): int
    {
        return static::withoutGlobalScopes()->where('user_id', $userId)->whereNotNull('note')->toBase()->update(['note' => null]);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
