<?php

namespace App\Office\Tools;

use App\Office\Seo\SeoClient;
use Illuminate\Support\Carbon;

/**
 * The whole SEO system as the marketing team reads it: what the websites rank for and
 * the plan to get there, the writing calendar and the articles, the site's sections and
 * every page, the posts and backlinks being followed, the numbers and how they changed,
 * the recommendations and the adviser's latest report. Marketing follows these decisions.
 */
class SeoTools
{
    /** Pages read from the SEO system at most, matching pages listed, and the most listed in full. */
    private const PAGES_READ = 3000;

    private const PAGES_SHOWN = 400;

    private const PAGES_FULL = 30;

    public function __construct(private SeoClient $seo) {}

    /**
     * @return list<AgentTool>
     */
    public function all(): array
    {
        $project = ['type' => 'integer', 'description' => 'The project (website) id, from seo_projects.'];
        $byProject = fn (string $what): array => ['type' => 'object', 'properties' => ['project_id' => $project], 'required' => ['project_id']];
        $read = fn (string $path): \Closure => fn (array $in): string => $this->json($this->seo->get('projects/'.(int) $in['project_id'].'/'.$path));

        return [
            new AgentTool('seo_projects', 'The websites the SEO system works on, with the confirmed business facts to write from. Call this first.',
                ['type' => 'object', 'properties' => new \stdClass],
                fn (): string => 'Opening the SEO system: projects',
                fn (): string => $this->json($this->seo->get('projects'))),
            new AgentTool('seo_campaigns', 'The keywords a website is working to rank for: target position, the route chosen, the plan and how far it has got. Marketing content should support these.',
                $byProject('campaigns'), fn (): string => 'Opening the SEO system: keywords and plans', $read('campaigns')),
            new AgentTool('seo_content', 'The writing calendar: every planned, written or published piece, its keyword, section, date and whether it is late.',
                $byProject('content'), fn (): string => 'Opening the SEO system: the writing calendar', $read('content')),
            new AgentTool('seo_content_item', 'One written piece in full (title, description, article, image prompt), to turn into posts, captions, pictures or a video script.',
                ['type' => 'object', 'properties' => ['project_id' => $project, 'content_id' => ['type' => 'integer', 'description' => 'The piece id, from seo_content.']], 'required' => ['project_id', 'content_id']],
                fn (): string => 'Opening the SEO system: an article',
                fn (array $in): string => $this->json($this->seo->get('projects/'.(int) $in['project_id'].'/content/'.(int) $in['content_id']))),
            new AgentTool('seo_structure', 'The website\'s sections and main pages, and the page each one should send visitors to. Use it to pick the link for a post.',
                $byProject('structure'), fn (): string => 'Opening the SEO system: site sections', $read('structure')),
            new AgentTool('seo_numbers', 'The newest numbers of each kind for a website: search, overview, checks.',
                $byProject('numbers'), fn (): string => 'Opening the SEO system: the numbers', $read('numbers')),
            new AgentTool('seo_pages', 'The pages of a website as the SEO system\'s crawler last read them. The answer says how many days ago that was: it can be weeks old, so check the live page before acting on it. Without a filter you get one short row per page (address, title, status, no-index). Narrow it with problem or url_contains to get the full details of a few pages (main heading, outline, description, word count, images without alt text, schema, speed); use that to check a page before linking to it or writing about it.',
                ['type' => 'object', 'properties' => [
                    'project_id' => $project,
                    'problem' => ['type' => 'string', 'enum' => ['no_title', 'same_title', 'no_description', 'no_index', 'not_working', 'redirect'], 'description' => 'Only pages with this problem.'],
                    'url_contains' => ['type' => 'string', 'description' => 'A part of the address, e.g. /rent/ or /ar/.'],
                ], 'required' => ['project_id']],
                fn (): string => 'Opening the SEO system: the website\'s pages',
                fn (array $in): string => $this->json($this->pages((int) $in['project_id'], (string) ($in['problem'] ?? ''), (string) ($in['url_contains'] ?? '')))),
            new AgentTool('seo_links', 'The blog posts and backlinks being followed: where they are, whether they still work and point to our page, and their 14/30/45/60-day reviews (indexed, clicks, impressions, position, top searches).',
                $byProject('links'), fn (): string => 'Opening the SEO system: posts and backlinks', $read('links')),
            new AgentTool('seo_history', 'How one kind of number changed over time, newest first. kind is search, overview, checks or campaign:<campaign id>.',
                ['type' => 'object', 'properties' => ['project_id' => $project, 'kind' => ['type' => 'string', 'description' => 'search, overview, checks or campaign:<id> (default search).']], 'required' => ['project_id']],
                fn (): string => 'Opening the SEO system: how the numbers changed',
                fn (array $in): string => $this->json($this->seo->get('projects/'.(int) $in['project_id'].'/history', ['kind' => $in['kind'] ?? 'search', 'limit' => 60]))),
            new AgentTool('seo_recommendations', 'The SEO system\'s Recommendations page: what to do next for a website, most important first, who it is for and how much work it is.',
                $byProject('recommendations'), fn (): string => 'Opening the SEO system: recommendations', $read('recommendations')),
            new AgentTool('seo_google', 'Google\'s own numbers per page for the last 28 days, from the website\'s Search Console and Analytics: clicks, times shown, average position, visits from Google search, key events and the "interest" event (e.g. WhatsApp clicks). Busiest pages first. Use it before deciding which page owns a search, before any merge, and for the weekly report.',
                ['type' => 'object', 'properties' => ['project_id' => $project, 'limit' => ['type' => 'integer', 'description' => 'How many pages, up to 500 (default 100).']], 'required' => ['project_id']],
                fn (): string => 'Opening Google numbers per page',
                fn (array $in): string => $this->json($this->seo->get('projects/'.(int) $in['project_id'].'/google', ['limit' => min(500, max(1, (int) ($in['limit'] ?? 100)))]))),
            new AgentTool('seo_searches', 'The searches people typed in Google before finding the website (Search Console): clicks, times shown, click rate and position, for the whole site or ONE page (give its full URL), over 7–90 days. Use it to confirm a keyword before working on it and to see which searches a page already gets.',
                ['type' => 'object', 'properties' => ['project_id' => $project, 'page' => ['type' => 'string', 'description' => 'Full page URL to limit to one page; leave out for the whole site.'], 'days' => ['type' => 'integer', 'description' => '7 to 90 (default 28).'], 'limit' => ['type' => 'integer', 'description' => 'Up to 500 (default 100).']], 'required' => ['project_id']],
                fn (array $in): string => 'Opening Google searches'.(isset($in['page']) ? ' for one page' : ''),
                fn (array $in): string => $this->json($this->seo->get('projects/'.(int) $in['project_id'].'/searches', array_filter(['page' => $in['page'] ?? null, 'days' => $in['days'] ?? 28, 'limit' => min(500, max(1, (int) ($in['limit'] ?? 100)))], fn ($v): bool => $v !== null)))),
            new AgentTool('seo_advice', 'The SEO adviser\'s most recent report for a website, including Google updates that matter.',
                $byProject('advice'), fn (): string => 'Opening the SEO system: the adviser\'s report', $read('advice')),
            new AgentTool('seo_rankings', 'The searches the website tracks weekly (Rankings page): Google\'s monthly searches where Google gives a number, our place in Google and the place before. monthly_volume is null for most Bahrain searches because too few people search them for Google to count; then seen_in_google (times our site was shown for that search in Google in the last 28 days, from Search Console) is the real local demand and a floor for it. Use both to judge how many people search a phrase before choosing a keyword.',
                $byProject('rankings'), fn (): string => 'Opening the SEO system: tracked searches and how often they are searched', $read('rankings')),
            new AgentTool('seo_ai_answers', 'What ChatGPT, Perplexity, Gemini and Claude answered last week to the questions customers ask (AI answers page): for each tool whether it named us or used our website, the competitors it named, the websites it relied on, and a short part of the answer. Use it to see where we are missing from AI answers and which websites to get mentioned on.',
                $byProject('ai-answers'), fn (): string => 'Opening the SEO system: what the AI tools say about us', $read('ai-answers')),
        ];
    }

