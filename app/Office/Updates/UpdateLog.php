<?php

namespace App\Office\Updates;

use Illuminate\Support\Carbon;
use InvalidArgumentException;
use JsonException;

/**
 * The office's own news: every change shipped, written for the people who use
 * it, newest first. The same idea as the ERP's "What's new" page.
 *
 * Entries are files in `resources/updates/`, one per change, named
 * `YYYY-MM-DD-short-name.json`. They live in the repository on purpose: the
 * entry is written in the same commit as the change, so the news cannot lag
 * behind the code, and one file per change means two people never collide.
 * See resources/updates/README.md for what an entry must say.
 */
final class UpdateLog
{
    /** The parts of the office an entry can belong to, in the order the filter shows them. */
    public const AREAS = [
        'office' => 'Office',
        'agents' => 'Agents',
        'it-board' => 'IT board',
        'website-plan' => 'Website plan',
        'reports' => 'Reports',
        'facts' => 'Facts & questions',
        'settings' => 'Users & settings',
    ];

    /**
     * From this day on an entry must carry the full story (the explanation and
     * the steps), not only the summary. Earlier entries were written afterwards
     * from the history and are summaries.
     */
    public const FULL_STORY_FROM = '2026-12-03';

    /** Picture file names: lowercase, no folders, images only. */
    private const IMAGE_NAME = '/^[a-z0-9][a-z0-9-]*\.(png|jpg|jpeg|webp)$/';

    private string $directory;

    /** @var list<UpdateEntry>|null */
    private ?array $entries = null;

    public function __construct(?string $directory = null)
    {
        $this->directory = $directory ?? resource_path('updates');
    }

    /**
     * Every entry, newest first.
     *
     * The menu reads this on every page, so a bad entry costs one news item,
     * never the whole office: it is reported and left out. The tests call
     * read() on each file directly, so a bad one still stops at CI.
     *
     * @return list<UpdateEntry>
     */
    public function all(): array
    {
        if ($this->entries !== null) {
            return $this->entries;
        }

        $entries = [];
        // An office opened later shows only its own news, not what was built before it.
        $from = config('office.updates_from');
        foreach (glob($this->directory.'/*.json') ?: [] as $file) {
            if (is_string($from) && basename($file) < $from) {
                continue;
            }
            try {
                $entry = $this->read($file);
                if ($entry->offices === [] || in_array(config('office.profile'), $entry->offices, true)) {
                    $entries[] = $entry;
                }
            } catch (InvalidArgumentException $e) {
                report($e);
            }
        }

        usort($entries, static fn (UpdateEntry $a, UpdateEntry $b): int => [$b->date->getTimestamp(), $b->key] <=> [$a->date->getTimestamp(), $a->key]);

        return $this->entries = $entries;
    }

    /** One entry by its key (its file name without `.json`), or null. */
    public function find(string $key): ?UpdateEntry
    {
        foreach ($this->all() as $entry) {
            if ($entry->key === $key) {
                return $entry;
            }
        }

        return null;
    }

    /** The newest entry's key, for the "something new" dot. Null when there are none. */
    public function latestKey(): ?string
    {
        return ($this->all()[0] ?? null)?->key;
    }

    /**
     * Where an entry's picture is on disk, or null when the entry does not
     * name it. Only files an entry names can ever be served.
     */
    public function imagePath(string $key, string $file): ?string
    {
        $entry = $this->find($key);
        if ($entry === null || ! $entry->hasImage($file)) {
            return null;
        }

        $path = $this->directory.'/images/'.$key.'/'.$file;

        return is_file($path) ? $path : null;
    }

