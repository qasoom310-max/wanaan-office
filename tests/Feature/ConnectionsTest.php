<?php

namespace Tests\Feature;

use App\Models\AgentRun;
use App\Models\Fact;
use App\Models\Idea;
use App\Models\Message;
use App\Models\MonthlyReport;
use App\Models\Question;
use App\Models\Setting;
use App\Models\User;
use App\Office\AgentModel;
use App\Office\ClaudeAgentModel;
use App\Office\Erp\ErpClient;
use App\Office\Erp\ErpProblem;
use App\Office\Instructions;
use App\Office\Seo\SeoClient;
use App\Office\Spending;
use App\Office\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Fakes\FakeAgentModel;
use Tests\TestCase;

/**
 * Everyone connected as planned: marketing to the SEO system, research and planning to
 * the web, the Secretary and IT to the office, and every agent able to ask the owner
 * (managers and IT also able to ask IT).
 */
class ConnectionsTest extends TestCase
{
    use RefreshDatabase;

    private FakeAgentModel $model;

    protected function setUp(): void
    {
        parent::setUp();
        $this->model = new FakeAgentModel;
        $this->app->instance(AgentModel::class, $this->model);
    }

    /** @return list<string> */
    public function test_every_agent_works_toward_the_section_targets_before_expansion(): void
    {
        Fact::create(['text' => 'Monthly targets: Limousine 20k+ BHD.', 'confirmed_by' => User::factory()->create()->id]);

        // The shared part every agent receives first (RunAgent, colleagues, IT requirements).
        $text = app(Instructions::class)->office();
        $this->assertStringContainsString('before any expansion to another country', $text);
        $this->assertStringContainsString('Chauffeur service (for companies) and Sightseeing', $text);
        $this->assertStringContainsString('Monthly targets: Limousine 20k+ BHD.', $text, 'The targets themselves live in the owner\'s facts, not in this public code.');
    }

    private function toolNames(string $agent): array
    {
        return array_map(fn ($tool) => $tool->name, app(Team::class)->toolsFor($agent));
    }

    public function test_the_marketing_manager_reads_search_numbers_and_ai_answers(): void
    {
        Setting::write(SeoClient::URL, 'https://seo.test');
        Setting::write(SeoClient::KEY, 'seo_office_test');
        Http::fake([
            'seo.test/api/office/v1/projects/1/rankings' => Http::response(['data' => [['search' => 'car rental bahrain', 'monthly_volume' => null, 'seen_in_google' => 42]]]),
            'seo.test/api/office/v1/projects/1/ai-answers' => Http::response(['summary' => ['named' => 3], 'data' => []]),
        ]);
        $tools = collect(app(Team::class)->toolsFor('mkt'))->keyBy('name');

        $this->assertStringContainsString('"seen_in_google":42', ($tools['seo_rankings']->run)(['project_id' => 1]));
        $this->assertStringContainsString('"named":3', ($tools['seo_ai_answers']->run)(['project_id' => 1]));
    }

    public function test_the_marketing_team_reads_the_seo_system_once_it_is_connected(): void
    {
        $this->assertNotContains('seo_campaigns', $this->toolNames('txt'));

        Setting::write(SeoClient::URL, 'https://seo.test');
        Setting::write(SeoClient::KEY, 'seo_office_test');
        Http::fake(['seo.test/api/office/v1/projects' => Http::response(['data' => [['id' => 1, 'name' => 'Wanaan Rental Car']]])]);

        foreach (['mkt', 'res', 'txt', 'pic', 'vid', 'pln', 'dev'] as $agent) {
            foreach (['seo_campaigns', 'seo_pages', 'seo_links', 'seo_history', 'seo_recommendations'] as $tool) {
                $this->assertContains($tool, $this->toolNames($agent), "{$agent}: {$tool}");
            }
        }
        $this->assertNotContains('seo_campaigns', $this->toolNames('acc'));

        $owner = User::factory()->owner()->create();
        $this->model->useTools = [['seo_projects', []]];
        $this->actingAs($owner)->postJson(route('office.chat'), ['channel' => 'direct:res', 'body' => 'Plan this week\'s posts.'])->assertOk();

        $this->assertSame(['Opening the SEO system: projects'], $this->model->steps);
        $this->assertStringContainsString('Wanaan Rental Car', $this->model->toolResults['seo_projects']);
        $this->assertStringContainsString('seo_ tools (read-only)', $this->model->lastInstructions);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET' && $request->hasHeader('Authorization', 'Bearer seo_office_test'));
    }

