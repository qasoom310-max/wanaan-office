<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Website work someone asked the IT Manager for. He does it or refuses it with a reason;
 * the one who asked then changes the request or drops it.
 */
#[Fillable(['agent', 'user_id', 'title', 'details', 'page', 'status', 'it_reason', 'refusals', 'result', 'owner_note', 'finished_at', 'retries', 'carry_ons'])]
class WebJob extends Model
{
    /** After this many refusals the owner decides. */
    public const MAX_REFUSALS = 3;

    public const STATUSES = [
        'new' => 'With the IT Manager',
        'refused' => 'Refused: the one who asked must rethink it',
        'owner' => 'Needs the owner',
        'waiting' => 'Changes waiting for approval',
        'done' => 'Done',
        'dropped' => 'Dropped',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['finished_at' => 'datetime', 'refusals' => 'integer', 'retries' => 'integer', 'carry_ons' => 'integer'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<WebChange, $this> */
    public function changes(): HasMany
    {
        return $this->hasMany(WebChange::class);
    }

    public function channel(): string
    {
        return 'web:'.$this->id;
    }

    public function isOpen(): bool
    {
        return in_array($this->status, ['new', 'refused', 'owner', 'waiting'], true);
    }
}
