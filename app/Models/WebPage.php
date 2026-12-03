<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * One page of the live website as the office last saw it: its latest picture and the
 * IT Manager's note of what a visitor sees there. Shared with every agent as text.
 */
#[Fillable(['url', 'title', 'shot', 'shot_at', 'description', 'described_at', 'changed_at'])]
class WebPage extends Model
{
    /** A note older than this is "old": worth a fresh look before relying on it. */
    public const FRESH_DAYS = 7;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['shot_at' => 'datetime', 'described_at' => 'datetime', 'changed_at' => 'datetime'];
    }

    /** The same page whatever the address details: no query, no trailing slash, no www. */
    public static function key(string $url): string
    {
        $parts = parse_url(trim($url));
        $host = preg_replace('/^www\./', '', strtolower((string) ($parts['host'] ?? '')));
        $path = rtrim(rawurldecode((string) ($parts['path'] ?? '')), '/');

        return mb_substr('https://'.$host.($path === '' ? '/' : $path), 0, 500);
    }

    public static function at(string $url): self
    {
        return self::firstOrNew(['url' => self::key($url)]);
    }

    /** The note still matches the page: written after the last office change, and recently. */
    public function noteIsCurrent(): bool
    {
        return $this->described_at !== null
            && ($this->changed_at === null || $this->described_at->greaterThanOrEqualTo($this->changed_at))
            && $this->described_at->greaterThan(now()->subDays(self::FRESH_DAYS));
    }

    /** @return array<string, mixed> what an agent reads */
    public function forAgent(): array
    {
        return [
            'page' => $this->url,
            'title' => $this->title,
            'what_a_visitor_sees' => $this->description ?? 'No note yet: ask the IT Manager to look at it.',
            'noted' => $this->described_at?->timezone('Asia/Bahrain')->format('j M Y, H:i'),
            'current' => $this->noteIsCurrent(),
            'warning' => match (true) {
                $this->description === null => null,
                $this->changed_at !== null && $this->described_at !== null && $this->changed_at->greaterThan($this->described_at) => 'The page was changed after this note.',
                ! $this->noteIsCurrent() => 'This note is more than '.self::FRESH_DAYS.' days old.',
                default => null,
            },
        ];
    }
}
