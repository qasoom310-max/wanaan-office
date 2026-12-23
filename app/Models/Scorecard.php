<?php

namespace App\Models;

use App\Office\Scorecard\ScorecardMaker;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One day's numbers from the ERP, made by code (App\Office\Scorecard\ScorecardMaker).
 *
 * `data`: {"all": {"limousine": {...}, "rental": {...}, "abdullah": {...}}, "companies": {"<id>": {"name": "...", ...}},
 *         "missing": ["limousine"], "tries": 1, "as_of": "..."}
 * `missing`: the sections a company did not answer for, so their sum is not a number.
 * `problems`: what could not be read, in plain words.
 *
 * @property Carbon $day
 * @property array<string, mixed> $data
 * @property list<string>|null $problems
 */
#[Fillable(['day', 'data', 'problems'])]
class Scorecard extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['day' => 'date', 'data' => 'array', 'problems' => 'array'];
    }

    /** The newest scorecard, or null before the first one is made. */
    public static function latest(): ?self
    {
        return self::query()->orderByDesc('day')->first();
    }

    /**
     * The newest earlier scorecard of the same month that has this number: what to show, with its date,
     * while today's could not be read.
     */
    public function lastWith(string $metric): ?self
    {
        return self::query()->whereDate('day', '<', $this->day)->whereDate('day', '>=', $this->day->copy()->startOfMonth())
            ->orderByDesc('day')->get()->first(fn (self $card): bool => $card->value($metric) !== null);
    }

    /**
     * One number by its key, e.g. "limousine.month_value", for all companies together. Null while a company
     * did not answer: the others alone would show too little, often a plain 0 (owner, 2026-12-23).
     */
    public function value(string $metric): ?float
    {
        // A scorecard from before 23 December did not say which section was missing, only that something was.
        $missing = $this->data['missing'] ?? ($this->problems ? ScorecardMaker::SECTIONS : []);
        if (in_array(strtok($metric, '.'), $missing, true)) {
            return null;
        }
        $value = data_get($this->data, 'all.'.$metric);

        return is_numeric($value) ? (float) $value : null;
    }
}
