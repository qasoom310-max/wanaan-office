<?php

namespace App\Models;

use App\Office\Spending;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One piece of work by an agent, step by step. The desks, the "Right now" strip and
 * the typing bubble show exactly these steps, so the motion on screen is real work.
 *
 * @property Carbon|null $claimed_at
 * @property Carbon|null $heartbeat_at
 * @property Carbon|null $finished_at
 */
#[Fillable(['agent', 'channel', 'owner_id', 'message_id', 'status', 'step', 'step_number', 'step_total', 'error', 'claimed_at', 'heartbeat_at', 'finished_at', 'input_tokens', 'output_tokens', 'cache_write_tokens', 'cache_read_tokens', 'web_searches', 'meeting', 'model'])]
class AgentRun extends Model
{
    /** In a team meeting, queued behind the agents before it. */
    public const WAITING = 'waiting';

    public const WORKING = 'working';

    public const DONE = 'done';

    public const FAILED = 'failed';

    /**
     * Each run prices itself with the model it used, whenever its tokens change, so the
     * month's spending stays right when agents use different models.
     */
    protected static function booted(): void
    {
        static::saving(function (AgentRun $run): void {
            if ($run->isDirty(['input_tokens', 'output_tokens', 'cache_write_tokens', 'cache_read_tokens', 'web_searches', 'model'])) {
                $run->cost_usd = app(Spending::class)->costOf((int) $run->input_tokens, (int) $run->output_tokens, (int) $run->cache_write_tokens, (int) $run->cache_read_tokens, (int) $run->web_searches, $run->model);
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['meeting' => 'boolean', 'claimed_at' => 'datetime', 'heartbeat_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    public function moveTo(string $step, int $number, int $total): void
    {
        $this->update(['step' => $step, 'step_number' => $number, 'step_total' => $total, 'heartbeat_at' => now()]);
    }

    public function isStuck(): bool
    {
        return $this->status === self::WORKING
            && ($this->heartbeat_at ?? $this->created_at)->lt(now()->subSeconds(config('office.stuck_after_seconds')));
    }
}
