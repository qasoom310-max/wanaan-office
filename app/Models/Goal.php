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
     * (the target spread evenly over the month) and whether it is behind. When that day's number
     * could not be read, the last one of the month with its date: old news never makes a goal behind.
     *
     * @return array{value: float|null, target: float, expected: float, share: float|null, behind: bool, old: Carbon|null}
     */
    public function progress(?Scorecard $card): array
    {
        $target = (float) $this->target;
        $last = $card !== null && $card->value($this->metric) === null ? $card->lastWith($this->metric) : null;
        $card = $last ?? $card;
        $value = $card?->value($this->metric);
        $day = $card?->day ?? Carbon::now('Asia/Bahrain');
        $expected = round($target * $day->day / $day->daysInMonth, 3);

        return [
            'value' => $value,
            'target' => $target,
            'expected' => $expected,
            'share' => $value === null || $target <= 0 ? null : $value / $target,
            'behind' => $last === null && $value !== null && $value < $expected * self::BEHIND,
            'old' => $last?->day,
        ];
    }

    /** One line an agent reads: the goal, the number, the pace. */
    public function line(?Scorecard $card): string
    {
        $p = $this->progress($card);
        if ($p['value'] === null) {
            return "Goal #{$this->id} \"{$this->title}\": no number yet (the ERP could not be read). Do not call it zero or behind.";
        }
        if ($p['old'] !== null) {
            return sprintf('Goal #%d "%s": %s of %s this month on %s; today\'s number could not be read from the ERP yet, so do not call it behind.',
                $this->id, $this->title, number_format($p['value'], 0), number_format($p['target'], 0), $p['old']->format('j M'));
        }

        return sprintf('Goal #%d "%s": %s of %s this month; by today it should be %s, so it is %s.',
            $this->id, $this->title, number_format($p['value'], 0), number_format($p['target'], 0), number_format($p['expected'], 0),
            $p['behind'] ? 'BEHIND' : 'on pace');
    }
}
