<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Office\AgentModel;
use App\Office\Channels;
use App\Office\Erp\ErpClient;
use App\Office\Erp\ErpProblem;
use App\Office\Instructions;
use App\Office\Seo\SeoClient;
use App\Office\Team;
use App\Office\Tools\AgentTool;
use App\Office\Tools\ErpTools;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Tests\Fakes\FakeAgentModel;
use Tests\TestCase;

/**
 * The Marketing Manager and the ERP's ad calendar (owner, 2026-12-10): he reads it, adds
 * selling windows and edits his own. Nothing else of the ERP, never a delete, and a
 * refusal from the ERP comes back to him in words he can act on.
 */
class AdCalendarTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'office_test_key_0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(AgentModel::class, new FakeAgentModel);

        Setting::write(ErpClient::URL, 'https://erp.test');
        Setting::write(ErpClient::KEY, self::KEY);
        Setting::write(ErpClient::WORKSPACES, '1,4');
    }

    /** @return Collection<string, AgentTool> */
    private function tools(string $agent = 'mkt', ?string $channel = null): Collection
    {
        return collect(app(Team::class)->toolsFor($agent, $channel))->keyBy('name');
    }

    public function test_the_marketing_manager_gets_the_calendar_and_nothing_else_of_the_erp(): void
    {
        $erp = fn (string $agent): array => $this->tools($agent)->keys()->filter(fn (string $name): bool => str_starts_with($name, 'erp_'))->values()->all();

        $this->assertSame(['erp_companies', 'erp_ad_calendar', 'erp_calendar_add_event', 'erp_calendar_edit_event'], $erp('mkt'));

        // Nobody else gained the calendar, and the others keep the staff list and the audit trail.
        foreach (['acc', 'fin', 'limo', 'rent', 'it'] as $agent) {
            $this->assertContains('erp_staff', $erp($agent), $agent);
            $this->assertContains('erp_activity', $erp($agent), $agent);
            $this->assertSame([], array_values(array_filter($erp($agent), fn (string $name): bool => str_contains($name, 'calendar'))), $agent);
        }
        $this->assertSame([], $erp('res'));

        // An agent with the calendar AND another section still gets the people tools.
        $this->assertSame(
            ['erp_companies', 'erp_staff', 'erp_activity', 'erp_rental_orders', 'erp_rental_fleet', 'erp_ad_calendar', 'erp_calendar_add_event', 'erp_calendar_edit_event'],
            array_map(fn (AgentTool $tool): string => $tool->name, app(ErpTools::class)->forSections(['rental', 'calendar'])),
        );

        // In a room that carries text typed in the ERP, the calendar is not there at all.
        $this->assertSame([], $this->tools('mkt', Channels::fareSeo(1, 3))->keys()->filter(fn (string $name): bool => str_contains($name, 'calendar'))->all());
    }

    public function test_the_write_tools_say_plainly_what_he_cannot_do(): void
    {
        $tools = $this->tools();

        foreach (['erp_calendar_add_event', 'erp_calendar_edit_event'] as $name) {
            $text = $tools[$name]->description;
            $this->assertStringContainsString('ONLY add selling windows and edit the ones you added yourself', $text, $name);
            $this->assertStringContainsString('CANNOT delete', $text, $name);
            $this->assertStringContainsString('closure', $text, $name);
            $this->assertStringContainsString('office_ask_owner', $text, $name);
            // No way to name a kind or a mark: the tool does not take them.
            $this->assertArrayNotHasKey('kind', $tools[$name]->schema['properties']);
            $this->assertArrayNotHasKey('by_office', $tools[$name]->schema['properties']);
        }

        $text = app(Instructions::class)->agent('mkt', 'everyone');
        $this->assertStringContainsString('Of the Wanaan ERP you see one thing, the ad calendar', $text);
        $this->assertStringContainsString('You cannot delete an event, change one the owner made, add a closure or change the lead days or markets', $text);
        $this->assertStringContainsString('you see no trips, invoices, customers or staff', $text);
        $this->assertStringNotContainsString('your sections: calendar', $text);
        $this->assertStringNotContainsString('your sections: )', $text);

        // The others read as before.
        $this->assertStringContainsString('erp_ tools (read-only; your sections: accounting, money)', app(Instructions::class)->agent('fin', 'everyone'));
        $this->assertStringNotContainsString('ad calendar', app(Instructions::class)->agent('fin', 'everyone'));
    }

    public function test_he_reads_the_calendar_of_a_company(): void
    {
        Http::fake(['erp.test/api/office/v1/ads-calendar' => Http::response([
            'today' => '2026-12-10', 'markets' => ['BH', 'SA'], 'leadDays' => ['rental' => 14, 'limousine' => 7, 'pos' => 3],
            'plan' => [['key' => 'custom:7', 'label' => 'Spring break', 'start' => '2027-03-20', 'launch' => ['rental' => ['by' => '2027-03-06', 'status' => 'upcoming']]]],
            'unnamed' => [], 'heatmap' => ['months' => [['key' => '2026-11', 'label' => 'Nov 2026', 'total' => 10]]],
            'events' => [['id' => 7, 'name' => 'Spring break', 'by_office' => true], ['id' => 2, 'name' => 'F1 weekend', 'by_office' => false]],
        ])]);
        $tool = $this->tools()['erp_ad_calendar'];

        $this->assertSame('Opening the ERP: the ad calendar of company 4', ($tool->step)(['company_id' => 4]));
        $result = ($tool->run)(['company_id' => 4]);

        $this->assertStringContainsString('"leadDays":{"rental":14', $result);
        $this->assertStringContainsString('"by":"2027-03-06"', $result);
        $this->assertStringContainsString('"name":"F1 weekend","by_office":false', $result);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === 'https://erp.test/api/office/v1/ads-calendar'
            && $request->hasHeader('Authorization', 'Bearer '.self::KEY) && $request->hasHeader('X-Workspace', '4'));
    }

    public function test_he_adds_a_selling_window_and_only_its_five_fields_are_sent(): void
    {
        Http::fake(['erp.test/api/office/v1/ads-calendar/events' => Http::response(['data' => ['id' => 9, 'name' => 'Spring school holiday', 'start' => '2027-03-20', 'end' => '2027-03-27', 'kind' => 'custom', 'recurs' => true, 'notes' => null, 'by_office' => true], 'message' => 'Event added.'], 201)]);
        $tool = $this->tools()['erp_calendar_add_event'];

        $this->assertSame('Adding to the ad calendar of company 1: Spring school holiday', ($tool->step)(['company_id' => 1, 'name' => 'Spring school holiday']));
        $result = ($tool->run)([
            'company_id' => 1, 'name' => 'Spring school holiday', 'start' => '2027-03-20', 'end' => '2027-03-27', 'recurs' => true,
            // Whatever else he puts in never leaves the office.
            'kind' => 'closed', 'by_office' => false, 'event_id' => 2, 'id' => 2,
        ]);

        $this->assertStringStartsWith('Added in the ERP ad calendar of company 1: ', $result);
        $this->assertStringContainsString('"id":9', $result);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://erp.test/api/office/v1/ads-calendar/events'
            && $request->hasHeader('Authorization', 'Bearer '.self::KEY) && $request->hasHeader('X-Workspace', '1')
            && $request->data() === ['name' => 'Spring school holiday', 'start' => '2027-03-20', 'end' => '2027-03-27', 'recurs' => true]);
    }

    public function test_he_edits_his_own_event_with_patch_and_sends_only_what_changes(): void
    {
        Http::fake(['erp.test/api/office/v1/ads-calendar/events/9' => Http::response(['data' => ['id' => 9, 'name' => 'Spring school holiday', 'end' => '2027-03-30', 'by_office' => true], 'message' => 'Event updated.'])]);
        $tool = $this->tools()['erp_calendar_edit_event'];

        $this->assertSame('Changing event 9 on the ad calendar of company 4', ($tool->step)(['company_id' => 4, 'event_id' => 9]));
        $result = ($tool->run)(['company_id' => 4, 'event_id' => 9, 'end' => '2027-03-30', 'kind' => 'closed', 'by_office' => false]);

        $this->assertStringStartsWith('Changed in the ERP ad calendar of company 4: ', $result);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH'
            && $request->url() === 'https://erp.test/api/office/v1/ads-calendar/events/9'
            && $request->hasHeader('X-Workspace', '4')
            && $request->data() === ['end' => '2027-03-30']);
    }

    public function test_an_edit_with_nothing_to_change_or_no_real_id_never_reaches_the_erp(): void
    {
        Http::fake();
        $tool = $this->tools()['erp_calendar_edit_event'];

        $this->assertStringStartsWith('Nothing was changed', ($tool->run)(['company_id' => 1, 'event_id' => 9, 'kind' => 'closed']));

        foreach ([0, -3, '../../staff', null] as $id) {
            try {
                ($tool->run)(['company_id' => 1, 'event_id' => $id, 'name' => 'X']);
                $this->fail('An id that is not an event id was sent.');
            } catch (ErpProblem $problem) {
                $this->assertSame('that is not an event id', $problem->getMessage());
            }
        }

        Http::assertNothingSent();
    }

    public function test_a_company_the_office_may_not_use_is_never_written_to(): void
    {
        Http::fake();

        foreach (['erp_calendar_add_event', 'erp_calendar_edit_event', 'erp_ad_calendar'] as $name) {
            try {
                ($this->tools()[$name]->run)(['company_id' => 2, 'event_id' => 9, 'name' => 'X', 'start' => '2027-03-20', 'end' => '2027-03-27']);
                $this->fail($name.' reached a company the office may not use.');
            } catch (ErpProblem $problem) {
                $this->assertStringContainsString('company 2 is not one the office may', $problem->getMessage());
            }
        }

        Http::assertNothingSent();
    }

    public function test_what_the_erp_refuses_comes_back_as_a_reason_and_not_as_a_crash(): void
    {
        $refusals = [
            402 => ['error' => 'Not paid for.'],
            403 => ['error' => 'This event was added by the owner, so the office may not change it. The office edits only the events it added itself: ask the owner.'],
            404 => ['error' => 'There is no ad-calendar event with that id in this workspace.'],
            409 => ['error' => 'Someone else changed it.'],
            422 => ['error' => 'The office may only add selling windows (kind "custom"). Closures and every other kind are for the owner alone: ask the owner.'],
            429 => ['message' => 'Too Many Attempts.'],
            500 => ['message' => 'Server Error'],
            503 => ['error' => 'The ad calendar in this workspace is not ready for the office yet (the ERP needs its update run).'],
        ];

        $answer = [200, []];
        Http::fake(['erp.test/*' => function () use (&$answer) {
            return Http::response($answer[1], $answer[0]);
        }]);

        foreach ($refusals as $status => $body) {
            $answer = [$status, $body];
            $result = ($this->tools()['erp_calendar_edit_event']->run)(['company_id' => 1, 'event_id' => 2, 'name' => 'Taken over']);

            $this->assertStringStartsWith('The ERP refused, and nothing was changed: ', $result, (string) $status);
            $this->assertStringContainsString('office_ask_owner', $result, (string) $status);
            $this->assertStringContainsString($body['error'] ?? match ($status) {
                429 => 'too many changes in a short time',
                default => "the ERP had an error of its own ({$status})",
            }, $result, (string) $status);
        }

        // A key the ERP does not know is a broken connection, not something to plan around.
        $answer = [401, ['error' => 'Missing, unknown or revoked office key.']];
        $this->expectExceptionMessage('the ERP refused the office key');
        ($this->tools()['erp_calendar_add_event']->run)(['company_id' => 1, 'name' => 'X', 'start' => '2027-03-20', 'end' => '2027-03-27']);
    }

    public function test_the_office_never_sends_a_delete_or_touches_another_path(): void
    {
        Http::fake(['erp.test/*' => Http::response(['data' => ['id' => 9]], 200)]);
        $tools = $this->tools();

        ($tools['erp_ad_calendar']->run)(['company_id' => 1]);
        ($tools['erp_calendar_add_event']->run)(['company_id' => 1, 'name' => 'X', 'start' => '2027-03-20', 'end' => '2027-03-27']);
        ($tools['erp_calendar_edit_event']->run)(['company_id' => 1, 'event_id' => 9, 'name' => 'Y']);

        Http::assertSentCount(3);
        Http::assertNotSent(fn (Request $request): bool => ! in_array($request->method(), ['GET', 'POST', 'PATCH'], true));
        Http::assertNotSent(fn (Request $request): bool => ! str_starts_with($request->url(), 'https://erp.test/api/office/v1/ads-calendar'));
        Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET' && preg_match('#/ads-calendar/events(/\d+)?$#', $request->url()) !== 1);
    }

    public function test_without_the_erp_connected_he_has_no_calendar_tools(): void
    {
        Setting::write(ErpClient::KEY, '');
        Setting::write(SeoClient::URL, 'https://seo.test');
        Setting::write(SeoClient::KEY, 'seo_office_test');

        $names = $this->tools()->keys();
        $this->assertSame([], $names->filter(fn (string $name): bool => str_starts_with($name, 'erp_'))->values()->all());
        $this->assertContains('seo_projects', $names->all());
        $this->assertStringNotContainsString('ad calendar', app(Instructions::class)->agent('mkt', 'everyone'));
    }
}
