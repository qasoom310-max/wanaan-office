<?php

namespace App\Office\Tools;

use App\Models\WebChange;
use App\Models\WebJob;
use App\Models\WebPage;
use App\Office\Team;
use App\Office\Website\PageShot;
use App\Office\Website\WebsiteProblem;
use App\Office\Website\WebsiteWork;
use App\Office\Website\WordPressClient;
use Closure;
use Illuminate\Support\Arr;

/**
 * The office's website (office.company.website) as tools. The IT Manager reads it anywhere, and changes
 * it only while working on a website request, so every change belongs to a request
 * and shows on the Website work page. Everyone may ask for website work.
 */
class WebsiteTools
{
    /** Open requests one agent may have at once. */
    public const OPEN_PER_AGENT = 5;

    /** Managers plan two weeks of website work at once (the Marketing Manager), so they get more. */
    public const OPEN_PER_MANAGER = 10;

    /** The kinds of item the website plugin works with (rbfw_item: the rental car pages). */
    private const TYPES = ['page', 'post', 'product', 'rbfw_item'];

    /** Rows wp_titles lists in one answer; it says how many more there are. */
    private const TITLES_SHOWN = 150;

    /** The most text one page read returns, so a long page does not flood the answer: a longer one comes in parts. */
    private const READ_LIMIT = 30000;

    /** How much of a part is repeated in the next one, so a sentence on the border can be read and copied whole. */
    private const READ_OVERLAP = 1000;

    /** The website plugin before 1.3.0 cut every text at this many characters without saying so. */
    private const OLD_PLUGIN_CUT = 3000;

    /** A note the writer left for the owner in place of a fact: "[CONFIRM: daily price]". */
    private const NOTE = '/\[CONFIRM\b[^\]]*\]/iu';

    public function __construct(private WordPressClient $wp, private WebsiteWork $work, private Team $team, private PageShot $shots) {}

