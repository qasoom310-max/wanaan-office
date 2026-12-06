<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One change on the website, kept with what was there before so it can be put back.
 */
#[Fillable(['web_job_id', 'kind', 'wp_id', 'wp_title', 'wp_link', 'before', 'after', 'why_approval', 'status', 'error', 'reject_reason', 'decided_by', 'undone_by', 'applied_at', 'before_shot', 'after_shot', 'shot_note', 'decided_at', 'alerted_at', 'owner_alerted_at'])]
class WebChange extends Model
{
    public const KINDS = [
        'text' => 'Text',
        'seo' => 'Google title and description',
        'draft' => 'New blog draft',
        'status' => 'Publish or unpublish',
        'price' => 'Price',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['before' => 'array', 'after' => 'array', 'applied_at' => 'datetime', 'decided_at' => 'datetime', 'alerted_at' => 'datetime', 'owner_alerted_at' => 'datetime'];
    }

    /**
     * Changes a person can still approve or not: waiting, on a request that is not closed.
     *
     * @param  Builder<WebChange>  $query
     */
    public function scopeAwaitingCheck(Builder $query): void
    {
        $query->where('status', 'waiting')->whereHas('job', fn (Builder $job) => $job->whereIn('status', WebJob::DECIDABLE));
    }

    /** @return BelongsTo<WebJob, $this> */
    public function job(): BelongsTo
    {
        return $this->belongsTo(WebJob::class, 'web_job_id');
    }

    public const STATES = [
        'waiting' => 'waiting for a check',
        'applying' => 'being made',
        'applied' => 'live',
        'rejected' => 'not approved',
        'undone' => 'put back',
        'failed' => 'failed',
        'unknown' => 'the website did not answer: check the page',
    ];

    /** The page can be pictured: it has a public address (a draft has none). */
    public function canPicture(): bool
    {
        return $this->kind !== 'draft' && preg_match('#^https://#i', (string) $this->wp_link) === 1;
    }

    /** A live change can be put back, except a draft (it never showed). */
    public function canUndo(): bool
    {
        return $this->status === 'applied' && $this->kind !== 'draft';
    }
}
