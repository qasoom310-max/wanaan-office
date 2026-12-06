<?php

namespace Tests\Feature;

use App\Models\AgentRun;
use App\Models\Message;
use App\Models\Setting;
use App\Models\User;
use App\Office\AgentModel;
use App\Office\Erp\ErpClient;
use App\Office\Erp\FareSeo;
use App\Office\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Fakes\FakeAgentModel;
use Tests\TestCase;

/**
 * Rent Car Fares SEO (owner, 2026-12-06): the office finds cars the ERP asked about,
 * hands each to the Marketing Manager once, and only he sends the draft back.
 */
class FareSeoTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array<string, mixed>> */
    private array $requests = [];

    private int $draftStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(AgentModel::class, new FakeAgentModel);
        User::factory()->create(['is_owner' => true]);
        Setting::write(ErpClient::URL, 'https://erp.test');
        Setting::write(ErpClient::KEY, 'office_test_key_0123456789abcdef');
        Setting::write(ErpClient::WORKSPACES, '7');
        $this->requests = [[
            'id' => 3, 'requested_at' => '2026-12-06T10:00:00+03:00', 'slug_locked' => false,
            'facts' => ['name' => ['en' => 'Toyota Camry 2024', 'ar' => 'تويوتا كامري 2024'], 'category' => 'sedan'],
            'delivery_places' => [['en' => 'Airport', 'ar' => 'المطار']],
        ]];
        Http::fake([
            'erp.test/api/office/v1/rental/fare-seo-requests' => fn () => Http::response(['data' => $this->requests]),
            'erp.test/api/office/v1/rental/fare-cars/*/seo-draft' => fn () => $this->draftStatus === 200
                ? Http::response(['status' => 'draft'])
                : Http::response(['error' => 'This key may not write'], $this->draftStatus),
        ]);
    }

    public function test_nothing_happens_until_the_owner_switches_it_on(): void
    {
        $this->assertSame(0, app(FareSeo::class)->check(true));
        Http::assertNothingSent();
        $this->assertNotContains('erp_fare_seo_draft', collect(app(Team::class)->toolsFor('mkt'))->pluck('name')->all());
    }

    public function test_each_request_is_handed_to_the_marketing_manager_once(): void
    {
        $this->artisan('office:fare-seo on')->assertSuccessful();

        $this->assertSame(1, app(FareSeo::class)->check(true));
        $run = AgentRun::sole();
        $this->assertSame(['mkt', AgentRun::WAITING], [$run->agent, $run->status]);
        $message = Message::findOrFail($run->message_id);
        $this->assertStringContainsString('Toyota Camry 2024', $message->body);
        $this->assertStringContainsString('company_id 7, car_id 3', $message->body);
        $this->assertStringContainsString('Never write prices', $message->body);

        // Checked again (and again within the 10 minutes): not handed twice.
        $this->assertSame(0, app(FareSeo::class)->check(true));
        $this->assertSame(0, app(FareSeo::class)->check());
        $this->assertSame(1, AgentRun::count());

        // Asked again in the ERP later: a new request, handed again.
        $this->requests[0]['requested_at'] = '2026-12-08T09:00:00+03:00';
        $this->assertSame(1, app(FareSeo::class)->check(true));
        $this->assertSame(2, AgentRun::count());
    }

    public function test_only_the_marketing_manager_sends_the_draft_and_only_seo_fields_go(): void
    {
        $this->artisan('office:fare-seo on')->assertSuccessful();
        $team = app(Team::class);
        $this->assertNotContains('erp_fare_seo_draft', collect($team->toolsFor('it'))->pluck('name')->all());
        $this->assertNotContains('erp_fare_seo_draft', collect($team->toolsFor('sec'))->pluck('name')->all());

        $tool = collect($team->toolsFor('mkt'))->firstWhere('name', 'erp_fare_seo_draft');
        $this->assertNotNull($tool);
        $answer = ($tool->run)(['company_id' => 7, 'car_id' => 3, 'seo_title_en' => 'Rent a Toyota Camry in Bahrain | Wanaan', 'faq' => []]);
        $this->assertStringStartsWith('Sent.', $answer);

        Http::assertSent(fn (Request $r): bool => $r->method() === 'POST'
            && str_ends_with($r->url(), '/api/office/v1/rental/fare-cars/3/seo-draft')
            && $r->header('X-Workspace') === ['7']
            && $r['seo_title_en'] === 'Rent a Toyota Camry in Bahrain | Wanaan'
            && ! isset($r['company_id'], $r['car_id']));

        // A company the office may not use is refused before anything is sent.
        $this->assertStringStartsWith('Not sent', ($tool->run)(['company_id' => 99, 'car_id' => 3, 'seo_title_en' => 'X']));
    }

    public function test_a_refusal_from_the_erp_is_said_plainly(): void
    {
        $this->draftStatus = 403;
        $this->artisan('office:fare-seo on')->assertSuccessful();
        $tool = collect(app(Team::class)->toolsFor('mkt'))->firstWhere('name', 'erp_fare_seo_draft');

        $this->assertStringContainsString('does not let this office key write SEO drafts', ($tool->run)(['company_id' => 7, 'car_id' => 3, 'seo_title_en' => 'X']));
    }
}