    /** @return list<AgentTool> */
    public function reading(): array
    {
        return [
            new AgentTool('wp_find', 'Find pages, blog posts, products and rental car pages (type rbfw_item, the /rent/ pages) on '.config('office.company.website').' by words, by id or by their address. Gives id, type, title, status, language, address, and whether it is the home page or built with Elementor.',
                ['type' => 'object', 'properties' => [
                    'q' => ['type' => 'string', 'description' => 'Words, an id, or a full address (https://…).'],
                    'type' => ['type' => 'string', 'enum' => self::TYPES, 'description' => 'Only this kind; leave out for all.'],
                ], 'required' => ['q']],
                fn (array $in): string => 'Searching the website',
                fn (array $in): string => $this->safely(fn (): array => $this->wp->get('find', array_filter(['q' => (string) ($in['q'] ?? ''), 'type' => $in['type'] ?? null])))),
            new AgentTool('wp_read', 'Read one page, post or product: its texts as they are stored (copy from here exactly when you change text), its Google title and description (Rank Math), its translations (other language versions) and, for a product, its price. A long page comes in parts: the answer says how many, and you have read the page only when you have read them all.',
                ['type' => 'object', 'properties' => [
                    'id' => ['type' => 'integer'],
                    'part' => ['type' => 'integer', 'description' => 'Which part of a long page; leave out for the first.'],
                ], 'required' => ['id']],
                fn (array $in): string => 'Reading a page of the website',
                fn (array $in): string => $this->part($this->safely(fn (): array => $this->sayWhatIsCut($this->wp->get('item/'.(int) ($in['id'] ?? 0)))), (int) ($in['part'] ?? 1))),
            new AgentTool('wp_look', 'See a page of '.config('office.company.website').' as a visitor sees it: a picture of the whole page taken in a real browser (Google), on a phone or a computer. If the page already has a current written note, you get the note instead (pictures are costly); ask fresh to see it anyway. Takes about half a minute.',
                ['type' => 'object', 'properties' => [
                    'url' => ['type' => 'string', 'description' => 'The full address of the page (https://…), from wp_find or wp_read.'],
                    'device' => ['type' => 'string', 'enum' => ['mobile', 'desktop'], 'description' => 'Phone (most visitors) or computer. Default phone.'],
                    'fresh' => ['type' => 'boolean', 'description' => 'True to take a new picture even when a current note exists (after someone says the page looks wrong).'],
                    'part' => ['type' => 'string', 'enum' => ['top', 'bottom'], 'description' => 'A long page is shown in parts: top (default) or bottom. Looking at the other part of a page you saw in the last hour reuses that picture.'],
                ], 'required' => ['url']],
                fn (array $in): string => 'Looking at a page of the website',
                function (array $in): string|array {
                    $url = trim((string) ($in['url'] ?? ''));
                    if (! $this->onTheSite($url)) {
                        return 'Not looked: give a full https address on the website itself.';
                    }
                    $desktop = ($in['device'] ?? '') === 'desktop';
                    $part = ($in['part'] ?? '') === 'bottom' ? 'bottom' : 'top';
                    $label = 'The page '.$url.' on a '.($desktop ? 'computer' : 'phone');
                    $page = WebPage::where('url', WebPage::key($url))->first();
                    if (! $desktop && ! ($in['fresh'] ?? false) && $part === 'top' && $page?->noteIsCurrent()) {
                        return 'Already noted, no picture needed: '.$this->json($page->forAgent()).' Use fresh: true only if you must see it again.';
                    }
                    // The other part of a page just pictured: the same picture, no second trip to Google.
                    if (! $desktop && ! ($in['fresh'] ?? false) && $page?->shot !== null && $page->shot_at?->greaterThan(now()->subHour())
                        && ($page->changed_at === null || $page->shot_at->greaterThanOrEqualTo($page->changed_at))) {
                        return $this->shots->forAgent($page->shot, $label.' (picture from '.$page->shot_at->diffForHumans().')', $part);
                    }
                    try {
                        $path = $this->shots->take($url, $desktop ? 'desktop' : 'mobile', 'web-shots/pages');
                    } catch (WebsiteProblem $problem) {
                        return 'Could not look: '.$problem->getMessage().'.';
                    }
                    if (! $desktop) {
                        $this->shots->keepForPage($url, $path);
                    }

                    return [
                        ...$this->shots->forAgent($path, $label.' now', $part),
                        ['type' => 'text', 'text' => 'Now write what a visitor sees here with wp_note_page, so the whole team can read it without another picture.'],
                    ];
                }),
            new AgentTool('wp_note_page', 'Write down what a visitor sees on a page you just looked at (or just changed), for the whole team: the main heading, the offers and prices shown, the buttons and phone numbers, the language, the photos, and anything wrong or missing. Plain words, 5–15 lines. The other agents read this instead of a picture.',
                ['type' => 'object', 'properties' => [
                    'url' => ['type' => 'string'],
                    'note' => ['type' => 'string'],
                ], 'required' => ['url', 'note']],
                fn (): string => 'Noting what a page shows',
                function (array $in): string {
                    $url = trim((string) ($in['url'] ?? ''));
                    $note = trim((string) ($in['note'] ?? ''));
                    if (! $this->onTheSite($url) || $note === '') {
                        return 'Not noted: give the page address on the website and the note.';
                    }
                    $page = WebPage::at($url);
                    if ($page->shot_at === null || $page->shot_at->lessThan(now()->subDay())) {
                        return 'Not noted: look at the page first (wp_look), so the note is about what is really there now.';
                    }
                    $page->fill(['description' => mb_substr($note, 0, 3000), 'described_at' => now()])->save();

                    return 'Noted. Every agent can read it with office_website_page.';
                }),
            new AgentTool('wp_titles', 'The Google title (Rank Math) of every published page, post, product and rental car on '.config('office.company.website').' as it is NOW, one short row each: id, type, name, address, language, the title set for Google (empty = none set, Google gets "Name - '.config('office.company.name').'"), whether it has a description, whether it is hidden from Google. Use it instead of the SEO system\'s page list to find pages to fix, because that list can be weeks old. Narrow it with problem, type, lang or url_contains.',
                ['type' => 'object', 'properties' => [
                    'problem' => ['type' => 'string', 'enum' => ['no_title', 'same_title', 'no_description', 'hidden', 'shown'], 'description' => 'no_title: no Google title set; same_title: the same Google title as another page; no_description; hidden: hidden from Google (noindex); shown: not hidden.'],
                    'type' => ['type' => 'string', 'enum' => self::TYPES],
                    'lang' => ['type' => 'string', 'description' => 'en or ar.'],
                    'url_contains' => ['type' => 'string', 'description' => 'A part of the address, e.g. /rent/ or /ar/.'],
                ]],
                fn (): string => 'Reading the Google titles of the whole website',
                fn (array $in): string => $this->safely(fn (): array => $this->titles($in))),
        ];
    }

