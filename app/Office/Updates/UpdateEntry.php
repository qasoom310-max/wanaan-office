<?php

namespace App\Office\Updates;

use Illuminate\Support\Carbon;

/**
 * One item on the "What's new" page: a change to the office, told to the
 * people who use it. Read from a file under `resources/updates/`.
 */
final class UpdateEntry
{
    /**
     * @param  list<string>  $points  what changed, one line each (the summary)
     * @param  list<string>  $details  the full explanation, one paragraph each
     * @param  list<string>  $guide  how to use it, one step each
     * @param  list<array{before: ?string, after: ?string, caption: string}>  $images  before/after pictures
     * @param  list<string>  $offices  the offices it is for; empty means every office
     */
    public function __construct(
        public readonly string $key,
        public readonly Carbon $date,
        public readonly string $area,
        public readonly string $title,
        public readonly array $points,
        public readonly array $details = [],
        public readonly array $guide = [],
        public readonly array $images = [],
        public readonly array $offices = [],
    ) {}

    /** The area's name as the filter shows it. */
    public function areaLabel(): string
    {
        return UpdateLog::AREAS[$this->area] ?? $this->area;
    }

    /** Whether there is more to read than the summary. */
    public function hasFullStory(): bool
    {
        return $this->details !== [] || $this->guide !== [] || $this->images !== [];
    }

    public function hasImage(string $file): bool
    {
        foreach ($this->images as $image) {
            if ($image['before'] === $file || $image['after'] === $file) {
                return true;
            }
        }

        return false;
    }

    /** Whether the words being searched for appear anywhere in the entry. */
    public function matches(string $search): bool
    {
        $search = mb_strtolower(trim($search));
        if ($search === '') {
            return true;
        }

        $text = mb_strtolower(implode("\n", [$this->title, $this->areaLabel(), ...$this->points, ...$this->details, ...$this->guide]));

        return str_contains($text, $search);
    }
}
