<?php

namespace App\Office;

use App\Models\AgentName;
use App\Models\Idea;
use App\Models\Setting;
use App\Models\WebJob;
use App\Office\Erp\ErpClient;
use App\Office\Erp\FareSeo;
use App\Office\Seo\SeoClient;
use App\Office\Tools\AgentTool;
use App\Office\Tools\ErpTools;
use App\Office\Tools\MissionTools;
use App\Office\Tools\OfficeTools;
use App\Office\Tools\SeoTools;
use App\Office\Tools\WebsiteTools;
use App\Office\Website\WordPressClient;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * The agents in the office, from config/office.php, with the names the owner gave them.
 */
class Team
{
    /** @var array<string, string>|null */
    private ?array $names = null;

    /**
     * @return array<string, array{title: string, team: string, role: string, phase: int, data: list<string>, erp?: list<string>, manager?: bool, brief: string}>
     */
    public function all(): array
    {
        return config('office.agents');
    }

    public function exists(string $agent): bool
    {
        return array_key_exists($agent, $this->all());
    }

    /** The Setting holding the owner's on/off switches: {"txt": true, ...}. */
    public const SWITCHES = 'agent_switches';

    /** The owner's model choice per agent, where it differs from the agent's own setting. */
    public const MODELS = 'agent_models';

    /** @var array<string, bool>|null */
    private ?array $switches = null;

    /** @var array<string, string>|null */
    private ?array $models = null;

    /**
     * Paused: the agent keeps its name and history but takes no part in meetings, is not
     * asked by colleagues, gets no routines and cannot be chatted with, until the owner
     * switches it on. The default comes from config ('paused'); the owner's switch wins.
     */
    public function isPaused(string $agent): bool
    {
        $this->switches ??= (array) (json_decode((string) Setting::read(self::SWITCHES), true) ?: []);

        return array_key_exists($agent, $this->switches) ? ! $this->switches[$agent] : (bool) ($this->get($agent)['paused'] ?? false);
    }

    /** Switch an agent on (true) or pause it (false). */
    public function switchAgent(string $agent, bool $on): void
    {
        $this->isPaused($agent);
        $this->switches[$agent] = $on;
        Setting::write(self::SWITCHES, (string) json_encode($this->switches));
    }

    /**
     * The AI model this agent thinks with: the owner's choice in Settings, else the
     * agent's own setting, else the office's. An agent that searches the web never gets
     * a model that cannot (it falls back to its own setting).
     */
    public function modelFor(string $agent): string
    {
        $models = (array) config('office.prices');
        $this->models ??= (array) (json_decode((string) Setting::read(self::MODELS), true) ?: []);
        $web = $this->searchesWeb($agent);
        foreach ([$this->models[$agent] ?? null, $this->get($agent)['model'] ?? null] as $model) {
            if (is_string($model) && isset($models[$model]) && (! $web || ($models[$model]['web'] ?? false))) {
                return $model;
            }
        }

        return (string) config('office.model');
    }

    /** The owner's model choice for one agent (null = back to the agent's own setting). */
    public function chooseModel(string $agent, ?string $model): void
    {
        $this->models ??= (array) (json_decode((string) Setting::read(self::MODELS), true) ?: []);
        if ($model === null || $model === ($this->get($agent)['model'] ?? config('office.model'))) {
            unset($this->models[$agent]);
        } else {
            $this->models[$agent] = $model;
        }
        Setting::write(self::MODELS, (string) json_encode($this->models));
    }

    /**
     * The agents at work now, in config order.
     *
     * @return list<string>
     */
    public function active(): array
    {
        return array_values(array_filter(array_keys($this->all()), fn (string $agent): bool => ! $this->isPaused($agent)));
    }

    public function isManager(string $agent): bool
    {
        return (bool) ($this->get($agent)['manager'] ?? false);
    }

    /**
     * Active managers: the only agents who speak to the owner.
     *
     * @return list<string>
     */
    public function managers(): array
    {
        return array_values(array_filter($this->active(), fn (string $agent): bool => $this->isManager($agent)));
    }