    /**
     * The live titles list from the website, filtered here so the answer stays short.
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    private function titles(array $in): array
    {
        $rows = [];
        $offset = 0;
        for ($pages = 0; $offset !== null && $pages < 10; $pages++) {
            $answer = $this->wp->get('titles', array_filter(['offset' => $offset, 'limit' => 200, 'type' => $in['type'] ?? null], fn ($v): bool => $v !== null));
            array_push($rows, ...(array) ($answer['rows'] ?? []));
            $offset = isset($answer['next_offset']) ? (int) $answer['next_offset'] : null;
        }

        $sameTitle = collect($rows)->filter(fn (array $row): bool => ($row['seo_title'] ?? '') !== '' && ! ($row['noindex'] ?? false))
            ->countBy(fn (array $row): string => mb_strtolower(trim((string) $row['seo_title'])))->filter(fn (int $n): bool => $n > 1);
        $problem = (string) ($in['problem'] ?? '');
        $lang = (string) ($in['lang'] ?? '');
        $part = mb_strtolower(trim((string) ($in['url_contains'] ?? '')));

        $found = collect($rows)->filter(function (array $row) use ($problem, $lang, $part, $sameTitle): bool {
            $title = trim((string) ($row['seo_title'] ?? ''));

            return ($lang === '' || ($row['lang'] ?? null) === $lang)
                && ($part === '' || str_contains(mb_strtolower(rawurldecode((string) ($row['link'] ?? ''))), $part))
                && match ($problem) {
                    'no_title' => $title === '',
                    'same_title' => $title !== '' && $sameTitle->has(mb_strtolower($title)),
                    'no_description' => ! ($row['has_description'] ?? false),
                    'hidden' => (bool) ($row['noindex'] ?? false),
                    'shown' => ! ($row['noindex'] ?? false),
                    default => true,
                };
        })->values();

        return [
            'read_live_from_the_website' => true,
            'pages_on_the_website' => count($rows),
            'matching' => $found->count(),
            'rows' => $found->take(self::TITLES_SHOWN)->map(fn (array $row): array => [
                'id' => $row['id'] ?? null, 'type' => $row['type'] ?? null, 'name' => $row['name'] ?? null,
                'link' => rawurldecode((string) ($row['link'] ?? '')), 'lang' => $row['lang'] ?? null,
                'google_title' => $row['seo_title'] ?? '', 'has_description' => $row['has_description'] ?? false, 'hidden' => $row['noindex'] ?? false,
            ])->all(),
            'more' => max(0, $found->count() - self::TITLES_SHOWN) > 0 ? ($found->count() - self::TITLES_SHOWN).' more; narrow it with type, lang or url_contains' : null,
        ];
    }

    /**
     * Changing the website, for the IT Manager working on one request.
     *
     * @return list<AgentTool>
     */
    public function changing(WebJob $job): array
    {
        $askFirst = ['type' => 'boolean', 'description' => 'True to have Mohmd or the owner check it before it goes live, when you are not sure.'];

        return [
            new AgentTool('wp_change_text', 'Replace one exact piece of text on a page, post or product (Elementor pages too). Copy "old" exactly from wp_read; it must appear only once on that page, so give a longer piece if needed. Each language is its own page: change the other language with its own id. Home page and products wait for a person\'s check; other pages go live at once.',
                ['type' => 'object', 'properties' => [
                    'id' => ['type' => 'integer'],
                    'old' => ['type' => 'string', 'description' => 'The exact text now on the page.'],
                    'new' => ['type' => 'string', 'description' => 'The text to put instead (simple HTML allowed where the old text had it). Never empty: to take something out, copy it with the words before and after it into "old", and give those words without it here.'],
                    'ask_first' => $askFirst,
                ], 'required' => ['id', 'old', 'new']],
                fn (): string => 'Changing text on the website',
                fn (array $in): string|array => $this->change($job, 'text', (int) ($in['id'] ?? 0), fn (array $item): array => [
                    ['old' => (string) ($in['old'] ?? '')], ['old' => (string) ($in['old'] ?? ''), 'new' => (string) ($in['new'] ?? '')],
                ], (bool) ($in['ask_first'] ?? false), function (array $item) use ($in): ?string {
                    $old = (string) ($in['old'] ?? '');
                    $new = (string) ($in['new'] ?? '');
                    if ($old === '' || $old === $new) {
                        return 'Give the exact old text and a different new text.';
                    }
                    // An empty text cannot be found again to put it back, and the plugin before 1.3.0 breaks on it.
                    if (trim($new) === '') {
                        return 'the new text is empty, so the change could not be put back later. To take something out, copy it with the words before AND after it into "old", and give the same words without it as "new". For a whole paragraph, start "old" at the end of the paragraph before it.';
                    }
                    // The website checks the text is there exactly once, without changing anything.
                    try {
                        $this->wp->post('item/'.(int) $item['id'].'/text', ['old' => $old, 'new' => $new, 'check_only' => true]);
                    } catch (WebsiteProblem $problem) {
                        return $problem->getMessage();
                    }

                    return null;
                })),
            new AgentTool('wp_set_seo', 'Set the Google title, description and focus keyword (Rank Math) of a page, post, product or rental car, or hide it from Google (noindex true) or show it again (noindex false). Give only what changes; an empty text removes it. Follow the SEO system\'s keywords for that page. Hiding or showing, the home page, products and rental cars wait for a check. Hiding never deletes or redirects the page.',
                ['type' => 'object', 'properties' => [
                    'id' => ['type' => 'integer'],
                    'title' => ['type' => 'string', 'description' => 'About 50–60 characters.'],
                    'description' => ['type' => 'string', 'description' => 'About 140–160 characters.'],
                    'focus' => ['type' => 'string', 'description' => 'The main keyword.'],
                    'noindex' => ['type' => 'boolean', 'description' => 'True: hide the page from Google. False: show it in Google again. Leave out to keep as it is.'],
                    'ask_first' => $askFirst,
                ], 'required' => ['id']],
                fn (array $in): string => array_key_exists('noindex', $in) ? ($in['noindex'] ? 'Asking to hide a page from Google' : 'Asking to show a page in Google again') : 'Setting a Google title and description',
                fn (array $in): string|array => $this->change($job, 'seo', (int) ($in['id'] ?? 0), function (array $item) use ($in): array {
                    $after = array_map('strval', array_intersect_key($in, array_flip(['title', 'description', 'focus'])));
                    // Hiding a page that is already hidden (or showing a shown one) is no change.
                    if (array_key_exists('noindex', $in) && (bool) (($item['seo'] ?? [])['noindex'] ?? false) !== (bool) $in['noindex']) {
                        $after['noindex'] = (bool) $in['noindex'];
                    }
                    $before = array_intersect_key((array) ($item['seo'] ?? []), $after);

                    return [$before, $after];
                }, (bool) ($in['ask_first'] ?? false), function (array $item) use ($in): ?string {
                    if (array_intersect_key($in, array_flip(['title', 'description', 'focus', 'noindex'])) === []) {
                        return 'Give a title, description, focus keyword or noindex.';
                    }
                    if (array_key_exists('noindex', $in) && ! array_key_exists('noindex', (array) ($item['seo'] ?? []))) {
                        return 'the Wanaan Office IT plugin on the website is too old to hide pages from Google. Ask the owner to install its newest version ('.WordPressClient::PLUGIN_VERSION.'), or say so in website_finish.';
                    }
                    if (array_key_exists('noindex', $in) && (bool) (($item['seo'] ?? [])['noindex'] ?? false) === (bool) $in['noindex']
                        && array_intersect_key($in, array_flip(['title', 'description', 'focus'])) === []) {
                        return 'it is already '.($in['noindex'] ? 'hidden from' : 'shown in').' Google.';
                    }

                    return null;
                })),
            new AgentTool('wp_new_draft', 'Write a new blog post as a DRAFT (never public by itself). To publish it later use wp_publish, which waits for a person. Use the Marketing Manager\'s or Content Writer\'s text; give its language (en or ar).',
                ['type' => 'object', 'properties' => [
                    'title' => ['type' => 'string'],
                    'content' => ['type' => 'string', 'description' => 'The post in simple HTML: <h2>, <p>, <ul>, <a>.'],
                    'excerpt' => ['type' => 'string'],
                    'lang' => ['type' => 'string', 'enum' => ['en', 'ar']],
                ], 'required' => ['title', 'content']],
                fn (): string => 'Writing a blog draft on the website',
                function (array $in) use ($job): string {
                    if (($stop = $this->stopped($job)) !== null) {
                        return $stop;
                    }
                    if ($this->work->draftsToday() >= WebsiteWork::DRAFTS_PER_DAY) {
                        return 'Not done: '.WebsiteWork::DRAFTS_PER_DAY.' blog drafts were already written in the last 24 hours. Finish the request and say so.';
                    }
                    $after = array_map('strval', array_intersect_key($in, array_flip(['title', 'content', 'excerpt', 'lang'])));
                    if (($note = $this->noteIn($after)) !== null) {
                        return $note;
                    }
                    $change = $this->work->propose($job, 'draft', ['title' => $after['title'] ?? '', 'type' => 'post'], null, $after);

                    return $this->outcome($change);
                }),
            new AgentTool('wp_publish', 'Publish a page or post, or take it back to draft. Always waits for Mohmd or the owner to approve.',
                ['type' => 'object', 'properties' => [
                    'id' => ['type' => 'integer'],
                    'status' => ['type' => 'string', 'enum' => ['publish', 'draft']],
                ], 'required' => ['id', 'status']],
                fn (): string => 'Asking to publish on the website',
                fn (array $in): string => $this->change($job, 'status', (int) ($in['id'] ?? 0),
                    fn (array $item): array => [['status' => (string) ($item['status'] ?? 'draft')], ['status' => (string) ($in['status'] ?? '')]])),
            new AgentTool('wp_set_price', 'Change a simple product\'s normal or sale price. Always waits for Mohmd or the owner. Only when the request says the new price; never decide a price yourself.',
                ['type' => 'object', 'properties' => [
                    'id' => ['type' => 'integer'],
                    'regular_price' => ['type' => 'string'],
                    'sale_price' => ['type' => 'string', 'description' => 'Empty text removes the sale price.'],
                ], 'required' => ['id']],
                fn (): string => 'Asking to change a price',
                fn (array $in): string => $this->change($job, 'price', (int) ($in['id'] ?? 0), function (array $item) use ($in): array {
                    $after = array_map('strval', array_intersect_key($in, array_flip(['regular_price', 'sale_price'])));

                    return [array_intersect_key((array) ($item['product'] ?? []), $after), $after];
                }, false, fn (array $item): ?string => ($item['type'] ?? '') !== 'product' ? 'That is not a product.' : null)),
            new AgentTool('wp_put_back', 'Put back one of your own live changes on this request, when its "after" picture or the page shows it came out wrong (broken layout, wrong place, wrong language). Then fix it properly or finish saying what went wrong.',
                ['type' => 'object', 'properties' => [
                    'change' => ['type' => 'integer', 'description' => 'The change number from the answer of the tool that made it.'],
                    'why' => ['type' => 'string'],
                ], 'required' => ['change', 'why']],
                fn (): string => 'Putting a website change back',
                function (array $in) use ($job): string {
                    $change = $job->changes()->whereKey((int) ($in['change'] ?? 0))->first();
                    if ($change === null || ! $change->canUndo()) {
                        return 'Not put back: that is not a live change of this request.';
                    }
                    if (! $this->work->undo($change)) {
                        return 'Not put back: '.($change->fresh()->error ?? 'the website refused it').' Tell the owner with website_to_owner if the page is broken.';
                    }
                    $change->update(['reject_reason' => mb_substr('The IT Manager put it back: '.trim((string) ($in['why'] ?? '')), 0, 2000)]);

                    return 'Put back: the page is as it was before this change.';
                }),
            new AgentTool('website_refuse', 'Refuse this request because it does not make sense as asked: it would hurt the site, contradict the SEO system or a fact, is unclear, or is not website work. Give a clear reason and what would work instead; the one who asked then changes it or drops it. Do not refuse just because it is work.',
                ['type' => 'object', 'properties' => ['reason' => ['type' => 'string', 'description' => 'Why, and what would make it acceptable.']], 'required' => ['reason']],
                fn (): string => 'Refusing the request with a reason',
                function (array $in) use ($job): string {
                    $job->refresh();
                    $reason = mb_substr(trim((string) ($in['reason'] ?? '')), 0, 2000);
                    if ($job->status !== 'new') {
                        return 'Not refused: this request is no longer with you ('.(WebJob::STATUSES[$job->status] ?? $job->status).').';
                    }
                    if ($reason === '') {
                        return 'Not refused: give the reason.';
                    }
                    if ($job->changes()->where('status', 'applied')->exists()) {
                        return 'Not refused: you already changed the website for it. Finish it with website_finish and say what you left out and why.';
                    }
                    $refusals = $job->refusals + 1;
                    $toOwner = $refusals >= WebJob::MAX_REFUSALS;
                    $this->work->cancelWaiting($job, 'The IT Manager refused the request.');
                    $job->update(['status' => $toOwner ? 'owner' : 'refused', 'it_reason' => $reason, 'refusals' => $refusals, 'owner_note' => null]);
                    if ($toOwner) {
                        return 'Refused '.$refusals.' times: it now goes to the owner, who decides.';
                    }
                    $this->work->toRequester($job, "The IT Manager refused this request.\n\nWhy: {$reason}\n\n"
                        .'Rethink it. If a changed request would make sense, change it with office_change_website_request. If you agree it is not needed, drop it with office_drop_website_request.');

                    return 'Refused. The one who asked has your reason and will change it or drop it.';
                }),
            new AgentTool('website_finish', 'Finish this request: say in a few lines what you changed (or why nothing needed changing). Changes waiting for a check keep the request open until a person decides.',
                ['type' => 'object', 'properties' => ['summary' => ['type' => 'string']], 'required' => ['summary']],
                fn (): string => 'Finishing the website request',
                function (array $in) use ($job): string {
                    $job->refresh();
                    if ($job->status !== 'new') {
                        return 'This request is no longer with you ('.(WebJob::STATUSES[$job->status] ?? $job->status).').';
                    }
                    $waiting = $job->changes()->where('status', 'waiting')->count();
                    $failed = $job->changes()->whereIn('status', ['failed', 'unknown'])->count();
                    if ($failed > 0 && trim((string) ($in['summary'] ?? '')) !== '' && ! str_contains(mb_strtolower((string) $in['summary']), 'fail')) {
                        $in['summary'] .= "\n({$failed} change(s) could not be made.)";
                    }
                    $job->update(['result' => mb_substr(trim((string) ($in['summary'] ?? '')), 0, 3000), 'status' => $waiting > 0 ? 'waiting' : 'done', 'finished_at' => $waiting > 0 ? null : now()]);
                    if ($waiting === 0) {
                        $this->work->closeSeoTask($job);
                    }

                    return $waiting > 0 ? "Finished; {$waiting} change(s) wait for Mohmd or the owner." : 'Finished and marked done.';
                }),
            new AgentTool('website_to_mohmd', 'Hand this request to Mohmd, the person who builds the website, when it is too big for you: it would cost more than $'.number_format(WebsiteWork::jobBudget(), 0).' of your work, or needs what your tools cannot do (layout or design, building a new page, speed, redirects, broken links, sitemap, robots, plugins, the theme, code or the server). Decide early, after reading the page, before spending on it. Write a brief Mohmd can follow without asking: the page(s), what is wrong now, exactly what to do, why, and how to check it is fixed. You have $'.number_format($this->work->budgetLeft($job), 2).' left on this request.',
                ['type' => 'object', 'properties' => ['brief' => ['type' => 'string', 'description' => 'Pages, what is wrong, what to do, why, how to check it.']], 'required' => ['brief']],
                fn (): string => 'Handing the request to Mohmd',
                function (array $in) use ($job): string {
                    $job->refresh();
                    if ($job->status !== 'new') {
                        return 'This request is no longer with you ('.(WebJob::STATUSES[$job->status] ?? $job->status).').';
                    }
                    $brief = trim((string) ($in['brief'] ?? ''));
                    if (mb_strlen($brief) < 40) {
                        return 'Not handed: write Mohmd a real brief (the page, what to do, why, how to check).';
                    }
                    $done = $this->work->doneSoFar($job);

                    return $this->work->handToMohmd($job, $brief.($done !== '' ? "\n\nAlready done by the IT Manager:\n{$done}" : ''))
                        ? 'Handed to Mohmd; he is emailed and it shows under "With Mohmd" on the Website work page. Stop working on it.'
                        : 'Not handed: the request is no longer with you.';
                }),
            new AgentTool('website_to_owner', 'Hand this request to the owner when only the owner can decide it (money, prices not given, a rule, something risky). Say what the owner must decide.',
                ['type' => 'object', 'properties' => ['question' => ['type' => 'string']], 'required' => ['question']],
                fn (): string => 'Handing the request to the owner',
                function (array $in) use ($job): string {
                    $job->refresh();
                    if ($job->status !== 'new') {
                        return 'This request is no longer with you.';
                    }
                    $this->work->cancelWaiting($job, 'Handed to the owner.');
                    $job->update(['status' => 'owner', 'it_reason' => mb_substr(trim((string) ($in['question'] ?? '')), 0, 2000), 'owner_note' => null]);

                    return 'Handed to the owner; it shows under "Needs the owner" on the Website work page.';
                }),
        ];
    }

