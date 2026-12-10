<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Something an agent needs the owner to answer before it can work well.
 * An answer becomes a fact. A question with an `action` is a yes/no the owner taps;
 * "yes" also carries the action out (see QuestionController).
 *
 * @property Carbon|null $answered_at
 * @property string|null $action
 * @property array<string, mixed>|null $action_data
 */
#[Fillable(['agent', 'question', 'why', 'action', 'action_data', 'answer', 'answered_by', 'answered_at', 'fact_id'])]
class Question extends Model
{
    /** Open questions an agent may have at once, so the page stays readable. */
    public const OPEN_PER_AGENT = 3;

    /** Open a project in the SEO system: action_data {name, website}. */
    public const OPEN_SEO_PROJECT = 'seo_project';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['answered_at' => 'datetime', 'action_data' => 'array'];
    }

    public function isOpen(): bool
    {
        return $this->answered_at === null;
    }
}