    /** The manager an employee reports to: the manager of its team, else the Secretary's boss (none). */
    public function managerOf(string $agent): ?string
    {
        if ($this->isManager($agent)) {
            return null;
        }
        $team = $this->get($agent)['team'];
        foreach ($this->managers() as $manager) {
            if ($this->get($manager)['team'] === $team) {
                return $manager;
            }
        }

        return null;
    }

    /**
     * @return array{title: string, team: string, role: string, phase: int, data: list<string>, brief: string}
     */
    public function get(string $agent): array
    {
        return $this->all()[$agent] ?? throw new InvalidArgumentException("No agent {$agent}.");
    }

    public function title(string $agent): string
    {
        return $this->get($agent)['title'];
    }

    public function nameOf(string $agent): ?string
    {
        $this->names ??= AgentName::pluck('name', 'agent')->all();

        return $this->names[$agent] ?? null;
    }

    /** "Noura" or, before it is named, "Secretary". */
    public function displayName(string $agent): string
    {
        return $this->nameOf($agent) ?? $this->title($agent);
    }

    /** "Noura · Secretary" or "Secretary". */
    public function label(string $agent): string
    {
        $name = $this->nameOf($agent);

        return $name !== null ? "{$name} · {$this->title($agent)}" : $this->title($agent);
    }

    /** True when the agent can read real data right now; false means it may only talk. */
    public function hasData(string $agent): bool
    {
        return $this->connectedSources($agent) !== [];
    }

    /**
     * The agent's data sources that are connected right now.
     *
     * @return list<string>
     */
    public function connectedSources(string $agent): array
    {
        return array_values(array_filter($this->get($agent)['data'], fn (string $source): bool => match ($source) {
            'erp' => app(ErpClient::class)->isConnected(),
            'seo' => app(SeoClient::class)->isConnected(),
            'web', 'office' => true,
            default => false,
        }));
    }

    /**
     * What the agent may use while answering: its data sources, plus asking the owner
     * (everyone) and asking IT (managers and IT).
     *
     * @return list<AgentTool>
     */
    public function toolsFor(string $agent, ?string $channel = null, ?int $ownerId = null): array
    {
        // A Rent Car Fares SEO room carries text typed in the ERP, so whatever it
        // says, the Marketing Manager can only read the SEO system and send this one
        // car's draft there — no planning, no website or IT requests, no colleagues,
        // no owner questions (owner, 2026-12-06, after the independent review).
        if ($channel !== null && ($car = Channels::fareSeoCar($channel)) !== null) {
            if ($agent !== 'mkt' || ! app(FareSeo::class)->isOn()) {
                return [];
            }
            $reading = in_array('seo', $this->connectedSources($agent), true) ? app(SeoTools::class)->all() : [];

            return [...$reading, app(FareSeo::class)->tool($car['company'], $car['car'])];
        }

        $sources = $this->connectedSources($agent);
        $office = app(OfficeTools::class);
        $tools = [];

        if (in_array('erp', $sources, true)) {
            array_push($tools, ...app(ErpTools::class)->forSections($this->get($agent)['erp'] ?? []));
        }
        if (in_array('seo', $sources, true)) {
            array_push($tools, ...app(SeoTools::class)->all());
        }
        if (in_array('office', $sources, true)) {
            array_push($tools, ...$office->reading());
        }
        if ($agent === 'it') {
            array_push($tools, ...$office->websitePlan());
        }
        // The IT Manager (the new website) and the Marketing Manager (the company website) may
        // plan in the SEO system: sections, main pages and the article calendar of the
        // projects the office key may write into — the SEO system enforces its own rules —
        // and ask the owner to open a new project (one tap on the Questions page).
        if (in_array($agent, ['it', 'mkt'], true) && in_array('seo', $sources, true)) {
            array_push($tools, ...app(SeoTools::class)->writing($this->title($agent)));
            $tools[] = app(SeoTools::class)->requestingProject($agent);
        }
        // The Marketing Manager may also research on his own (owner, 2026-12-10), within the
        // monthly budget the SEO system holds; it shows on that project's activity page.
        if ($agent === 'mkt' && in_array('seo', $sources, true)) {
            array_push($tools, ...app(SeoTools::class)->research());
            // And he may open any page of the SEO system, to read (owner, 2026-12-23: full access).
            $tools[] = app(SeoTools::class)->everyPage();
        }
        // The website: the IT Manager reads it, and changes it only while working on a
        // website request; everyone may ask for website work and rethink a refused one.
        $website = app(WebsiteTools::class);
        $job = $channel !== null && ($jobId = Channels::webJobId($channel)) !== null ? WebJob::find($jobId) : null;
        if ($agent === 'it' && app(WordPressClient::class)->isConnected()) {
            array_push($tools, ...$website->reading());
            if ($job !== null) {
                array_push($tools, ...$website->changing($job));
            }
        }
        // Asking for new website work happens in the normal chats, not inside a request
        // (so a refused request is changed, not filed again as another one).
        if ($job === null) {
            array_push($tools, ...$website->asking($agent));
        }
        // Everyone reads what the live website shows, from the IT Manager's notes.
        array_push($tools, ...$website->sharing());
        if ($job !== null && $job->agent === $agent && $agent !== 'it') {
            array_push($tools, ...$website->rethinking($job));
        }
        if (($playbook = $office->readPlaybook($agent)) !== null) {
            $tools[] = $playbook;
        }
        // Managers may read the owner's other offices' monthly reports, to think wider.
        if ($this->isManager($agent) && ($others = $office->otherOfficesReports()) !== null) {
            $tools[] = $others;
        }

        // Every agent may open files from its own conversation and ask the owner;
        // managers and IT may also ask IT for improvements.
        if ($channel !== null) {
            $tools[] = $office->openFile($channel, $ownerId);
            $idea = ($ideaId = Channels::ideaId($channel)) !== null ? Idea::find($ideaId) : null;
            if ($idea !== null && $idea->agent === $agent) {
                $tools[] = $office->improveRequest($idea);
            }
        }
        // Only managers speak to the owner (owner, 2026-12-03); employees ask their manager.
        if ($this->isManager($agent)) {
            $tools[] = $office->askOwner($agent);
        }
        if ($this->isManager($agent) || $agent === 'it') {
            $tools[] = $office->requestIt($agent);
            $tools[] = $office->closeOwnRequest($agent);
        }
        if ($this->get($agent)['manager'] ?? false) {
            $tools[] = $office->monthlyReport($agent);
        }
        // Managers chase their goals with missions they carry over days.
        array_push($tools, ...app(MissionTools::class)->for($agent, $channel));

        return $tools;
    }