    /**
     * For every agent: what the live website shows, from the IT Manager's notes (text,
     * never a picture, so it costs almost nothing to read).
     *
     * @return list<AgentTool>
     */
    public function sharing(): array
    {
        return [
            new AgentTool('office_website_page', 'What the live website '.config('office.company.website').' shows, page by page, as the IT Manager last saw it: headings, offers, prices shown, buttons, language, problems. Give words or a page address; leave empty for the list of noted pages. If a note is missing or not current, ask the IT Manager (office_request_website) to look at the page.',
                ['type' => 'object', 'properties' => ['q' => ['type' => 'string', 'description' => 'Words from the page title or its address.']]],
                fn (): string => 'Reading the website notes',
                function (array $in): string {
                    $q = trim((string) ($in['q'] ?? ''));
                    if ($q === '') {
                        return $this->json(WebPage::whereNotNull('description')->orderBy('url')->limit(100)->get()
                            ->map(fn (WebPage $page): array => ['page' => $page->url, 'title' => $page->title, 'noted' => $page->described_at?->timezone('Asia/Bahrain')->format('j M Y'), 'current' => $page->noteIsCurrent()])->all() ?: 'No page has been noted yet.');
                    }
                    $exact = str_starts_with($q, 'http') ? WebPage::where('url', WebPage::key($q))->first() : null;
                    $pages = $exact !== null ? collect([$exact]) : WebPage::where(fn ($query) => $query->where('url', 'like', '%'.$q.'%')->orWhere('title', 'like', '%'.$q.'%'))->limit(5)->get();

                    return $pages->isEmpty() ? 'No note about that page yet. Ask the IT Manager to look at it (office_request_website).' : $this->json($pages->map(fn (WebPage $page): array => $page->forAgent())->all());
                }),
        ];
    }