    /** Read and check one file. Throws on anything that would show a broken entry. */
    public function read(string $file): UpdateEntry
    {
        $key = basename($file, '.json');

        if (preg_match('/^(\d{4}-\d{2}-\d{2})-[a-z0-9]+(?:-[a-z0-9]+)*$/', $key, $m) !== 1) {
            throw new InvalidArgumentException("Update file [{$key}] must be named YYYY-MM-DD-short-name.json.");
        }

        try {
            $data = json_decode((string) file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException("Update file [{$key}] is not valid JSON: {$e->getMessage()}");
        }

        if (! is_array($data)) {
            throw new InvalidArgumentException("Update file [{$key}] must hold a JSON object.");
        }

        $date = Carbon::createFromFormat('!Y-m-d', $m[1]);
        if (! $date instanceof Carbon || $date->format('Y-m-d') !== $m[1]) {
            throw new InvalidArgumentException("Update file [{$key}] does not start with a real date.");
        }

        $area = $data['area'] ?? null;
        if (! is_string($area) || ! array_key_exists($area, self::AREAS)) {
            throw new InvalidArgumentException("Update file [{$key}] needs \"area\" to be one of: ".implode(', ', array_keys(self::AREAS)).'.');
        }

        $title = $data['title'] ?? null;
        if (! is_string($title) || trim($title) === '') {
            throw new InvalidArgumentException("Update file [{$key}] needs a title.");
        }

        $points = $this->lines($key, $data, 'points');
        if ($points === []) {
            throw new InvalidArgumentException("Update file [{$key}] needs at least one point.");
        }

        $details = $this->lines($key, $data, 'details');
        $guide = $this->lines($key, $data, 'guide');
        if ($m[1] >= self::FULL_STORY_FROM && ($details === [] || $guide === [])) {
            throw new InvalidArgumentException("Update file [{$key}] needs \"details\" (the full explanation) and \"guide\" (the steps).");
        }

        return new UpdateEntry($key, $date, $area, trim($title), $points, $details, $guide, $this->images($key, $data), $this->offices($key, $data));
    }

    /**
     * The optional offices an entry belongs to (for example `["kaleem"]`).
     * Absent means every office; present must name offices that exist.
     *
     * @param  array<mixed>  $data
     * @return list<string>
     */
    private function offices(string $key, array $data): array
    {
        if (! array_key_exists('offices', $data)) {
            return [];
        }

        $offices = $data['offices'];
        $known = array_keys((array) config('office.offices'));
        if (! is_array($offices) || $offices === [] || ! array_is_list($offices)
            || array_diff($offices, $known) !== [] || count(array_unique($offices)) !== count($offices)) {
            throw new InvalidArgumentException("Update file [{$key}]: \"offices\" must be a list of offices from: ".implode(', ', $known).'.');
        }

        return $offices;
    }

    /**
     * An optional list of lines. Absent is fine; present must be a non-empty
     * list of non-empty strings.
     *
     * @param  array<mixed>  $data
     * @return list<string>
     */
    private function lines(string $key, array $data, string $field): array
    {
        if (! array_key_exists($field, $data)) {
            return [];
        }

        $lines = $data[$field];
        if (! is_array($lines) || $lines === [] || ! array_is_list($lines)) {
            throw new InvalidArgumentException("Update file [{$key}]: \"{$field}\" must be a list of lines.");
        }

        $out = [];
        foreach ($lines as $line) {
            if (! is_string($line) || trim($line) === '') {
                throw new InvalidArgumentException("Update file [{$key}] has an empty line in \"{$field}\".");
            }
            $out[] = trim($line);
        }

        return $out;
    }

    /**
     * The optional before/after pictures, each in `images/<entry key>/`.
     *
     * @param  array<mixed>  $data
     * @return list<array{before: ?string, after: ?string, caption: string}>
     */
    private function images(string $key, array $data): array
    {
        $images = $data['images'] ?? [];
        if (! is_array($images) || ! array_is_list($images)) {
            throw new InvalidArgumentException("Update file [{$key}]: \"images\" must be a list.");
        }

        $out = [];
        foreach ($images as $image) {
            if (! is_array($image)) {
                throw new InvalidArgumentException("Update file [{$key}]: each image must be an object.");
            }

            $pair = ['before' => null, 'after' => null];
            foreach (array_keys($pair) as $side) {
                $file = $image[$side] ?? null;
                if ($file === null) {
                    continue;
                }
                if (! is_string($file) || preg_match(self::IMAGE_NAME, $file) !== 1) {
                    throw new InvalidArgumentException("Update file [{$key}]: \"{$side}\" must be a plain image file name (lowercase letters, digits, dashes; png, jpg or webp).");
                }
                if (! is_file($this->directory.'/images/'.$key.'/'.$file)) {
                    throw new InvalidArgumentException("Update file [{$key}]: picture [{$file}] is not in images/{$key}/.");
                }
                $pair[$side] = $file;
            }

            if ($pair['before'] === null && $pair['after'] === null) {
                throw new InvalidArgumentException("Update file [{$key}]: an image needs a \"before\" or an \"after\" picture.");
            }

            $caption = $image['caption'] ?? null;
            if (! is_string($caption) || trim($caption) === '') {
                throw new InvalidArgumentException("Update file [{$key}]: every image needs a caption.");
            }

            $out[] = ['before' => $pair['before'], 'after' => $pair['after'], 'caption' => trim($caption)];
        }

        return $out;
    }
}
