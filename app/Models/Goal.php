<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A monthly target on one scorecard number, owned by one manager.
 *
 * @property int $id
 * @property string $title
 * @property string $metric
 * @property string $target
 * @property string $agent
 * @property string $status
 */
#[Fillable(['title', 'metric', 'target', 'agent', 'status'])]
class Goal extends Model
{
    public const ACTIVE = 'active';

    public const PAUSED = 'paused';

    /** Behind when the number is under this share of where it should be by today. */
    public const BEHIND = 0.9;

    /**
     * @return HasMany<Mission, $this>
     */
    public function missions(): HasMany
    {
        return $this->hasMany(Mission::class);
    }

    /**
     * Where the goal stands on a scorecard: the number, where it should be by that day
     * (the target spread evenly over the month) and whether it is behind.
     *
     * @return array{value: float|null, target: float, expected: float, share: float|null, behind: bool}
     */
    public function progress(?Scorecard $card): array
    {
        $target = (float) $this->target;
        $value = $card?->value($this->metric);
        $day = $card?->day ?? Carbon::now('Asia/Bahrain');
        $expected = round($target * $day->day / $day->daysInMonth, 3);

        return [
            'value' => $value,
            'target' => $target,
            'expected' => $expected,
            'share' => $value === null || $target <= 0 ? null : $value / $target,
            'behind' => $value !== null && $value < $expected * self::BEHIND,
        ];
    }

    /** One line an agent reads: the goal, the number, the pace. */
    public function line(?Scorecard $card): string
    {
        $p = $this->progress($card);
        if ($p['value'] === null) {
            return "Goal #{$this->id} \"{$this->title}\": no number yet (the scorecard has not read it).";
        }

        return sprintf('Goal #%d "%s": %s of %s this month; by today it should be %s, so it is %s.',
            $this->id, $this->title, number_format($p['value'], 0), number_format($p['target'], 0), number_format($p['expected'], 0),
            $p['behind'] ? 'BEHIND' : 'on pace');
    }
}