    /**
     * For every agent: ask for website work, and see their own requests.
     *
     * @return list<AgentTool>
     */
    public function asking(string $agent): array
    {
        return [
            new AgentTool('office_request_website', 'Ask the IT Manager for work on the website '.config('office.company.website').': change text, fix a mistake, set a Google title and description, put a blog draft up, publish something, change a price. Be exact: which page, what now, what instead, and why. He does it or refuses with a reason.',
                ['type' => 'object', 'properties' => [
                    'title' => ['type' => 'string', 'description' => 'The work, in a short line.'],
                    'details' => ['type' => 'string', 'description' => 'Exactly what to change, and why.'],
                    'page' => ['type' => 'string', 'description' => 'The page address, if you know it.'],
                ], 'required' => ['title', 'details']],
                fn (): string => 'Asking IT for website work',
                function (array $in) use ($agent): string {
                    $title = mb_substr(trim((string) ($in['title'] ?? '')), 0, 200);
                    $details = mb_substr(trim((string) ($in['details'] ?? '')), 0, 4000);
                    if ($title === '' || $details === '') {
                        return 'Not asked: give a title and the details.';
                    }
                    $open = config("office.agents.{$agent}.manager") ? self::OPEN_PER_MANAGER : self::OPEN_PER_AGENT;
                    // The Monday SEO requests are filed in the Marketing Manager's name but do not use up his own.
                    if (WebJob::where('agent', $agent)->whereNull('seo_key')->whereIn('status', WebJob::OPEN)->count() >= $open) {
                        return 'Not asked: you already have '.$open.' website requests open. Wait for them first (office_website_requests).';
                    }
                    if (WebJob::where('agent', $agent)->where('title', $title)->whereIn('status', WebJob::OPEN)->exists()) {
                        return 'Not asked: you already have this request open.';
                    }
                    $job = WebJob::create(['agent' => $agent, 'title' => $title, 'details' => $details, 'page' => mb_substr(trim((string) ($in['page'] ?? '')), 0, 500) ?: null]);
                    $this->work->start($job);

                    return 'Sent to the IT Manager as website request #'.$job->id.'. He does it or refuses it with a reason.';
                }),
            new AgentTool('office_website_requests', 'Your website requests to the IT Manager and where each one is.',
                ['type' => 'object', 'properties' => new \stdClass],
                fn (): string => 'Checking my website requests',
                fn (): string => $this->json(WebJob::where('agent', $agent)->latest('id')->limit(20)->get()->map(fn (WebJob $job): array => [
                    'id' => $job->id, 'title' => $job->title, 'status' => WebJob::STATUSES[$job->status] ?? $job->status,
                    'it_reason' => $job->it_reason, 'result' => $job->result,
                ])->all())),
        ];
    }