    /**
     * The crawled pages of a website, filtered here, with full details only for a few:
     * the full list of every page with its outline and schema is far too big for one
     * answer (the IT Manager ran out of room reading it, 2026-12-03).
     *
     * @return array<string, mixed>
     */
    private function pages(int $project, string $problem = '', string $urlContains = ''): array
    {
        $rows = [];
        $after = 0;
        do {
            $page = $this->seo->get('projects/'.$project.'/pages', ['after_id' => $after, 'limit' => 500]);
            array_push($rows, ...($page['data'] ?? []));
            $after = $page['next_after_id'] ?? null;
        } while ($after !== null && count($rows) < self::PAGES_READ);

        $rows = collect($rows);
        $title = fn (array $row): string => mb_strtolower(trim((string) ($row['title'] ?? '')));
        $sameTitle = $rows->filter(fn (array $row): bool => ($row['status_code'] ?? null) === 200 && ! ($row['no_index'] ?? false) && $title($row) !== '')
            ->countBy($title)->filter(fn (int $n): bool => $n > 1);
        $part = mb_strtolower(trim($urlContains));

        $found = $rows->filter(fn (array $row): bool => ($part === '' || str_contains(mb_strtolower(rawurldecode((string) ($row['url'] ?? ''))), $part))
            && match ($problem) {
                'no_title' => ($row['status_code'] ?? null) === 200 && $title($row) === '',
                'same_title' => ($row['status_code'] ?? null) === 200 && ! ($row['no_index'] ?? false) && $sameTitle->has($title($row)),
                'no_description' => ($row['status_code'] ?? null) === 200 && trim((string) ($row['description'] ?? '')) === '',
                'no_index' => (bool) ($row['no_index'] ?? false),
                'not_working' => ! in_array($row['status_code'] ?? null, [200, 301, 302, 307, 308], true),
                'redirect' => ($row['redirects_to'] ?? null) !== null,
                default => true,
            })->values();

        $crawled = $rows->pluck('crawled_at')->filter()->sort()->values();
        $newest = $crawled->last();
        $daysOld = $newest !== null ? (int) Carbon::parse((string) $newest)->diffInDays(now()) : null;
        $full = ($problem !== '' || $part !== '') && $found->count() <= self::PAGES_FULL;

        return [
            'crawled' => ['oldest' => $crawled->first(), 'newest' => $newest, 'days_old' => $daysOld],
            'warning' => $daysOld !== null && $daysOld > 7 ? "This crawl is {$daysOld} days old: the website may have changed since. Check the live page before changing anything (the IT Manager: wp_titles and wp_read)." : null,
            'pages_read' => $rows->count(),
            'matching' => $found->count(),
            'complete' => $after === null,
            'rows' => $found->take(self::PAGES_SHOWN)->map(fn (array $row): array => $full ? $row : [
                'url' => rawurldecode((string) ($row['url'] ?? '')), 'title' => $row['title'] ?? null, 'status_code' => $row['status_code'] ?? null,
                'no_index' => $row['no_index'] ?? false, 'redirects_to' => $row['redirects_to'] ?? null,
            ])->all(),
            'note' => $full ? null : 'Short rows only: '.$found->count().' pages match'.($found->count() > self::PAGES_SHOWN ? ', the first '.self::PAGES_SHOWN.' are listed' : '').'. Filter with problem or url_contains to get the full details of '.self::PAGES_FULL.' or fewer.',
        ];
    }

