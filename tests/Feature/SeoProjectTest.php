<?php

namespace Tests\Feature;

use App\Models\Question;
use App\Models\Setting;
use App\Models\User;
use App\Office\Seo\SeoClient;
use App\Office\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Every office has its own SEO project, found or opened at deploy; agents may only ask
 * the owner for another one, which opens on the owner's Yes (owner, 2026-12-10).
 */
class SeoProjectTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::write(SeoClient::URL, 'https://seo.test');
        Setting::write(SeoClient::KEY, 'seo_office_test');
    }

    private function request(array $in): string
    {
        $tool = collect(app(Team::class)->toolsFor('mkt'))->firstWhere('name', 'seo_request_project');
        $this->assertNotNull($tool);

        return ($tool->run)($in);
    }

    public function test_the_office_finds_its_own_project_without_opening_one(): void
    {
        Http::fake(['seo.test/api/office/v1/projects' => Http::response(['data' => [['id' => 4, 'name' => 'Wanaan', 'website' => 'https://wanaan-bh.com/', 'facts' => null]]])]);

        $this->artisan('office:seo-project')->assertSuccessful();

        $this->assertSame('4', Setting::read('seo_own_project'));
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
    }

    public function test_the_office_opens_its_own_project_and_may_then_write_in_it(): void
    {
        Http::fake(function (Request $request) {
            return $request->method() === 'POST'
                ? Http::response(['data' => ['id' => 9, 'name' => 'Wanaan', 'website' => 'https://www.wanaan-bh.com'], 'created' => true], 201)
                : Http::response(['data' => []]);
        });

        $this->artisan('office:seo-project')->assertSuccessful();

        $this->assertSame('9', Setting::read('seo_own_project'));
        $this->assertSame([9], app(SeoClient::class)->writeProjects());
    }

    public function test_a_refusal_never_fails_the_deploy(): void
    {
        Http::fake(function (Request $request) {
            return $request->method() === 'POST'
                ? Http::response(['error' => 'This key may not open new projects. Ask the owner.'], 403)
                : Http::response(['data' => []]);
        });

        $this->artisan('office:after-deploy')->assertSuccessful();

        $this->assertNull(Setting::read('seo_own_project'));
    }

    public function test_a_project_that_already_existed_is_read_only_for_the_office(): void
    {
        Http::fake(['*' => Http::response(['data' => ['id' => 5, 'name' => 'Shop', 'website' => 'https://shop.test'], 'created' => false])]);

        $this->assertSame(['id' => 5, 'created' => false], app(SeoClient::class)->openProject('Shop', 'https://shop.test'));
        $this->assertSame([], app(SeoClient::class)->writeProjects());
    }

    public function test_an_agent_asks_and_the_project_opens_only_on_the_owners_yes(): void
    {
        Http::fake(function (Request $request) {
            return $request->method() === 'POST'
                ? Http::response(['data' => ['id' => 12, 'name' => 'Shop', 'website' => 'https://shop.test'], 'created' => true], 201)
                : Http::response(['data' => [['id' => 4, 'name' => 'Wanaan', 'website' => 'https://wanaan-bh.com', 'facts' => null]]]);
        });

        $this->assertStringStartsWith('Not asked', $this->request(['name' => 'Wanaan', 'website' => 'https://www.wanaan-bh.com', 'why' => 'x']), 'A website that has a project is not asked for again.');
        $this->assertStringStartsWith('Not asked', $this->request(['name' => 'Shop', 'website' => 'shop.test', 'why' => 'x']));
        $this->assertStringStartsWith('Not asked', $this->request(['name' => 'Shop', 'website' => 'https://wanaan-bh.com@evil.test/', 'why' => 'x']), 'An address that hides another site is refused.');
        $this->assertStringStartsWith('Asked', $this->request(['name' => 'Shop', 'website' => 'https://shop.test', 'why' => 'The new shop.']));
        $this->assertStringStartsWith('Not asked', $this->request(['name' => 'Shop', 'website' => 'https://www.shop.test/', 'why' => 'x']), 'One open request per website.');
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');

        $question = Question::firstOrFail();
        $this->actingAs(User::factory()->owner()->create())->get(route('questions'))->assertSee('Yes, open it');
        $this->post(route('questions.answer', $question), ['answer' => 'Yes'])->assertRedirect();

        $question->refresh();
        $this->assertFalse($question->isOpen());
        $this->assertStringContainsString('opened project 12', (string) $question->answer);
        $this->assertSame([12], app(SeoClient::class)->writeProjects());
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && $request['website'] === 'https://shop.test');
    }

    public function test_a_refused_yes_keeps_the_question_open_and_no_opens_nothing(): void
    {
        Http::fake(['*' => Http::response(['error' => 'This key may not open new projects. Ask the owner.'], 403)]);
        $owner = User::factory()->owner()->create();
        $question = Question::create(['agent' => 'mkt', 'question' => 'Open a new project?', 'why' => 'x', 'action' => Question::OPEN_SEO_PROJECT, 'action_data' => ['name' => 'Shop', 'website' => 'https://shop.test']]);

        $this->actingAs($owner)->post(route('questions.answer', $question), ['answer' => 'Yes'])->assertSessionHasErrors('answer');
        $this->assertTrue($question->refresh()->isOpen());

        Http::fake();
        $this->post(route('questions.answer', $question), ['answer' => 'No'])->assertRedirect();
        $this->assertSame('No', $question->refresh()->answer);
        Http::assertNothingSent();
    }
}