    /** True when the agent may search the web while answering. */
    public function searchesWeb(string $agent): bool
    {
        return in_array('web', $this->connectedSources($agent), true);
    }

    /**
     * True when the agent may also open the pages it finds. Not one that reads the ERP: a page is written by
     * a stranger, and could try to talk an agent into giving our customers' data away.
     */
    public function opensPages(string $agent): bool
    {
        return $this->searchesWeb($agent) && ! in_array('erp', $this->get($agent)['data'], true);
    }

    /**
     * Agents grouped by team, in config order.
     *
     * @return Collection<string, list<string>>
     */
    public function byTeam(): Collection
    {
        return collect(array_keys($this->all()))->groupBy(fn (string $agent): string => $this->get($agent)['team'])
            ->map(fn (Collection $agents): array => $agents->values()->all());
    }

    /**
     * The agent a name or title points to, from an @mention in a message (active agents only).
     */
    public function mentionedIn(string $text): ?string
    {
        $lower = mb_strtolower($text);
        $found = null;
        $longest = 0;

        // The longest label wins, so "@Alia" is never taken for an agent called "Ali".
        foreach ($this->active() as $agent) {
            foreach (array_filter([$this->nameOf($agent), $this->title($agent)]) as $label) {
                if (str_contains($lower, '@'.mb_strtolower($label)) && mb_strlen($label) > $longest) {
                    $found = $agent;
                    $longest = mb_strlen($label);
                }
            }
        }

        return $found;
    }

    /**
     * Who can be @mentioned, for the chat's name list: every active agent, by the
     * name the chat inserts and its job title.
     *
     * @return list<array{name: string, title: string}>
     */
    public function mentionable(): array
    {
        return array_map(fn (string $agent): array => [
            'name' => $this->displayName($agent),
            'title' => $this->title($agent),
        ], $this->active());
    }

    public function forgetNames(): void
    {
        $this->names = null;
        $this->switches = null;
    }
}