    /**
     * For the agent who asked, in the request's discussion after a refusal.
     *
     * @return list<AgentTool>
     */
    public function rethinking(WebJob $job): array
    {
        return [
            new AgentTool('office_change_website_request', 'Change your refused website request so it makes sense, taking the IT Manager\'s reason into account. It goes back to him.',
                ['type' => 'object', 'properties' => [
                    'title' => ['type' => 'string'],
                    'details' => ['type' => 'string', 'description' => 'The changed request in full.'],
                ], 'required' => ['details']],
                fn (): string => 'Changing the website request',
                function (array $in) use ($job): string {
                    $job->refresh();
                    if ($job->status !== 'refused') {
                        return 'Not changed: it is not waiting for you to rethink it.';
                    }
                    $details = mb_substr(trim((string) ($in['details'] ?? '')), 0, 4000);
                    if ($details === '') {
                        return 'Not changed: give the changed request.';
                    }
                    $job->update(['status' => 'new', 'details' => $details, 'title' => mb_substr(trim((string) ($in['title'] ?? '')), 0, 200) ?: $job->title]);
                    $this->work->toIt($job, "The request was changed after your refusal.\n\nRequest: {$job->title}\n\nDetails: {$details}");

                    return 'Changed and sent back to the IT Manager.';
                }),
            new AgentTool('office_drop_website_request', 'Drop your refused website request: you agree it is not needed.',
                ['type' => 'object', 'properties' => ['why' => ['type' => 'string']]],
                fn (): string => 'Dropping the website request',
                function (array $in) use ($job): string {
                    $job->refresh();
                    if ($job->status !== 'refused') {
                        return 'Not dropped: it is not waiting for you.';
                    }
                    $job->update(['status' => 'dropped', 'finished_at' => now(), 'result' => mb_substr(trim((string) ($in['why'] ?? 'Dropped after the refusal.')), 0, 1000)]);

                    return 'Dropped.';
                }),
        ];
    }

