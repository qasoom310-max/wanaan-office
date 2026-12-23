<?php

namespace App\Office\Tools;

use App\Models\Question;
use App\Office\Erp\ErpProblem;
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
        $country = ['type' => 'string', 'enum' => ['bhr', 'sau', 'kwt', 'are', 'qat', 'omn'], 'description' => 'Only people searching from this country: Bahrain, Saudi Arabia, Kuwait, UAE, Qatar or Oman. Leave out for all countries.'];
        $byProject = fn (string $what): array => ['type' => 'object', 'properties' => ['project_id' => $project], 'required' => ['project_id']];
        $read = fn (string $path): \Closure => fn (array $in): string => $this->json($this->seo->get('projects/'.(int) $in['project_id'].'/'.$path));

        return [
            new AgentTool('seo_projects', 'The websites the SEO system works on, with the confirmed business facts to write from. Call this first.',
                ['type' => 'object', 'properties' => new \stdClass],
                fn (): string => 'Opening the SEO system: projects',
                fn (): string => $this->json($this->seo->get('projects'))),
            new AgentTool('seo_campaigns', 'The keywords a website is working to rank for: target position, the route chosen, the plan and how far it has got. Marketing content should support these. proposals lists the keywords the office asked for (seo_propose_keyword) with the owner\'s answer.',
                $byProject('campaigns'), fn (): string => 'Opening the SEO system: keywords and plans', $read('campaigns')),
            new AgentTool('seo_content', 'The writing calendar: every planned, written or published piece, its keyword, section, date, whether it is late, and notes_left: how many facts it still waits for. A piece with notes_left above 0 may not go on the website.',
                $byProject('content'), fn (): string => 'Opening the SEO system: the writing calendar', $read('content')),
            new AgentTool('seo_content_item', 'One written piece in full (title, description, article, image prompt), to turn into posts, captions, pictures or a video script. notes_left lists the facts still missing in it, each written in the text as [CONFIRM: …]: get those facts first, and never send such a piece to the website.',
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
            new AgentTool('seo_google', 'Google\'s own numbers per page for the last 28 days, from the website\'s Search Console and Analytics: clicks, times shown, average position, visits from Google search, key events and the "interest" event (e.g. WhatsApp clicks). Busiest pages first. With a country: only what people there saw and clicked in Google, without the visits and events, which are counted for all countries together. Use it before deciding which page owns a search, before any merge, and for the weekly report.',
                ['type' => 'object', 'properties' => ['project_id' => $project, 'country' => $country, 'limit' => ['type' => 'integer', 'description' => 'How many pages, up to 500 (default 100).']], 'required' => ['project_id']],
                fn (): string => 'Opening Google numbers per page',
                fn (array $in): string => $this->json($this->seo->get('projects/'.(int) $in['project_id'].'/google', ['limit' => min(500, max(1, (int) ($in['limit'] ?? 100))), 'country' => $in['country'] ?? null]))),
            new AgentTool('seo_searches', 'The searches people typed in Google before finding the website (Search Console): clicks, times shown, click rate and position, for the whole site or ONE page (give its full URL), over 7–90 days. With a country you also get that country\'s total, and in unnamed how much of it Google counts without telling the search. Use it to confirm a keyword before working on it and to see which searches a page already gets.',
                ['type' => 'object', 'properties' => ['project_id' => $project, 'country' => $country, 'page' => ['type' => 'string', 'description' => 'Full page URL to limit to one page; leave out for the whole site.'], 'days' => ['type' => 'integer', 'description' => '7 to 90 (default 28).'], 'limit' => ['type' => 'integer', 'description' => 'Up to 500 (default 100).']], 'required' => ['project_id']],
                fn (array $in): string => 'Opening Google searches'.(isset($in['page']) ? ' for one page' : ''),
                fn (array $in): string => $this->json($this->seo->get('projects/'.(int) $in['project_id'].'/searches', array_filter(['page' => $in['page'] ?? null, 'country' => $in['country'] ?? null, 'days' => $in['days'] ?? 28, 'limit' => min(500, max(1, (int) ($in['limit'] ?? 100)))], fn ($v): bool => $v !== null)))),
            new AgentTool('seo_countries', 'How often people in each country saw and clicked the website in Google (Search Console, free): Bahrain, Saudi Arabia, Kuwait, UAE, Qatar, Oman, the others together, and all, for the last 7–90 days, and week by week (Sunday to Saturday, newest first). A week with fewer than 7 days is not complete: Google is about 3 days behind, so never call it a fall. Use it to see where demand grows before you plan pages for a country; then open that country\'s searches with seo_searches.',
                ['type' => 'object', 'properties' => ['project_id' => $project, 'days' => ['type' => 'integer', 'description' => '7 to 90 (default 28).'], 'weeks' => ['type' => 'integer', 'description' => 'Weeks of history, up to 70 (default 12).']], 'required' => ['project_id']],
                fn (): string => 'Opening Google numbers by country',
                fn (array $in): string => $this->json($this->seo->get('projects/'.(int) $in['project_id'].'/countries', ['days' => $in['days'] ?? null, 'weeks' => $in['weeks'] ?? null]))),
            new AgentTool('seo_compare', 'What went up and down in Google (Search Console, free): the last complete days next to as many days just before them, or the same days last year. Without page or search: the whole website, by search or by page. With page (its full address): the searches of that page, so you see which ones it lost. With search (the exact words): the pages of ours that showed for it, so you see when another page of ours took it over. Biggest change first. Read a fall like this: shown less at the same place = fewer people searched (look at last_year for the season); a worse place = we lost ground; same place, shown as often, fewer clicks = our title, or what Google puts around it. unnamed_clicks are clicks Google counts without naming the search: say so when they are most of the change. Use it before you explain any fall, and name both periods.',
                ['type' => 'object', 'properties' => [
                    'project_id' => $project,
                    'by' => ['type' => 'string', 'enum' => ['search', 'page'], 'description' => 'For the whole website: list searches (default) or pages.'],
                    'page' => ['type' => 'string', 'description' => 'Full page address: its searches.'],
                    'search' => ['type' => 'string', 'description' => 'One search, exactly as people type it: our pages that showed for it.'],
                    'country' => $country,
                    'against' => ['type' => 'string', 'enum' => ['before', 'last_year'], 'description' => 'before (default): the days just before. last_year: the same days last year.'],
                    'days' => ['type' => 'integer', 'description' => 'Length of each period, 7 to 90 (default 28).'],
                    'limit' => ['type' => 'integer', 'description' => 'Rows, up to 200 (default 50).'],
                ], 'required' => ['project_id']],
                fn (array $in): string => 'Comparing Google now with '.(($in['against'] ?? '') === 'last_year' ? 'last year' : 'before'),
                fn (array $in): string => $this->json($this->seo->get('projects/'.(int) $in['project_id'].'/changes', [
                    'by' => $in['by'] ?? null, 'page' => $in['page'] ?? null, 'search' => $in['search'] ?? null, 'country' => $in['country'] ?? null, 'against' => $in['against'] ?? null,
                    'days' => $in['days'] ?? null, 'limit' => min(200, max(1, (int) ($in['limit'] ?? 50))),
                ]))),
            new AgentTool('seo_advice', 'The SEO adviser\'s most recent report for a website, including Google updates that matter.',
                $byProject('advice'), fn (): string => 'Opening the SEO system: the adviser\'s report', $read('advice')),
            new AgentTool('seo_rankings', 'The searches the website tracks weekly (Rankings page): Google\'s monthly searches where Google gives a number, our place in Google on a phone and the place before, our page that shows (page) and who is above us (above_us). When position is null, position_note says what that means: "not in top …" was checked and we are not there; "unknown" means Google hid the website of some results, so it is not a drop and not a bad place (take the position from seo_searches then, and say so). Never write that we are "not in the top 100": a check reads only the first results_read results. monthly_volume is null for most Bahrain searches because too few people search them for Google to count; then seen_in_google (times our site was shown for that search in Google in the last 28 days, from Search Console) is the real local demand and a floor for it. Use both to judge how many people search a phrase before choosing a keyword.',
                $byProject('rankings'), fn (): string => 'Opening the SEO system: tracked searches and how often they are searched', $read('rankings')),
            new AgentTool('seo_ai_answers', 'What ChatGPT, Perplexity, Gemini and Claude answered last week to the questions customers ask (AI answers page): for each tool whether it named us or used our website, the competitors it named, the websites it relied on, and a short part of the answer. visits_from_ai_tools: at least how many visits those answers sent us in 28 days, per tool, and the pages they landed on. Use it to see where we are missing from AI answers and which websites to get mentioned on.',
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
            new AgentTool('seo_propose_keyword', 'Ask the owner to work on one keyword with a full plan (routes, tasks, holding the place). It waits on the SEO system\'s Keyword plans page; nothing runs before his yes, and his no comes back with the reason in seo_campaigns. Propose only a money search where a plan can change our place, with the numbers that show it (seo_searches, seo_rankings, seo_countries), and check seo_campaigns first: what already has a plan, waits, or was refused in the last 60 days is not taken. At most two a week. Then name it among the decisions you need from the owner.'.$note,
                ['type' => 'object', 'properties' => [
                    'project_id' => $pid,
                    'keyword' => ['type' => 'string', 'description' => 'Exactly as people type it, in one language.'],
                    'language' => ['type' => 'string', 'enum' => ['en', 'ar']],
                    'country' => ['type' => 'string', 'enum' => ['bhr', 'sau', 'are', 'kwt', 'qat', 'omn', 'egy', 'jor', 'ind', 'gbr', 'usa'], 'description' => 'Where the people search from; leave out for all countries.'],
                    'target_position' => ['type' => 'integer', 'description' => 'The place to reach, 1 to 10 (default 3).'],
                    'page' => ['type' => 'string', 'description' => 'The full address of our page that should rank for it, when there is one.'],
                    'reason' => ['type' => 'string', 'description' => 'For the owner, in simple words: why this search, the numbers with their dates, and what it can bring. Two or three sentences.'],
                ], 'required' => ['keyword', 'language', 'reason']],
                fn (array $in): string => 'Proposing a keyword: '.mb_substr((string) $in['keyword'], 0, 60),
                fn (array $in): string => $this->json($this->seo->write('POST', 'keyword-proposals', array_filter([...array_diff_key($in, ['project_id' => 1]), 'by' => $agentTitle], fn ($v): bool => $v !== null && $v !== ''), $p($in)))),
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

    /**
     * The Marketing Manager's own research (owner, 2026-12-10): add competitors (free) and buy
     * search data from the SEO system's DataForSEO account, within a monthly budget the SEO system
     * holds. Everything is listed on the project's "AI office activity" page there.
     *
     * @return list<AgentTool>
     */
    public function research(): array
    {
        $projects = $this->seo->writeProjects();
        if ($projects === []) {
            return [];
        }
        $note = ' Only in project(s) '.implode(', ', $projects).'; give project_id.';
        $pid = ['type' => 'integer', 'description' => 'The SEO project: one of '.implode(', ', $projects).'.'];
        $p = static fn (array $in): ?int => isset($in['project_id']) && is_numeric($in['project_id']) ? (int) $in['project_id'] : null;
        $paid = ' Paid from a monthly research budget (the answer shows what is left); a lookup or website look bought in the last 7 days comes back free. Search the web for opinions; use this for real numbers, and never make numbers up.';
        $place = [
            'country' => ['type' => 'string', 'enum' => ['BH', 'SA', 'AE', 'KW', 'QA', 'OM', 'GB', 'US', 'IN', 'EG', 'JO'], 'description' => 'Country of the searchers: the six Gulf countries, or GB (United Kingdom), US, IN (India), EG (Egypt), JO (Jordan). Default BH.'],
            'language' => ['type' => 'string', 'enum' => ['en', 'ar'], 'description' => 'Default: ar for Arabic words, else en.'],
        ];

        return [
            new AgentTool('seo_research', 'Before researching: the research budget left this month, the competitors followed (and whether their websites are read), the websites already looked at and the search-idea lists already bought. Free.'.$note,
                ['type' => 'object', 'properties' => ['project_id' => $pid], 'required' => ['project_id']],
                fn (): string => 'Opening the SEO system: research so far',
                fn (array $in): string => $this->json($this->seo->get('projects/'.(int) ($p($in) ?? $projects[0]).'/research'))),
            new AgentTool('seo_add_competitor', 'Add a competitor website to follow. Free: the SEO system reads its website and compares it with ours. At most a few, the ones we really compete with; never our own sites.'.$note,
                ['type' => 'object', 'properties' => [
                    'project_id' => $pid,
                    'name' => ['type' => 'string', 'description' => 'The business name.'],
                    'website' => ['type' => 'string', 'description' => 'Its home page, https://…'],
                    'notes' => ['type' => 'string', 'description' => 'Why it is a competitor.'],
                ], 'required' => ['name', 'website']],
                fn (array $in): string => 'Adding a competitor: '.mb_substr((string) ($in['name'] ?? ''), 0, 60),
                fn (array $in): string => $this->json($this->seo->write('POST', 'competitors', array_filter(['name' => $in['name'] ?? '', 'website' => $in['website'] ?? '', 'notes' => $in['notes'] ?? null], fn ($v): bool => $v !== null && $v !== ''), $p($in)))),
            new AgentTool('seo_keyword_lookup', 'One search in depth: how many people make it each month, the last 12 months, cost per click, difficulty, intent, and Google’s top 10 as seen from that country (each with its text and the price it shows, if any) with the questions people ask. Call once per country and language. About 2 US cents.'.$paid.$note,
                ['type' => 'object', 'properties' => ['project_id' => $pid, 'keyword' => ['type' => 'string'], ...$place], 'required' => ['keyword']],
                fn (array $in): string => 'Researching a search: '.mb_substr((string) ($in['keyword'] ?? ''), 0, 60),
                fn (array $in): string => $this->json($this->seo->write('POST', 'research/keyword', array_filter(['keyword' => $in['keyword'] ?? '', 'country' => $in['country'] ?? null, 'language' => $in['language'] ?? null]), $p($in)))),
            new AgentTool('seo_keyword_ideas', 'New search ideas from 1–20 starting searches, each with monthly volume and cost per click (up to 100, most searched first). About 9 US cents a list, bought new each time (check seo_research for lists already bought).'.$paid.$note,
                ['type' => 'object', 'properties' => ['project_id' => $pid, 'seeds' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Starting searches, up to 10 words each.'], ...$place], 'required' => ['seeds']],
                fn (array $in): string => 'Finding search ideas',
                fn (array $in): string => $this->json($this->seo->write('POST', 'research/ideas', array_filter(['seeds' => array_values((array) ($in['seeds'] ?? [])), 'country' => $in['country'] ?? null, 'language' => $in['language'] ?? null]), $p($in)))),
            new AgentTool('seo_website_keywords', 'The Google searches a website is found for (a competitor\'s or ours): position, monthly volume and the page that shows, most searched first (up to 100). About 11 US cents.'.$paid.$note,
                ['type' => 'object', 'properties' => ['project_id' => $pid, 'website' => ['type' => 'string', 'description' => 'e.g. rival.com'], ...$place], 'required' => ['website']],
                fn (array $in): string => 'Researching a website: '.mb_substr((string) ($in['website'] ?? ''), 0, 60),
                fn (array $in): string => $this->json($this->seo->write('POST', 'research/website', array_filter(['website' => $in['website'] ?? '', 'country' => $in['country'] ?? null, 'language' => $in['language'] ?? null]), $p($in)))),
            new AgentTool('seo_who_links', 'Who links. of ours: the websites that link to us, strongest first, with the page, the words, whether Google counts the link (followed) and what we lost in the last 30 days. of competitors: the websites that link to the competitors we follow and not to us, which is where our next links can come from (already_asked: we wrote to them before). of competitors with one competitor named: that one\'s own list from the monthly look, with what it won and lost, for free. Up to 100 websites. The first two cost about 3 US cents each, bought at most once in 7 days. A figure is not a recommendation: have the website opened before you propose it.'.$paid.$note,
                ['type' => 'object', 'properties' => ['project_id' => $pid, 'of' => ['type' => 'string', 'enum' => ['ours', 'competitors']], 'competitor' => ['type' => 'string', 'description' => 'With of competitors: the name or website of one competitor we follow.']], 'required' => ['of']],
                fn (array $in): string => ($in['of'] ?? '') === 'competitors' ? 'Looking at who links to our competitors' : 'Looking at who links to us',
                fn (array $in): string => $this->json($this->seo->write('POST', 'research/links', array_filter(['of' => $in['of'] ?? 'ours', 'competitor' => $in['competitor'] ?? null]), $p($in)))),
            new AgentTool('seo_track_searches', 'Put up to 5 searches on the weekly Google rank tracking for one country and language (call once per country), e.g. on the day a page about them goes live. They are saved at once; their first check (our position and page) runs in the background within minutes, then every week; read it later with seo_rankings. Every check, now and weekly, is paid from the research budget (about 1-2 US cents a search a week) and pauses when it is used up, so track only searches we really target. You may track at most 20 yourself.'.$note,
                ['type' => 'object', 'properties' => ['project_id' => $pid, 'keywords' => ['type' => 'array', 'items' => ['type' => 'string']], ...$place], 'required' => ['keywords']],
                fn (array $in): string => 'Adding searches to the weekly tracking',
                fn (array $in): string => $this->json($this->seo->write('POST', 'research/track', array_filter(['keywords' => array_values((array) ($in['keywords'] ?? [])), 'country' => $in['country'] ?? null, 'language' => $in['language'] ?? null]), $p($in)))),
            // New facts he fetches himself (owner, 2026-12-23), from the same monthly budget.
            new AgentTool('seo_top_pages', 'What the pages Google ranks for one search cover, read from the pages themselves: how long they are, the subjects their headings share, each page\'s headings and the questions people ask. With page (the address of one of OUR pages, copied from seo_pages) you also get what our page lacks next to them, fix first. Use it before you plan or judge a page for a search. It opens up to ten websites, so the answer can take a minute. About 1 US cent; the same search comes back free for 14 days.'.$paid.$note,
                ['type' => 'object', 'properties' => ['project_id' => $pid, 'keyword' => ['type' => 'string', 'description' => 'The search, as people type it.'], 'page' => ['type' => 'string', 'description' => 'Optional: the address of one of our own pages to compare, e.g. https://… or /airport-pickup/.'], ...$place], 'required' => ['keyword']],
                fn (array $in): string => 'Reading Google\'s top pages for: '.mb_substr((string) ($in['keyword'] ?? ''), 0, 60),
                fn (array $in): string => $this->json($this->seo->write('POST', 'research/top-pages', array_filter(['keyword' => $in['keyword'] ?? '', 'page' => $in['page'] ?? null, 'country' => $in['country'] ?? null, 'language' => $in['language'] ?? null]), $p($in)))),
            new AgentTool('seo_judge_websites', 'Up to 30 websites judged in one run: strength (0 to 1000), how many websites and links point at each, its visits from Google a month and how many searches it shows for. Use it to sort a list of websites before anyone is asked for a link, instead of guessing which are real. Send the whole list in ONE call: a run costs the same for 1 website as for 30 (usually under 40 US cents), and the same list comes back free for 7 days. It does not show spam: for one website you are unsure of, use seo_website_overview.'.$paid.$note,
                ['type' => 'object', 'properties' => ['project_id' => $pid, 'websites' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => '1 to 30 websites, e.g. example.com.'], ...$place], 'required' => ['websites']],
                fn (array $in): string => 'Judging '.count((array) ($in['websites'] ?? [])).' websites',
                fn (array $in): string => $this->json($this->seo->write('POST', 'research/websites', array_filter(['websites' => array_values((array) ($in['websites'] ?? [])), 'country' => $in['country'] ?? null, 'language' => $in['language'] ?? null]), $p($in)))),
            new AgentTool('seo_website_overview', 'One website in depth (ours, a competitor\'s or one that could link to us): how many searches it shows for, how many of them in the top 3, 10 and 20, its visits from Google a month, and its links: strength, linking websites, spam score (0 to 100) and since when it is known. About 3 US cents; the same website comes back free for a day.'.$paid.$note,
                ['type' => 'object', 'properties' => ['project_id' => $pid, 'website' => ['type' => 'string', 'description' => 'e.g. example.com'], ...$place], 'required' => ['website']],
                fn (array $in): string => 'Looking at a website in depth: '.mb_substr((string) ($in['website'] ?? ''), 0, 60),
                fn (array $in): string => $this->json($this->seo->write('POST', 'research/website-overview', array_filter(['website' => $in['website'] ?? '', 'country' => $in['country'] ?? null, 'language' => $in['language'] ?? null]), $p($in)))),
            new AgentTool('seo_mentions', 'The web pages that write our name, one per website, with what they say. A page that names us and does not link to us is the easiest link to ask for. Whether each page links to us is filled in a few minutes after the first look. Leave name out for the website\'s own name. About 3 US cents; the same name comes back free for 7 days.'.$paid.$note,
                ['type' => 'object', 'properties' => ['project_id' => $pid, 'name' => ['type' => 'string', 'description' => 'Optional: another way our name is written, at least 3 letters.']]],
                fn (): string => 'Looking for pages that write our name',
                fn (array $in): string => $this->json($this->seo->write('POST', 'research/mentions', array_filter(['name' => $in['name'] ?? null]), $p($in)))),
            new AgentTool('seo_competitor_links_now', 'Read who links to our competitors NOW, when seo_who_links says a competitor was "not looked at yet" or its list is old. The SEO system does this by itself only on the first night of each month, so a competitor added since then has no list until you call this. Leave competitor out for every competitor not looked at in the last 7 days, or name one. About 6 US cents a competitor, from the research budget. Afterwards seo_who_links (of competitors, competitor named) gives that one\'s list, and seo_page at the path backlinks/competitors shows the websites that link to several competitors and not to us. Never ask a person to run this for you.'.$note,
                ['type' => 'object', 'properties' => ['project_id' => $pid, 'competitor' => ['type' => 'string', 'description' => 'Optional: the name or website of one competitor we follow.']]],
                fn (): string => 'Reading who links to our competitors',
                fn (array $in): string => $this->json($this->seo->write('POST', 'research/competitor-links', array_filter(['competitor' => $in['competitor'] ?? null]), $p($in)))),
            new AgentTool('seo_read_again', 'Have the SEO system look at our own website again now, when you need fresh facts and not the last reading. what website: read every page again (after changes went live; at most once every 6 hours, it takes some minutes, then seo_pages and the checks are new). what speed: measure the speed of the home page and main pages again (a few minutes; read it with seo_page at the path "advice"). Free. It starts the work and answers at once: the result is NOT in this answer, read it later.'.$note,
                ['type' => 'object', 'properties' => ['project_id' => $pid, 'what' => ['type' => 'string', 'enum' => ['website', 'speed']]], 'required' => ['what']],
                fn (array $in): string => ($in['what'] ?? '') === 'speed' ? 'Measuring the website\'s speed again' : 'Reading our website again',
                fn (array $in): string => $this->json($this->seo->write('POST', 'research/again', ['what' => $in['what'] ?? ''], $p($in)))),
        ];
    }

    /**
     * Ask the owner to open a new project in the SEO system (one tap on the Questions
     * page). Agents never open one themselves: each new project reads a whole website,
     * which costs money, and a project for the wrong site would be noise.
     */
    public function requestingProject(string $agent): AgentTool
    {
        return new AgentTool('seo_request_project', 'Ask the owner to open a new project in the SEO system for a website the company owns or is building, when your work needs it and seo_projects has none for it. The owner approves with one tap on the Questions page; then the project is opened, starts reading the website, and you may plan in it. Never for a competitor\'s website or a website we do not run.',
            ['type' => 'object', 'properties' => [
                'name' => ['type' => 'string', 'description' => 'The project name, e.g. the brand.'],
                'website' => ['type' => 'string', 'description' => 'The website address, starting with https://.'],
                'why' => ['type' => 'string', 'description' => 'What it is for, in one sentence.'],
            ], 'required' => ['name', 'website', 'why']],
            fn (array $in): string => 'Asking you to open an SEO project for '.mb_substr((string) ($in['website'] ?? ''), 0, 60),
            function (array $in) use ($agent): string {
                $name = trim((string) ($in['name'] ?? ''));
                $website = trim((string) ($in['website'] ?? ''));
                $why = trim((string) ($in['why'] ?? ''));
                $host = SeoClient::host($website);
                if ($name === '' || $why === '' || $host === null || ! preg_match('#^https?://#i', $website) || mb_strlen($website) > 255 || mb_strlen($name) > 255) {
                    return 'Not asked: give a name, a full website address starting with https:// and why.';
                }
                // The owner reads the host, so an address that hides another site (user@host) is refused.
                if (parse_url($website, PHP_URL_USER) !== null || parse_url($website, PHP_URL_PASS) !== null) {
                    return 'Not asked: give the plain website address (no name or "@" before the site).';
                }
                if (Question::where('agent', $agent)->whereNull('answered_at')->where('action', Question::OPEN_SEO_PROJECT)->count() >= Question::OPEN_PER_AGENT) {
                    return 'Not asked: you already have '.Question::OPEN_PER_AGENT.' project requests waiting for the owner.';
                }
                $website = 'https://'.$host;

                try {
                    foreach ($this->seo->get('projects')['data'] ?? [] as $project) {
                        if (is_array($project) && is_string($project['website'] ?? null) && SeoClient::host($project['website']) === $host) {
                            return 'Not asked: the SEO system already has it, project '.$project['id'].' ('.$project['name'].'). Use that one.';
                        }
                    }
                } catch (ErpProblem $problem) {
                    return 'Not asked: '.$problem->getMessage().'.';
                }

                foreach (Question::where('action', Question::OPEN_SEO_PROJECT)->whereNull('answered_at')->get() as $open) {
                    if (SeoClient::host((string) ($open->action_data['website'] ?? '')) === $host) {
                        return 'Not asked: it already waits for the owner on the Questions page.';
                    }
                }

                Question::create([
                    'agent' => $agent,
                    'question' => 'Open a new project in the SEO system for '.$host.' ("'.mb_substr($name, 0, 80).'")?',
                    'why' => mb_substr($why, 0, 500),
                    'action' => Question::OPEN_SEO_PROJECT,
                    'action_data' => ['name' => mb_substr($name, 0, 255), 'website' => $website],
                ]);

                return 'Asked: it waits for the owner\'s Yes on the Questions page. Do not plan in it before it appears in seo_projects.';
            });
    }

    /**
     * Every screen of the SEO system, as a person sees it, for the Marketing Manager (owner,
     * 2026-12-23: full access). The other tools hand over chosen facts; this one opens whichever
     * page holds the fact. It only reads: the SEO system makes the page behind its read-only door.
     */
    public function everyPage(): AgentTool
    {
        return new AgentTool('seo_page', 'Any page of the SEO system for a website, as a person sees it there: Backlinks and its harmful-links list, Rankings, Competitors, Keyword gap, Organic research, Website overview, Link opportunities and outreach, Local & maps, Share of voice, Page boosts, the Monthly report, Checks and speed, and every page behind them. Leave path out for the list of screens. With a path you get that page as text: "[open: …]" after a line is the path of the page behind it, and a "[filters …]" line says what the page can be narrowed by (add them to the path, e.g. search?days=7&country=bhr). A long page comes in pieces: the first line says where the next piece starts, call again with that offset. Free; it reads and changes nothing. When another seo_ tool has the fact, use that one: it is shorter. Before you say the SEO system does not show something, look for it here.',
            ['type' => 'object', 'properties' => [
                'project_id' => ['type' => 'integer', 'description' => 'The project (website) id, from seo_projects.'],
                'path' => ['type' => 'string', 'description' => 'The page: a path from the list of screens or from an "[open: …]" note, filters included. Examples: backlinks, backlinks/audit, rankings/12, search?days=90. Leave out for the list of screens.'],
                'offset' => ['type' => 'integer', 'description' => 'For the next piece of a long page: the offset the piece before named.'],
            ], 'required' => ['project_id']],
            fn (array $in): string => filled($in['path'] ?? null) ? 'Opening the SEO system: the page '.mb_substr((string) strtok((string) $in['path'], '?'), 0, 60) : 'Opening the SEO system: the list of screens',
            fn (array $in): string => $this->page((int) $in['project_id'], trim((string) ($in['path'] ?? '')), max(0, (int) ($in['offset'] ?? 0))));
    }

    /** The list of screens, or one page as text with a first line that says how much of it this is. */
    private function page(int $project, string $path, int $offset): string
    {
        if ($path === '') {
            $lines = [];
            foreach ((array) ($this->seo->get("projects/{$project}/screens")['data'] ?? []) as $screen) {
                $lines[(string) $screen['area']][] = '- '.$screen['screen'].': '.$screen['path'];
            }

            return 'The screens of this website in the SEO system. Open one with its path.'
                .implode('', array_map(fn (string $area, array $screens): string => "\n\n".$area."\n".implode("\n", $screens), array_keys($lines), $lines));
        }

        $answer = $this->seo->ask("projects/{$project}/screen", ['path' => $path, 'offset' => $offset]);
        if (isset($answer['refused'])) {
            return 'Not opened: '.$answer['refused'];
        }

        $page = (array) ($answer['data'] ?? []);
        $text = (string) ($page['text'] ?? '');
        $from = (int) ($page['offset'] ?? 0);
        $next = $page['next_offset'] ?? null;

        return ($page['title'] ?? 'Page').' (path: '.($page['path'] ?? $path).'). '
            .($from === 0 && $next === null ? 'The whole page.' : 'Characters '.$from.' to '.($next ?? (int) ($page['characters'] ?? 0)).' of '.(int) ($page['characters'] ?? 0).'. '.($next === null ? 'This is the end of the page.' : 'More follows: call again with offset '.$next.'.'))
            ."\n\n".$text;
    }

    private function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