    public function test_the_it_and_marketing_managers_plan_only_in_the_allowed_projects(): void
    {
        Setting::write(SeoClient::URL, 'https://seo.test');
        Setting::write(SeoClient::KEY, 'seo_office_test');
        $this->assertNotContains('seo_plan_article', $this->toolNames('it'), 'No write tools before a project is given.');

        Setting::write(SeoClient::WRITE_PROJECT, '7');
        Http::fake([
            'seo.test/api/office/v1/projects/7/content' => Http::response(['id' => 3, 'subject' => 'Bahrain to Riyadh'], 201),
            'seo.test/api/office/v1/projects/7/sections' => Http::response(['error' => 'already exists here (id 2).'], 409),
        ]);

        $this->assertContains('seo_plan_article', $this->toolNames('it'));
        $this->assertContains('seo_plan_article', $this->toolNames('mkt'), 'The Marketing Manager plans wanaan-bh.com (owner, 2026-12-02).');
        $this->assertNotContains('seo_plan_article', $this->toolNames('txt'), 'Writers do not plan.');

        $tools = collect(app(Team::class)->toolsFor('it'))->keyBy('name');
        $this->assertStringContainsString('"id":3', ($tools['seo_plan_article']->run)(['kind' => 'post', 'subject' => 'Bahrain to Riyadh', 'language' => 'en', 'topic_id' => 2, 'scheduled_on' => '2027-02-01']));
        $this->assertStringContainsString('already exists', ($tools['seo_add_section']->run)(['name' => 'Airport transfers']));
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_contains($request->url(), '/projects/7/content') && $request['topic_id'] === 2);