    /**
     * Read the page, check, then propose the change (live or waiting, the office decides).
     *
     * @param  Closure(array<string, mixed>): array{0: array<string, mixed>|null, 1: array<string, mixed>}  $values  [before, after]
     * @param  (Closure(array<string, mixed>): ?string)|null  $check  a reason to stop, or null
     * @return string|list<array<string, mixed>>
     */
    private function change(WebJob $job, string $kind, int $id, Closure $values, bool $askFirst = false, ?Closure $check = null): string|array
    {
        if (($stop = $this->stopped($job)) !== null) {
            return $stop;
        }
        try {
            $item = $this->wp->get('item/'.$id);
        } catch (WebsiteProblem $problem) {
            return 'Not done: '.$problem->getMessage().'.';
        }
        if ($check !== null && ($problem = $check($item)) !== null) {
            return 'Not done: '.$problem;
        }
        [$before, $after] = $values($item);
        // What visitors would read because of this change: the new words, or everything on a page being published.
        $shown = $kind === 'status'
            ? (($after['status'] ?? '') === 'publish' ? [$item['title'] ?? '', $item['texts'] ?? [], $item['seo'] ?? []] : [])
            : Arr::except($after, 'old');
        if (($note = $this->noteIn($shown)) !== null) {
            return $note;
        }
        $change = $this->work->propose($job, $kind, $item, $before, $after, $askFirst);

        return $this->outcome($change);
    }