    /**
     * Writing into the one project the office may plan (the new website): sections and
     * main pages, and articles on the calendar. Only the IT Manager gets these.
     *
     * @return list<AgentTool>
     */
    public function writing(string $agentTitle = 'Office'): array
    {
        $projects = $this->seo->writeProjects();
        if ($projects === []) {
            return [];
        }
        $note = ' You may write only in project(s) '.implode(', ', $projects).' (see seo_projects for which website each is); give project_id.';
        $pid = ['type' => 'integer', 'description' => 'The SEO project to write in: one of '.implode(', ', $projects).'.'];
        $p = static fn (array $in): ?int => isset($in['project_id']) && is_numeric($in['project_id']) ? (int) $in['project_id'] : null;

        return [
            new AgentTool('seo_add_section', 'Add a section (no parent) or a main page inside a section (give parent_id) to a website\'s structure in the SEO system.'.$note,
                ['type' => 'object', 'properties' => ['project_id' => $pid, 'name' => ['type' => 'string'], 'parent_id' => ['type' => 'integer', 'description' => 'The section this main page belongs to; leave out for a section.']], 'required' => ['name']],
                fn (array $in): string => 'Adding to the website structure: '.mb_substr((string) $in['name'], 0, 60),
                fn (array $in): string => $this->json($this->seo->write('POST', 'sections', array_filter(['name' => $in['name'], 'parent_id' => $in['parent_id'] ?? null], fn ($v): bool => $v !== null), $p($in)))),
            new AgentTool('seo_rename_section', 'Rename a section or main page of a website.'.$note,
                ['type' => 'object', 'properties' => ['project_id' => $pid, 'id' => ['type' => 'integer'], 'name' => ['type' => 'string']], 'required' => ['id', 'name']],
                fn (): string => 'Renaming a section',
                fn (array $in): string => $this->json($this->seo->write('PATCH', 'sections/'.(int) $in['id'], ['name' => $in['name']], $p($in)))),
            new AgentTool('seo_plan_article', 'Plan a piece on a website\'s calendar, by the SEO system\'s rules: kind post (blog post, must give topic_id of its main page), page (service or main page), section or meta; language en or ar; country one of bhr, sau, are, kwt, qat, omn, egy, jor, ind, gbr, usa; a date from today on. Plan months ahead.'.$note,
                ['type' => 'object', 'properties' => [
                    'project_id' => $pid,
                    'kind' => ['type' => 'string', 'enum' => ['post', 'page', 'section', 'meta']],
                    'subject' => ['type' => 'string'], 'keyword' => ['type' => 'string'],
                    'language' => ['type' => 'string', 'enum' => ['en', 'ar']],
                    'country' => ['type' => 'string', 'enum' => ['bhr', 'sau', 'are', 'kwt', 'qat', 'omn', 'egy', 'jor', 'ind', 'gbr', 'usa']],
                    'topic_id' => ['type' => 'integer', 'description' => 'The main page this piece leads to (required for a blog post).'],
                    'facts' => ['type' => 'string', 'description' => 'Facts the writer must use.'],
                    'instructions' => ['type' => 'string', 'description' => 'How it should be written, and which pages it must link to.'],
                    'scheduled_on' => ['type' => 'string', 'description' => 'YYYY-MM-DD.'],
                ], 'required' => ['kind', 'subject', 'language', 'scheduled_on']],
                fn (array $in): string => 'Planning on the calendar: '.mb_substr((string) $in['subject'], 0, 60),
                fn (array $in): string => $this->json($this->seo->write('POST', 'content', array_filter(array_diff_key($in, ['project_id' => 1]), fn ($v): bool => $v !== null && $v !== ''), $p($in)))),
            new AgentTool('seo_task', 'Work on one recommendation from seo_recommendations as a task, by its key. take: you are on it. work: turn a writing recommendation (writes_as is set) into a planned piece on the calendar, with the owner\'s answer in its instructions. note: write on the task what you will do because of the owner\'s answer (text). done: the work is finished; the SEO system then checks the live numbers by itself 14 days later and reopens it if the problem is still there, so only say done when it is really done. reply: ONLY to pass on an answer the owner gave you in this chat to the task\'s question (text = the owner\'s words); never answer for the owner. Never mark done a website task: the office closes it when its website request is finished.'.$note,
                ['type' => 'object', 'properties' => [
                    'project_id' => $pid,
                    'action' => ['type' => 'string', 'enum' => ['take', 'work', 'note', 'done', 'reply']],
                    'key' => ['type' => 'string', 'description' => 'The recommendation\'s key, exactly as seo_recommendations gives it.'],
                    'text' => ['type' => 'string', 'description' => 'For note and reply.'],
                ], 'required' => ['action', 'key']],
                fn (array $in): string => match ($in['action'] ?? '') {
                    'work' => 'Turning a recommendation into planned writing',
                    'note' => 'Writing a note on a task',
                    'done' => 'Marking a task done',
                    'reply' => 'Passing the owner\'s answer to a task',
                    default => 'Taking on a task',
                },
                function (array $in) use ($p, $agentTitle): string {
                    $action = (string) ($in['action'] ?? '');
                    if (! in_array($action, ['take', 'work', 'note', 'done', 'reply'], true)) {
                        return 'Not done: action must be take, work, note, done or reply.';
                    }
                    $by = $action === 'reply' ? 'Owner (via '.$agentTitle.')' : $agentTitle;

                    return $this->json($this->seo->write('POST', 'tasks/'.$action, array_filter(['key' => (string) ($in['key'] ?? ''), 'by' => $by, 'text' => $in['text'] ?? null], fn ($v): bool => $v !== null && $v !== ''), $p($in)));
                }),
            new AgentTool('seo_move_article', 'Move a planned piece of a website to another date (only while it is still planned).'.$note,
                ['type' => 'object', 'properties' => ['project_id' => $pid, 'id' => ['type' => 'integer'], 'scheduled_on' => ['type' => 'string', 'description' => 'YYYY-MM-DD.']], 'required' => ['id', 'scheduled_on']],
                fn (): string => 'Moving a planned piece',
                fn (array $in): string => $this->json($this->seo->write('PATCH', 'content/'.(int) $in['id'], ['scheduled_on' => $in['scheduled_on']], $p($in)))),
        ];
    }

    private function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
