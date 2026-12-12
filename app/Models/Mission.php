<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A manager's own piece of work towards a goal, carried over days: what they plan, the
 * next step and when they wake up for it. Its talk is in the room "mission:<id>".
 *
 * @property int $id
 * @property int|null $goal_id
 * @property string $agent
 * @property string $title
 * @property string $plan
 * @property string $status
 * @property string|null $next_step
 * @property Carbon|null $wake_at
 * @property string|null $blocked_on
 * @property string|null $result
 * @property int $turns
 * @property-read Goal|null $goal
 */
#[Fillable(['goal_id', 'agent', 'title', 'plan', 'status', 'next_step', 'wake_at', 'blocked_on', 'result', 'turns'])]
class Mission extends Model
{
    public const OPEN = 'open';

    public const BLOCKED = 'blocked';

    public const DONE = 'done';

    public const DROPPED = 'dropped';

    public const STATUSES = [self::OPEN => 'Working', self::BLOCKED => 'Waiting', self::DONE => 'Done', self::DROPPED => 'Dropped'];

    /** Open missions one agent may carry at once, so it finishes before it starts more. */
    public const OPEN_PER_AGENT = 3;

    /** When a turn ends without a next step, the mission wakes again after this many hours. */
    public const DEFAULT_WAKE_HOURS = 48;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['wake_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<Goal, $this>
     */
    public function goal(): BelongsTo
    {
        return $this->belongsTo(Goal::class);
    }

    public function channel(): string
    {
        return 'mission:'.$this->id;
    }

    public function isLive(): bool
    {
        return in_array($this->status, [self::OPEN, self::BLOCKED], true);
    }
}