    /**
     * Why these words may not go on the website, or null: a note the writer left for the owner is still in them.
     *
     * @param  array<mixed>  $words
     */
    private function noteIn(array $words): ?string
    {
        $text = implode("\n", array_filter(Arr::flatten($words), 'is_string'));

        return preg_match(self::NOTE, $text, $note) === 1
            ? 'Not done: "'.$note[0].'" is a note to the owner, and every visitor would read it. Put the real fact in its place, or leave that sentence out. If nobody gave you the fact, ask the one who made the request; never guess it.'
            : null;
    }

    private function stopped(WebJob $job): ?string
    {
        $job->refresh();

        return $job->status === 'new' ? null : 'Not done: this request is no longer with you ('.(WebJob::STATUSES[$job->status] ?? $job->status).').';
    }

    /**
     * What the IT Manager reads back: for a live change, the page before and after it,
     * so he checks his own work with his eyes.
     *
     * @return string|list<array<string, mixed>>
     */
    private function outcome(WebChange $change): string|array
    {
        $text = match ($change->status) {
            'applied' => 'Change #'.$change->id.' done, live now'.($change->wp_link ? ' ('.$change->wp_link.')' : '').'.',
            'waiting' => 'Change #'.$change->id.' prepared; it waits for Mohmd or the owner to approve ('.$change->why_approval.'). The "after" picture is taken when it goes live.',
            default => 'Not done: '.($change->error ?? 'the website refused it').'.',
        };
        if ($change->shot_note) {
            $text .= ' '.$change->shot_note;
        }
        if ($change->status !== 'applied' || $change->after_shot === null) {
            return $change->status === 'applied' ? $text.' Check it reads well (wp_look shows the page).' : $text;
        }

        return [
            ['type' => 'text', 'text' => $text.' Compare the two pictures: is the change there, in the right place and language, and is nothing else broken? If it came out wrong, put it back with wp_put_back. If it is right, update the page\'s note with wp_note_page so the team knows what is live.'],
            ...($change->before_shot !== null ? $this->shots->forAgent($change->before_shot, 'BEFORE the change') : []),
            ...$this->shots->forAgent($change->after_shot, 'AFTER the change'),
        ];
    }

    /** One part of a page that is too long for one answer, saying how many there are; a short page as it is. */
    private function part(string $text, int $part): string
    {
        $step = self::READ_LIMIT - self::READ_OVERLAP;
        $parts = max(1, (int) ceil((mb_strlen($text) - self::READ_OVERLAP) / $step));
        if ($parts === 1) {
            return $text;
        }
        $part = max(1, min($parts, $part));

        return "Part {$part} of {$parts} of this page. ".($part < $parts ? 'You have not read all of it: read part '.($part + 1).' too.' : 'This is the last part.')
            ."\n".mb_substr($text, ($part - 1) * $step, self::READ_LIMIT);
    }

    /**
     * Until the plugin on the website is up to date, a text may arrive cut without a word about it: say so
     * here, or the reader takes it for the whole text.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function sayWhatIsCut(array $item): array
    {
        $cut = count(array_filter((array) ($item['texts'] ?? []), fn (mixed $text): bool => is_string($text) && mb_strlen($text) === self::OLD_PLUGIN_CUT));

        return $cut === 0 ? $item : ['warning' => 'NOT THE WHOLE PAGE: '.($cut === 1 ? 'one text' : $cut.' texts').' below stopped at '.number_format(self::OLD_PLUGIN_CUT)
            .' characters, because the Wanaan Office IT plugin on the website is an old version (Mohmd updates it: Settings, Website). Say which part you could not read, and do not call the page complete or clean.', ...$item];
    }

    /** An https address on the connected website (or its www twin). */
    private function onTheSite(string $url): bool
    {
        $site = strtolower((string) parse_url((string) $this->wp->siteUrl(), PHP_URL_HOST));
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return $site !== '' && str_starts_with(strtolower($url), 'https://') && preg_replace('/^www\./', '', $host) === preg_replace('/^www\./', '', $site);
    }

    /** @param  Closure(): array<mixed>  $read */
    private function safely(Closure $read): string
    {
        try {
            return $this->json($read());
        } catch (WebsiteProblem $problem) {
            return 'Could not read the website: '.$problem->getMessage().'.';
        }
    }

    private function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
