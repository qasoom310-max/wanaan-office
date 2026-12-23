<?php

namespace App\Office\Seo;

use App\Models\Setting;
use App\Office\Erp\ErpProblem;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Reads the Qassim SEO system through its read-only office API (/api/office/v1).
 */
class SeoClient
{
    public const URL = 'seo_url';

    public const KEY = 'seo_key';

    /** The projects the office may write into, comma separated (e.g. "1,2"). */
    public const WRITE_PROJECT = 'seo_write_project';

    /** @return list<int> */
    public function writeProjects(): array
    {
        $ids = [];
        foreach (explode(',', (string) Setting::read(self::WRITE_PROJECT)) as $id) {
            if (ctype_digit(trim($id))) {
                $ids[] = (int) trim($id);
            }
        }

        return array_values(array_unique($ids));
    }

    /** The only writable project when there is exactly one, else null. */
    public function writeProject(): ?int
    {
        $ids = $this->writeProjects();

        return count($ids) === 1 ? $ids[0] : null;
    }

    /**
     * Add or change something in a writable project (POST or PATCH only). With several
     * writable projects the caller must say which; the SEO system checks it again.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     *
     * @throws ErpProblem
     */
    public function write(string $method, string $path, array $body, ?int $project = null): array
    {
        $allowed = $this->writeProjects();
        if ($allowed === []) {
            throw new ErpProblem('the office has no project it may write into');
        }
        $project ??= count($allowed) === 1 ? $allowed[0] : null;
        if ($project === null) {
            throw new ErpProblem('say which project (project_id): the office may write into projects '.implode(', ', $allowed));
        }
        if (! in_array($project, $allowed, true)) {
            throw new ErpProblem('the office may not write in project '.$project.'; only in '.implode(', ', $allowed));
        }

        try {
            $response = Http::withToken((string) Setting::read(self::KEY))->acceptJson()->timeout(120)
                ->send($method, rtrim((string) Setting::read(self::URL), '/').'/api/office/v1/projects/'.$project.'/'.ltrim($path, '/'), ['json' => $body]);
        } catch (ConnectionException) {
            throw new ErpProblem('the SEO system could not be reached or did not answer in time; a research may still be finishing, so wait two minutes and check seo_research or seo_rankings before trying again. This never stops the weekly rank tracking, which the SEO system runs every night by itself');
        }

        // Refusals the agent can act on, with the SEO system's reason: a conflict, a rule, the
        // research budget used up (402), another research still running (429), the data service
        // failing (502) or not connected (503). Its own error while researching (500) comes with
        // a reason too: what was bought before it is already counted.
        if (in_array($response->status(), [402, 409, 422, 429, 502, 503], true) || ($response->status() === 500 && is_string($response->json('error')))) {
            $errors = $response->json('errors');

            return ['refused' => $response->json('error') ?? (is_array($errors) ? implode(' ', array_merge(...array_values($errors))) : ($response->json('message') ?? 'refused'))];
        }
        if (! $response->successful()) {
            throw new ErpProblem(match ($response->status()) {
                401 => 'the SEO system refused the office key',
                403 => 'the office may not write in that project',
                default => 'the SEO system answered with an error ('.$response->status().')',
            });
        }

        return (array) $response->json();
    }

    /**
     * Open a project for a website in the SEO system, within the office key's allowance
     * (the SEO system decides and counts); the office may then write into it. When the
     * website already has a project this office may read, that one comes back instead,
     * read only.
     *
     * @return array{id: int, created: bool}|array{refused: string}
     *
     * @throws ErpProblem
     */
    public function openProject(string $name, string $website, ?string $facts = null): array
    {
        try {
            $response = Http::withToken((string) Setting::read(self::KEY))->acceptJson()->timeout(60)
                ->post(rtrim((string) Setting::read(self::URL), '/').'/api/office/v1/projects', array_filter(['name' => $name, 'website' => $website, 'facts' => $facts], fn ($value): bool => $value !== null && $value !== ''));
        } catch (ConnectionException) {
            throw new ErpProblem('the SEO system could not be reached; try again in a few minutes');
        }

        if (in_array($response->status(), [403, 409, 422], true)) {
            $errors = $response->json('errors');

            return ['refused' => (string) ($response->json('error') ?? (is_array($errors) ? implode(' ', array_merge(...array_values($errors))) : ($response->json('message') ?? 'refused')))];
        }
        if (! $response->successful() || ! is_numeric($response->json('data.id'))) {
            throw new ErpProblem($response->status() === 401 ? 'the SEO system refused the office key' : 'the SEO system answered with an error ('.$response->status().')');
        }

        $id = (int) $response->json('data.id');
        $writes = $this->writeProjects();
        // Only a project this key opened may be written into; one that already existed is read only.
        if ($response->json('created') === true && ! in_array($id, $writes, true)) {
            $writes[] = $id;
            Setting::write(self::WRITE_PROJECT, implode(',', $writes));
        }

        return ['id' => $id, 'created' => (bool) $response->json('created')];
    }

    /** The host of a website address, lower case and without "www.", or null when it has none. */
    public static function host(string $website): ?string
    {
        $host = parse_url(trim($website), PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return null;
        }

        return preg_replace('/^www\./', '', strtolower($host));
    }

    public function isConnected(): bool
    {
        return filled(Setting::read(self::URL)) && filled(Setting::read(self::KEY));
    }

    /**
     * @param  array<string, scalar|null>  $query
     * @return array<string, mixed>
     *
     * @throws ErpProblem
     */
    public function get(string $path, array $query = []): array
    {
        return $this->answerOf($this->fetch($path, $query, 30));
    }

    /**
     * A read the SEO system may refuse with a reason the agent can act on (no such page, only the
     * owner opens it, opened too often): the reason comes back as ['refused' => …] instead of an error.
     *
     * @param  array<string, scalar|null>  $query
     * @return array<string, mixed>
     *
     * @throws ErpProblem
     */
    public function ask(string $path, array $query = []): array
    {
        $response = $this->fetch($path, $query, 60);

        if (in_array($response->status(), [403, 404, 422, 429], true) && is_string($response->json('error'))) {
            return ['refused' => $response->json('error')];
        }

        return $this->answerOf($response);
    }

    /**
     * @param  array<string, scalar|null>  $query
     *
     * @throws ErpProblem
     */
    private function fetch(string $path, array $query, int $seconds): Response
    {
        try {
            return Http::withToken((string) Setting::read(self::KEY))
                ->acceptJson()
                ->timeout($seconds)
                ->get(rtrim((string) Setting::read(self::URL), '/').'/api/office/v1/'.ltrim($path, '/'), array_filter($query, fn ($value): bool => $value !== null && $value !== ''));
        } catch (ConnectionException) {
            throw new ErpProblem('the SEO system could not be reached');
        }
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ErpProblem
     */
    private function answerOf(Response $response): array
    {
        if (! $response->successful()) {
            throw new ErpProblem(match ($response->status()) {
                401 => 'the SEO system refused the office key',
                403 => 'the SEO system does not let the office read that project',
                404 => 'the SEO system has no such item',
                default => 'the SEO system answered with an error ('.$response->status().')',
            });
        }

        return (array) $response->json();
    }
}