        // Several writable projects: the agent names one, and only those.
        Setting::write(SeoClient::WRITE_PROJECT, '1,7');
        Http::fake(['seo.test/api/office/v1/projects/1/content' => Http::response(['id' => 9], 201)]);
        $mkt = collect(app(Team::class)->toolsFor('mkt'))->keyBy('name');
        $this->assertStringContainsString('"id":9', ($mkt['seo_plan_article']->run)(['project_id' => 1, 'kind' => 'page', 'subject' => 'Bahrain to Khobar', 'language' => 'en', 'scheduled_on' => '2027-01-10']));
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/projects/1/content') && ! isset($request['project_id']));
        $this->expectException(ErpProblem::class);
        ($mkt['seo_plan_article']->run)(['project_id' => 5, 'kind' => 'page', 'subject' => 'x', 'language' => 'en', 'scheduled_on' => '2027-01-10']);
    }

    public function test_only_the_marketing_manager_researches_and_a_used_up_budget_comes_back_as_a_refusal(): void
    {
        Setting::write(SeoClient::URL, 'https://seo.test');
        Setting::write(SeoClient::KEY, 'seo_office_test');
        Setting::write(SeoClient::WRITE_PROJECT, '1');
        Http::fake([
            'seo.test/api/office/v1/projects/1/research/keyword' => Http::response(['error' => 'This month’s research budget is used up: $30.00 of $30.00.'], 402),
            'seo.test/api/office/v1/projects/1/research/track' => Http::response(['added' => [['keyword' => 'car rental bahrain', 'position' => 4]]]),
            // Asked too often, and an error part-way: both come back with the SEO system's own words.
            'seo.test/api/office/v1/projects/1/research/ideas' => Http::response(['message' => 'Too Many Attempts.'], 429),
            'seo.test/api/office/v1/projects/1/research/website' => Http::response(['error' => 'The SEO system hit an error while researching. What was bought so far is counted.'], 500),
        ]);

        $research = ['seo_research', 'seo_add_competitor', 'seo_keyword_lookup', 'seo_keyword_ideas', 'seo_website_keywords', 'seo_who_links', 'seo_track_searches', 'seo_top_pages', 'seo_judge_websites', 'seo_website_overview', 'seo_mentions', 'seo_competitor_links_now', 'seo_read_again'];
        $mkt = collect(app(Team::class)->toolsFor('mkt'))->keyBy('name');
        foreach ($research as $tool) {
            $this->assertTrue($mkt->has($tool), $tool);
            $this->assertNotContains($tool, $this->toolNames('it'), "it: {$tool}");
        }

        $this->assertStringContainsString('budget is used up', ($mkt['seo_keyword_lookup']->run)(['keyword' => 'car rental bahrain', 'country' => 'SA']));
        $this->assertStringContainsString('Too Many Attempts', ($mkt['seo_keyword_ideas']->run)(['seeds' => ['car rental bahrain']]));
        $this->assertStringContainsString('bought so far is counted', ($mkt['seo_website_keywords']->run)(['website' => 'rival.example']));
        $this->assertStringContainsString('"position":4', ($mkt['seo_track_searches']->run)(['keywords' => ['car rental bahrain'], 'country' => 'SA', 'language' => 'en']));
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/research/track') && $request['country'] === 'SA' && $request['keywords'] === ['car rental bahrain']);
    }

    public function test_he_fetches_new_facts_himself_and_is_told_when_he_may_not(): void
    {
        Setting::write(SeoClient::URL, 'https://seo.test');
        Setting::write(SeoClient::KEY, 'seo_office_test');
        Setting::write(SeoClient::WRITE_PROJECT, '1');
        Http::fake([
            'seo.test/api/office/v1/projects/1/research/top-pages' => Http::response(['keyword' => 'limousine bahrain', 'our_page' => ['ideas' => [['level' => 'fix', 'title' => 'The title does not use the search\'s words.']]], 'cost_usd' => 0.008]),
            'seo.test/api/office/v1/projects/1/research/websites' => Http::response(['data' => [['website' => 'guide.example', 'strength' => 300]], 'cost_usd' => 0.04]),
            'seo.test/api/office/v1/projects/1/research/website-overview' => Http::response(['error' => 'Not enough research budget left this month: $29.99 of $30.00 spent.'], 402),
            'seo.test/api/office/v1/projects/1/research/mentions' => Http::response(['data' => [['website' => 'blog.example', 'links_to_us' => null]]]),
            'seo.test/api/office/v1/projects/1/research/competitor-links' => Http::response(['looked_now' => [['name' => 'Rival Cars', 'linking_websites' => 212]], 'cost_usd' => 0.06]),
            'seo.test/api/office/v1/projects/1/research/again' => Http::response(['error' => 'The website was read 2 hours ago. It is read again at most once every 6 hours.'], 422),
        ]);
        $mkt = collect(app(Team::class)->toolsFor('mkt'))->keyBy('name');

        $this->assertStringContainsString('does not use the search', ($mkt['seo_top_pages']->run)(['keyword' => 'limousine bahrain', 'page' => '/limousine/']));
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/research/top-pages') && $request->data() === ['keyword' => 'limousine bahrain', 'page' => '/limousine/']);

        $this->assertStringContainsString('guide.example', ($mkt['seo_judge_websites']->run)(['websites' => ['guide.example', 'blog.example'], 'country' => 'SA']));
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/research/websites') && $request->data() === ['websites' => ['guide.example', 'blog.example'], 'country' => 'SA']);

        $this->assertStringContainsString('Not enough research budget', ($mkt['seo_website_overview']->run)(['website' => 'guide.example']));
        $this->assertStringContainsString('blog.example', ($mkt['seo_mentions']->run)([]));
        $this->assertStringContainsString('at most once every 6 hours', ($mkt['seo_read_again']->run)(['what' => 'website']));
        $this->assertStringContainsString('"linking_websites":212', ($mkt['seo_competitor_links_now']->run)(['competitor' => 'Rival Cars']));
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/research/competitor-links') && $request->data() === ['competitor' => 'Rival Cars']);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/research/again') && $request->data() === ['what' => 'website']);
    }

    public function test_he_compares_google_now_with_before_and_sees_who_links(): void
    {
        Setting::write(SeoClient::URL, 'https://seo.test');
        Setting::write(SeoClient::KEY, 'seo_office_test');
        Setting::write(SeoClient::WRITE_PROJECT, '1');
        Http::fake([
            'seo.test/api/office/v1/projects/1/changes*' => Http::response(['data' => [['search' => 'bahrain to riyadh bus', 'clicks' => 5, 'clicks_before' => 25]]]),
            'seo.test/api/office/v1/projects/1/research/links' => Http::response(['data' => [['website' => 'hotels.example', 'already_asked' => false]]]),
        ]);
        $mkt = collect(app(Team::class)->toolsFor('mkt'))->keyBy('name');

        $this->assertStringContainsString('"clicks_before":25', ($mkt['seo_compare']->run)(['project_id' => 1, 'page' => 'https://www.site.test/bus/', 'against' => 'last_year', 'limit' => 900]));
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET' && $request->data() === ['page' => 'https://www.site.test/bus/', 'against' => 'last_year', 'limit' => 200]);

        $this->assertStringContainsString('hotels.example', ($mkt['seo_who_links']->run)(['of' => 'competitors']));
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/research/links') && $request->data() === ['of' => 'competitors']);
        ($mkt['seo_who_links']->run)(['of' => 'competitors', 'competitor' => 'rival.example']);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/research/links') && $request->data() === ['of' => 'competitors', 'competitor' => 'rival.example']);
    }

    public function test_he_reads_google_for_one_country_and_for_each(): void
    {
        Setting::write(SeoClient::URL, 'https://seo.test');
        Setting::write(SeoClient::KEY, 'seo_office_test');
        Http::fake(['seo.test/api/office/v1/projects/1/*' => Http::response(['data' => [['country' => 'Saudi Arabia', 'clicks' => 20]]])]);
        $mkt = collect(app(Team::class)->toolsFor('mkt'))->keyBy('name');
        $sent = fn (string $path, array $query): bool => Http::recorded(fn (Request $request): bool => str_contains($request->url(), "/projects/1/{$path}") && $request->data() == $query)->isNotEmpty();

        $this->assertStringContainsString('"clicks":20', ($mkt['seo_countries']->run)(['project_id' => 1, 'weeks' => 8]));
        ($mkt['seo_searches']->run)(['project_id' => 1, 'country' => 'sau']);
        ($mkt['seo_google']->run)(['project_id' => 1, 'country' => 'kwt']);
        ($mkt['seo_compare']->run)(['project_id' => 1, 'country' => 'are']);
        ($mkt['seo_searches']->run)(['project_id' => 1]);

        $this->assertTrue($sent('countries', ['weeks' => 8]));
        $this->assertTrue($sent('searches', ['country' => 'sau', 'days' => 28, 'limit' => 100]));
        $this->assertTrue($sent('google', ['limit' => 100, 'country' => 'kwt']));
        $this->assertTrue($sent('changes', ['country' => 'are', 'limit' => 50]));
        $this->assertTrue($sent('searches', ['days' => 28, 'limit' => 100]), 'Without a country he asks as before.');
    }

    public function test_the_marketing_manager_opens_any_page_of_the_seo_system(): void
    {
        Setting::write(SeoClient::URL, 'https://seo.test');
        Setting::write(SeoClient::KEY, 'seo_office_test');
        Http::fake([
            'seo.test/api/office/v1/projects/1/screens' => Http::response(['data' => [
                ['area' => 'Do', 'screen' => 'Backlinks', 'path' => 'backlinks'],
                ['area' => 'Do', 'screen' => 'Link outreach', 'path' => 'outreach'],
                ['area' => 'Results', 'screen' => 'Rankings', 'path' => 'rankings'],
            ]]),
            'seo.test/api/office/v1/projects/1/screen*' => fn (Request $request) => match ($request->data()['path'] ?? '') {
                'backlinks?show=new' => Http::response(['data' => ['title' => 'Backlinks · Site', 'path' => 'backlinks?show=new', 'text' => "# Backlinks\n42 websites link to us.", 'characters' => 40000, 'offset' => (int) ($request->data()['offset'] ?? 0), 'next_offset' => 15000]]),
                'rankings' => Http::response(['data' => ['title' => 'Rankings · Site', 'path' => 'rankings', 'text' => 'No searches are tracked.', 'characters' => 24, 'offset' => 0, 'next_offset' => null]]),
                'structure' => Http::response(['error' => 'Only the owner opens that page.'], 403),
                default => Http::response(['error' => 'There is no such page. Ask for the list of pages.'], 404),
            },
        ]);
        $page = collect(app(Team::class)->toolsFor('mkt'))->firstWhere('name', 'seo_page');
        $this->assertNotNull($page);

        $this->assertStringContainsString("Do\n- Backlinks: backlinks\n- Link outreach: outreach\n\nResults\n- Rankings: rankings", ($page->run)(['project_id' => 1]));

        $first = ($page->run)(['project_id' => 1, 'path' => 'backlinks?show=new']);
        $this->assertStringContainsString('42 websites link to us.', $first);
        $this->assertStringContainsString('Characters 0 to 15000 of 40000. More follows: call again with offset 15000.', $first);
        ($page->run)(['project_id' => 1, 'path' => 'backlinks?show=new', 'offset' => 15000]);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET' && $request->data() == ['path' => 'backlinks?show=new', 'offset' => 15000]);

        $this->assertStringStartsWith('Rankings · Site (path: rankings). The whole page.', ($page->run)(['project_id' => 1, 'path' => 'rankings']));

        // What the SEO system will not open comes back with its reason, not as a breakdown.
        $this->assertSame('Not opened: Only the owner opens that page.', ($page->run)(['project_id' => 1, 'path' => 'structure']));
        $this->assertSame('Not opened: There is no such page. Ask for the list of pages.', ($page->run)(['project_id' => 1, 'path' => 'nowhere']));
        $this->assertSame('Opening the SEO system: the page backlinks', ($page->step)(['path' => 'backlinks?show=new']));

        // His alone, and not in a car's room, where the text comes from the ERP.
        foreach (['it', 'res', 'txt', 'sec'] as $other) {
            $this->assertNotContains('seo_page', $this->toolNames($other), $other);
        }
    }

    public function test_he_proposes_a_keyword_in_his_own_name_and_reads_a_refusal(): void
    {
        Setting::write(SeoClient::URL, 'https://seo.test');
        Setting::write(SeoClient::KEY, 'seo_office_test');
        Setting::write(SeoClient::WRITE_PROJECT, '1');
        Http::fakeSequence('seo.test/api/office/v1/projects/1/keyword-proposals')
            ->push(['id' => 4, 'status' => 'waiting'], 201)
            ->push(['error' => 'The owner said no to “cheap taxi” on Dec 20, 2026: We do not run taxis.'], 409);
        $propose = collect(app(Team::class)->toolsFor('mkt'))->keyBy('name')['seo_propose_keyword'];

        $this->assertStringContainsString('"status":"waiting"', ($propose->run)(['project_id' => 1, 'keyword' => 'bahrain to riyadh private car', 'language' => 'en', 'country' => 'sau', 'reason' => 'Shown 640 times at place 9.']));
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && $request->data() == ['keyword' => 'bahrain to riyadh private car', 'language' => 'en', 'country' => 'sau', 'reason' => 'Shown 640 times at place 9.', 'by' => 'Marketing Manager']);
        $this->assertStringContainsString('We do not run taxis', ($propose->run)(['project_id' => 1, 'keyword' => 'cheap taxi', 'language' => 'en', 'reason' => 'Many searches.']));
        $this->assertNotContains('seo_propose_keyword', $this->toolNames('txt'), 'Writers do not propose keywords.');
    }

    public function test_the_marketing_manager_reads_his_playbook(): void
    {
        $text = app(Instructions::class)->agent('mkt', Message::EVERYONE);
        $this->assertStringContainsString('Your playbook', $text);
        $this->assertStringContainsString('only by Tap payment link', $text);
        $this->assertStringContainsString('Mohmd', $text, 'He knows who publishes.');
        $this->assertStringContainsString('## Being the answer', $text, 'The answer, AI and booking rules are read every time.');
        $this->assertStringContainsString('## Finishing the job', $text, 'So are the rules on finishing, honest numbers and links.');
        $this->assertStringNotContainsString('## C. The 90-day plan', $text, 'The long strategy is read on demand, not sent every time.');
        Setting::write(SeoClient::URL, 'https://seo.test');
        Setting::write(SeoClient::KEY, 'seo_office_test');
        $names = $this->toolNames('mkt');
        foreach (['office_read_playbook', 'seo_google', 'seo_searches', 'seo_rankings', 'seo_ai_answers'] as $tool) {
            $this->assertContains($tool, $names, $tool);
        }
        $full = (collect(app(Team::class)->toolsFor('mkt'))->keyBy('name')['office_read_playbook']->run)([]);
        $this->assertStringContainsString('## C. The 90-day plan', $full);
        $this->assertStringContainsString('## G. Being the answer', $full);
        $this->assertStringNotContainsString('Your playbook', app(Instructions::class)->agent('txt', Message::EVERYONE));
    }

    public function test_the_company_developer_knows_the_whole_company_but_no_private_chat(): void
    {
        Setting::write(ErpClient::URL, 'https://erp.test');
        Setting::write(ErpClient::KEY, 'office_x');
        Setting::write(ErpClient::WORKSPACES, '1');
        Setting::write(SeoClient::URL, 'https://seo.test');
        Setting::write(SeoClient::KEY, 'seo_office_test');

        $names = $this->toolNames('dev');
        foreach (['erp_journal_entries', 'erp_money_in', 'erp_money_out', 'erp_limousine_trips', 'erp_rental_orders', 'erp_rental_fleet', 'seo_campaigns', 'office_monthly_reports', 'office_it_board', 'office_team_activity', 'office_request_it', 'office_monthly_report'] as $tool) {
            $this->assertContains($tool, $names, $tool);
        }
        $this->assertTrue(app(Team::class)->searchesWeb('dev'));

        // The Gulf Planner reads the same company numbers.
        foreach (['erp_journal_entries', 'erp_money_in', 'erp_limousine_trips', 'erp_rental_orders'] as $tool) {
            $this->assertContains($tool, $this->toolNames('pln'), "pln: {$tool}");
        }
        $this->assertTrue(app(Spending::class)->isManager('dev'));

        $owner = User::factory()->owner()->create();
        MonthlyReport::create(['agent' => 'limo', 'month' => now()->format('Y-m'), 'title' => 'Limousine report', 'body' => 'Trips up 12%.']);
        $reports = collect(app(Team::class)->toolsFor('dev'))->firstWhere('name', 'office_monthly_reports');
        $list = json_decode(($reports->run)([]), true);
        $this->assertSame('Limousine report', $list[0]['title']);
        $this->assertStringContainsString('Trips up 12%', ($reports->run)(['report_id' => $list[0]['report_id']]));
    }

    public function test_research_and_planning_search_the_web_and_searches_are_counted_in_spending(): void
    {
        $team = app(Team::class);
        $this->assertTrue($team->searchesWeb('res'));
        $this->assertTrue($team->searchesWeb('pln'));
        $this->assertFalse($team->searchesWeb('acc'));

        $owner = User::factory()->owner()->create();
        // Paused until the owner switches it on: then it answers.
        $this->actingAs($owner)->postJson(route('office.chat'), ['channel' => 'direct:pln', 'body' => 'Hello?'])->assertStatus(422);
        $team->switchAgent('pln', true);
        $this->actingAs($owner)->postJson(route('office.chat'), ['channel' => 'direct:pln', 'body' => 'Which Gulf country next?'])->assertOk();
        $this->assertTrue($this->model->lastLimits['web_search'] ?? false);
        $this->assertStringContainsString('You can search the web', $this->model->lastInstructions);

        $before = app(Spending::class)->agentThisMonth('pln');
        AgentRun::create(['agent' => 'pln', 'channel' => 'secretary', 'status' => AgentRun::DONE, 'web_searches' => 100]);
        $this->assertEqualsWithDelta(1.0, app(Spending::class)->agentThisMonth('pln') - $before, 0.0001);
    }

    public function test_only_a_researcher_without_our_own_data_opens_web_pages(): void
    {
        $team = app(Team::class);
        $this->assertTrue($team->opensPages('res'));
        $this->assertFalse($team->opensPages('mkt'), 'He does not search the web himself.');
        foreach (['pln', 'dev'] as $agent) {
            $this->assertTrue($team->searchesWeb($agent));
            $this->assertFalse($team->opensPages($agent), "{$agent} reads the ERP.");
        }

        $owner = User::factory()->owner()->create();
        $this->actingAs($owner)->postJson(route('office.chat'), ['channel' => 'direct:res', 'body' => 'What does https://hotels.example/transport/ say?'])->assertOk();
        $this->assertTrue($this->model->lastLimits['web_pages']);
        $this->assertStringContainsString('You can also open and read a web page', $this->model->lastInstructions);

        // An address one of our own tools gave back is never opened: it could carry our data out.
        $pages = collect(ClaudeAgentModel::webTools(['web_search' => true, 'web_pages' => true]))->firstWhere('name', 'web_fetch');
        $this->assertSame(['type' => 'none'], $pages['urlSources']['clientToolResults']);
        // Each page is opened by itself, so one that fails never loses the pages already read.
        $this->assertSame(['direct'], $pages['allowedCallers']);
        $search = collect(ClaudeAgentModel::webTools(['web_search' => true]))->firstWhere('name', 'web_search');
        $this->assertSame(['direct'], $search['allowedCallers'], 'A search that hits the limit never loses the earlier ones.');
        $this->assertSame(['web_search'], array_column(ClaudeAgentModel::webTools(['web_search' => true, 'web_pages' => false]), 'name'));
        config(['office.web_pages_per_answer' => 0]);
        $this->assertSame(['web_search'], array_column(ClaudeAgentModel::webTools(['web_search' => true, 'web_pages' => true]), 'name'));
    }

    public function test_the_secretary_reads_the_office_but_never_a_private_chat(): void
    {
        $owner = User::factory()->owner()->create();
        Question::create(['agent' => 'acc', 'question' => 'How many draft days?', 'why' => 'Fairness.']);
        $this->actingAs($owner)->postJson(route('office.chat'), ['channel' => 'direct:fin', 'body' => 'Private: salary of Ali.'])->assertOk();
        $this->actingAs($owner)->postJson(route('office.chat'), ['channel' => 'everyone', 'body' => '@Secretary what is open?'])->assertOk();

        $this->assertContains('office_open_questions', $this->toolNames('sec'));
        $this->assertContains('office_it_board', $this->toolNames('it'));

        $tools = collect(app(Team::class)->toolsFor('sec'))->keyBy('name');
        $this->assertStringContainsString('How many draft days?', ($tools['office_open_questions']->run)([]));
        $activity = ($tools['office_team_activity']->run)(['days' => 2]);
        $this->assertStringContainsString('what is open?', $activity);
        $this->assertStringNotContainsString('salary of Ali', $activity);
    }

    public function test_managers_may_ask_as_many_questions_as_they_need_and_every_agent_knows_its_waiting_ones(): void
    {
        $ask = collect(app(Team::class)->toolsFor('fin'))->firstWhere('name', 'office_ask_owner');

        foreach (['Which bank received Trust Services transfers?', 'What is the Bahrain Cab arrangement?', 'Are family food transfers drawings?', 'Who approves petty cash above 50?', 'Is the Al Salam account the main one?'] as $question) {
            $this->assertSame('Added to the owner\'s Questions page.', ($ask->run)(['question' => $question, 'why' => 'Books.']));
        }
        $this->assertSame(5, Question::where('agent', 'fin')->count());

        $own = app(Instructions::class)->agent('fin', 'direct:fin');
        $this->assertStringContainsString('What is the Bahrain Cab arrangement?', $own);
        $this->assertStringContainsString('office_ask_owner', $own);
    }

    public function test_only_managers_ask_the_owner_and_employees_go_to_their_manager(): void
    {
        $team = app(Team::class);
        foreach (['acc', 'res', 'sec'] as $employee) {
            $this->assertNotContains('office_ask_owner', $this->toolNames($employee), $employee);
        }
        foreach (['fin', 'limo', 'rent', 'it', 'mkt'] as $manager) {
            $this->assertContains('office_ask_owner', $this->toolNames($manager), $manager);
        }
        $this->assertSame('fin', $team->managerOf('acc'));
        $this->assertSame('mkt', $team->managerOf('res'));
        $this->assertStringContainsString('your manager, the Marketing Manager', app(Instructions::class)->agent('res', 'direct:res'));

        $ask = collect($team->toolsFor('mkt'))->firstWhere('name', 'office_ask_owner');
        $this->assertSame('Added to the owner\'s Questions page.', ($ask->run)(['question' => 'May we offer 10% off airport trips in January?', 'why' => 'Offer.']));
        $this->assertStringContainsString('already on the Questions page', ($ask->run)(['question' => 'May we offer 10% off airport trips in January?', 'why' => 'x']));
    }

    public function test_an_it_request_the_owner_already_decided_is_never_filed_again(): void
    {
        $owner = User::factory()->owner()->create();
        $approved = Idea::create(['agent' => 'acc', 'title' => 'Record customer WhatsApp chats in the ERP (a shared inbox)', 'why' => 'Reply times cannot be measured.', 'size' => 'Large']);
        $this->actingAs($owner)->post(route('ideas.decide', $approved), ['status' => 'yes']);
        $later = Idea::create(['agent' => 'txt', 'title' => 'Apply for LinkedIn company page posting API', 'why' => 'Post automatically.', 'size' => 'Medium']);
        $this->actingAs($owner)->post(route('ideas.decide', $later), ['status' => 'later']);

        $request = collect(app(Team::class)->toolsFor('fin'))->firstWhere('name', 'office_request_it');

        $this->assertStringContainsString('already approved', ($request->run)(['title' => 'A shared inbox so customer WhatsApp chats are recorded in the ERP', 'why' => 'Measure reply times.', 'size' => 'Large']));
        $this->assertStringContainsString('put this off', ($request->run)(['title' => 'LinkedIn posting API for the company page', 'why' => 'x', 'size' => 'Medium']));
        $this->assertSame(2, Idea::count());

        $this->assertStringContainsString('waits for the owner', ($request->run)(['title' => 'Petty cash advances need a receipt photo', 'why' => 'Shortfalls cannot be checked.', 'size' => 'Small']));
        $this->assertSame(3, Idea::count());
    }

    public function test_an_answered_question_is_never_asked_again_even_in_other_words_or_by_another_agent(): void
    {
        $owner = User::factory()->owner()->create();
        $question = Question::create(['agent' => 'acc', 'question' => 'How many days can an entry stay in draft before it counts as late?', 'why' => 'Fairness.']);
        $this->actingAs($owner)->post(route('questions.answer', $question), ['answer' => '3 days']);

        $ask = collect(app(Team::class)->toolsFor('fin'))->firstWhere('name', 'office_ask_owner');
        $reply = ($ask->run)(['question' => 'After how many days in draft is an entry counted late?', 'why' => 'x']);

        $this->assertStringContainsString('already answered', $reply);
        $this->assertStringContainsString('3 days', $reply);
        $this->assertSame(1, Question::count());

        // A genuinely new question still goes through.
        $this->assertSame('Added to the owner\'s Questions page.', ($ask->run)(['question' => 'Above what amount must a payment wait for approval?', 'why' => 'x']));
    }

    public function test_a_question_a_fact_already_answers_is_not_asked(): void
    {
        $owner = User::factory()->owner()->create();
        Fact::create(['text' => 'Deposits are refunded within 7 days of the car coming back.', 'confirmed_by' => $owner->id]);

        $ask = collect(app(Team::class)->toolsFor('rent'))->firstWhere('name', 'office_ask_owner');

        $this->assertStringContainsString('a confirmed fact already answers', ($ask->run)(['question' => 'Within how many days are deposits refunded after the car comes back?', 'why' => 'x']));
        $this->assertSame(0, Question::count());
    }

    public function test_managers_and_it_can_ask_it_for_improvements_that_wait_for_the_owner_but_employees_cannot(): void
    {
        $this->assertContains('office_request_it', $this->toolNames('limo'));
        $this->assertContains('office_request_it', $this->toolNames('it'));
        $this->assertNotContains('office_request_it', $this->toolNames('acc'));
        $this->assertNotContains('office_request_it', $this->toolNames('txt'));

        $request = collect(app(Team::class)->toolsFor('limo'))->firstWhere('name', 'office_request_it');
        $this->assertStringContainsString('waits for the owner', ($request->run)(['title' => 'Driver must enter the end km', 'why' => 'Trips have no mileage.', 'size' => 'Small']));
        $this->assertStringContainsString('already on the IT board', ($request->run)(['title' => 'driver must enter the end km', 'why' => 'x', 'size' => 'Small']));

        $idea = Idea::sole();
        $this->assertSame('limo', $idea->agent);
        $this->assertSame('wait', $idea->status);
    }

    public function test_the_marketing_manager_stops_at_his_own_monthly_cap(): void
    {
        $spending = app(Spending::class);
        $this->assertSame(60.0, $spending->agentCap('mkt'));
        $this->assertNull($spending->agentCap('txt'));

        Setting::write('agent_budget_mkt', '0.000001');
        AgentRun::query()->create(['agent' => 'mkt', 'channel' => Message::EVERYONE, 'status' => 'done', 'input_tokens' => 1000, 'output_tokens' => 1000]);
        $this->assertSame(Spending::STOPPED, $spending->modeFor('mkt'));
        $this->assertNotSame(Spending::STOPPED, $spending->modeFor('txt'), 'Others are not stopped by his cap.');
    }
}
