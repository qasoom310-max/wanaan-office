<?php

namespace App\Office\Erp;

use App\Models\Setting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Reads the Wanaan ERP through its read-only office API (/api/office/v1). The ERP
 * itself refuses anything but reading; this client sends GET, plus two narrow
 * writes: a Rent Car Fares SEO draft ({@see postFareSeoDraft()}) and the Marketing
 * Manager's own ad-calendar events ({@see writeAdCalendar()}). It never sends DELETE.
 */
class ErpClient
{
    public const URL = 'erp_url';

    public const KEY = 'erp_key';

    public const WORKSPACES = 'erp_workspaces';

    public function isConnected(): bool
    {
        return filled($this->url()) && filled($this->key()) && $this->workspaceIds() !== [];
    }

    /**
     * The company databases the office may read, as the owner set them.
     *
     * @return list<int>
     */
    public function workspaceIds(): array
    {
        $raw = (string) Setting::read(self::WORKSPACES);

        return array_values(array_unique(array_map('intval', array_filter(explode(',', $raw), 'ctype_digit'))));
    }

    /**
     * @param  array<string, scalar|null>  $query
     * @return array<string, mixed>
     *
     * @throws ErpProblem
     */
    public function get(string $path, int $workspace, array $query = []): array
    {
        if (! in_array($workspace, $this->workspaceIds(), true)) {
            throw new ErpProblem("company {$workspace} is not one the office may read");
        }

        try {
            $response = Http::withToken((string) $this->key())
                ->withHeaders(['X-Workspace' => (string) $workspace])
                ->acceptJson()
                ->timeout(30)
                ->get(rtrim((string) $this->url(), '/').'/api/office/v1/'.ltrim($path, '/'), array_filter($query, fn ($value): bool => $value !== null && $value !== ''));
        } catch (ConnectionException) {
            throw new ErpProblem('the ERP could not be reached');
        }

        if (! $response->successful()) {
            $reason = $response->json('error');
            throw new ErpProblem(match ($response->status()) {
                401 => 'the ERP refused the office key',
                403 => 'the ERP does not let the office read that company',
                422 => 'the ERP did not accept the question: '.(is_string($reason) ? $reason : 'invalid filter'),
                default => 'the ERP answered with an error ('.$response->status().')',
            });
        }

        return (array) $response->json();
    }

    /**
     * The ONE write the office ever sends the ERP (owner, 2026-12-06): the Marketing
     * Manager's SEO draft for a Rent Car Fares car a person asked for. The ERP takes
     * it only from a key switched on for it, keeps it as a draft, and a person
     * approves it there.
     *
     * @param  array<string, mixed>  $draft
     * @return array<string, mixed>
     *
     * @throws ErpProblem
     */
    public function postFareSeoDraft(int $workspace, int $carId, array $draft): array
    {
        if (! in_array($workspace, $this->workspaceIds(), true)) {
            throw new ErpProblem("company {$workspace} is not one the office may use");
        }

        try {
            $response = Http::withToken((string) $this->key())
                ->withHeaders(['X-Workspace' => (string) $workspace])
                ->acceptJson()
                ->timeout(30)
                ->post(rtrim((string) $this->url(), '/').'/api/office/v1/rental/fare-cars/'.$carId.'/seo-draft', $draft);
        } catch (ConnectionException) {
            throw new ErpProblem('the ERP could not be reached');
        }

        if (! $response->successful()) {
            $reason = $response->json('error');
            throw new ErpProblem(match ($response->status()) {
                401 => 'the ERP refused the office key',
                403 => 'the ERP does not let this office key write SEO drafts (the owner switches it on in the ERP)',
                404 => 'the ERP has no such car',
                422 => 'the ERP did not take the draft: '.(is_string($reason) ? $reason : 'invalid draft'),
                default => 'the ERP answered with an error ('.$response->status().')',
            });
        }

        return (array) $response->json();
    }

    /**
     * The second write (owner, 2026-12-10): the Marketing Manager adds a selling window
     * to the ERP's ad calendar (POST, no id) or edits one the office added (PATCH, with
     * its id). There is no other path and no other method here, and the ERP checks it
     * all again: only a key switched on for it, never the owner's own events, never a
     * closure, never a delete.
     *
     * A refusal the agent can act on comes back as ['refused' => the ERP's reason]
     * instead of an exception, as the SEO system's writes do.
     *
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     *
     * @throws ErpProblem
     */
    public function writeAdCalendar(int $workspace, ?int $eventId, array $event): array
    {
        if (! in_array($workspace, $this->workspaceIds(), true)) {
            throw new ErpProblem("company {$workspace} is not one the office may use");
        }
        if ($eventId !== null && $eventId < 1) {
            throw new ErpProblem('that is not an event id');
        }

        $url = rtrim((string) $this->url(), '/').'/api/office/v1/ads-calendar/events'.($eventId !== null ? '/'.$eventId : '');

        try {
            $response = Http::withToken((string) $this->key())
                ->withHeaders(['X-Workspace' => (string) $workspace])
                ->acceptJson()
                ->timeout(30)
                ->send($eventId !== null ? 'PATCH' : 'POST', $url, ['json' => $event]);
        } catch (ConnectionException) {
            throw new ErpProblem('the ERP could not be reached, so nothing was changed');
        }

        if ($response->status() === 401) {
            throw new ErpProblem('the ERP refused the office key');
        }
        if (in_array($response->status(), [402, 403, 404, 405, 409, 422, 429], true) || $response->serverError()) {
            $reason = $response->json('error');

            return ['refused' => is_string($reason) && $reason !== '' ? $reason : match (true) {
                $response->status() === 429 => 'too many changes in a short time; wait a minute',
                $response->serverError() => 'the ERP had an error of its own ('.$response->status().')',
                default => 'refused ('.$response->status().')',
            }];
        }
        if (! $response->successful()) {
            throw new ErpProblem('the ERP answered with an error ('.$response->status().')');
        }

        return (array) $response->json();
    }

    /**
     * Ask an ERP which companies a key may read, before saving the connection.
     *
     * @return list<array{id: int, name: string}>
     *
     * @throws ErpProblem
     */
    public function companiesFor(string $url, string $key): array
    {
        try {
            $response = Http::withToken($key)->acceptJson()->timeout(30)->get($url.'/api/office/v1/workspaces');
        } catch (ConnectionException) {
            throw new ErpProblem('the ERP could not be reached at that address');
        }

        if ($response->status() === 401) {
            throw new ErpProblem('the ERP refused the key: check it was copied whole and is not switched off');
        }
        if (! $response->successful()) {
            throw new ErpProblem('the ERP answered with an error ('.$response->status().'). Is this the right address?');
        }

        return array_values(array_map(fn (array $row): array => ['id' => (int) $row['id'], 'name' => (string) $row['name']], (array) $response->json('data', [])));
    }

    private function url(): ?string
    {
        return Setting::read(self::URL);
    }

    private function key(): ?string
    {
        return Setting::read(self::KEY);
    }
}
