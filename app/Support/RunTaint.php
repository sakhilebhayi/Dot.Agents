<?php

namespace App\Support;

use App\Models\AgentRun;
use Illuminate\Support\Facades\DB;

/** What a run has been exposed to. It only ever grows, and it is stored as bits on the run. */
final class RunTaint
{
    public const UNTRUSTED = 1;

    public const SENSITIVE = 2;

    public static function has(AgentRun $run, int $flag): bool
    {
        return ($run->taint & $flag) === $flag;
    }

    public static function add(AgentRun $run, int $flag): void
    {
        if (! self::has($run, $flag)) {
            // Added in the database, so a mark set by a teammate a moment ago stays.
            AgentRun::whereKey($run->id)->update(['taint' => DB::raw('taint | '.$flag)]);
            $run->forceFill(['taint' => $run->taint | $flag])->syncOriginalAttribute('taint');
        }
    }

    /** Words that arrive through a webhook or a message were written by someone outside the business. */
    public static function forTrigger(string $trigger): int
    {
        return in_array($trigger, ['webhook', 'event', 'email', 'social'], true) ? self::UNTRUSTED : 0;
    }

    /**
     * A workflow started from outside the business's own screens: by a webhook, an event, an email or the API. What it
     * was asked to do came from that caller, so every step of it starts as having seen outside content.
     */
    public static function forWorkflowOrigin(string $origin): int
    {
        return $origin === 'api' ? self::UNTRUSTED : self::forTrigger($origin);
    }
}
