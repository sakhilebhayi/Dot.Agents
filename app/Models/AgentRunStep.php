<?php

namespace App\Models;

use App\Models\Concerns\HasOrganizationScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/**
 * One line of a run's journal. Written once.
 *
 * The one later change allowed is the step's cost, which ModelTurn fills in from the usage ledger right after the
 * model turn is written. Nothing else may change, and no line may be deleted through the model (erasure and retention
 * never touch the journal; a run's lines go with it through the database's own cascade).
 *
 * @property array<string, mixed>|null $payload
 */
class AgentRunStep extends Model
{
    use HasOrganizationScope;

    public const MODEL = 'model';

    public const TOOL = 'tool';

    public const APPROVAL = 'approval';

    public const SYSTEM = 'system';

    protected $guarded = ['id'];

    private const MUTABLE = ['cost', 'updated_at'];

    protected static function booted(): void
    {
        static::updating(function (self $step) {
            if (array_diff(array_keys($step->getDirty()), self::MUTABLE) !== []) {
                throw new RuntimeException('A run journal line is immutable: only its cost may be filled in.');
            }
        });
        static::deleting(fn () => throw new RuntimeException('A run journal line is immutable and cannot be deleted.'));
    }

    protected function casts(): array
    {
        return ['payload' => 'encrypted:array', 'cost' => 'decimal:6'];
    }

    /** @return BelongsTo<AgentRun, $this> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(AgentRun::class, 'agent_run_id');
    }
}
