<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One day's numbers from the ERP, made by code (App\Office\Scorecard\ScorecardMaker).
 *
 * `data`: {"all": {"limousine": {...}, "rental": {...}, "abdullah": {...}}, "companies": {"<id>": {"name": "...", ...}}, "as_of": "..."}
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

    /** One number by its key, e.g. "limousine.month_value", for all companies together. */
    public function value(string $metric): ?float
    {
        $value = data_get($this->data, 'all.'.$metric);

        return is_numeric($value) ? (float) $value : null;
    }
}
