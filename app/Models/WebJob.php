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
#[Fillable(['agent', 'user_id', 'title', 'details', 'page', 'status', 'it_reason', 'refusals', 'result', 'owner_note', 'finished_at', 'retries', 'carry_ons', 'seo_key', 'seo_project', 'handed_at', 'mohmd_alerted_at'])]
class WebJob extends Model
{
    /** Not finished yet. */
    public const OPEN = ['new', 'refused', 'owner', 'mohmd', 'waiting'];

    /**
     * A change waiting for a check may be decided while its request is in one of these.
     * A request handed to Mohmd or the owner keeps the changes the IT Manager already
     * proposed: approving one saves them redoing it.
     */
    public const DECIDABLE = ['new', 'waiting', 'owner', 'mohmd'];

    /** After this many refusals the owner decides. */
    public const MAX_REFUSALS = 3;

    public const STATUSES = [
        'new' => 'With the IT Manager',
        'refused' => 'Refused: the one who asked must rethink it',
        'owner' => 'Needs the owner',
        'mohmd' => 'With Mohmd',
        'waiting' => 'Changes waiting for approval',
        'done' => 'Done',
        'dropped' => 'Dropped',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['finished_at' => 'datetime', 'handed_at' => 'datetime', 'mohmd_alerted_at' => 'datetime', 'refusals' => 'integer', 'retries' => 'integer', 'carry_ons' => 'integer', 'seo_project' => 'integer'];
    }

    /** It came from an SEO recommendation (Monday SEO week). */
    public function isSeo(): bool
    {
        return $this->seo_key !== null && $this->seo_project !== null;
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
        return in_array($this->status, self::OPEN, true);
    }
}
