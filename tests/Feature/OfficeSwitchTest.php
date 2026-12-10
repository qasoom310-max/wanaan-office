<?php

namespace Tests\Feature;

use App\Models\MonthlyReport;
use App\Models\User;
use App\Office\OfficeSwitch;
use App\Office\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** All offices in one place: one tap to another, and managers read the others' monthly reports. */
class OfficeSwitchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['office.offices_key' => str_repeat('k', 40)]);
    }

    public function test_the_owner_switches_in_one_tap_and_the_pass_works_once(): void
    {
        $owner = User::factory()->owner()->create(['email' => 'boss@example.com']);
        $this->actingAs($owner)->get('/office')->assertSee('Kaleem Office')->assertSee(route('switch', 'kaleem'), false);

        $location = (string) $this->get(route('switch', 'kaleem'))->assertRedirect()->headers->get('Location');
        $this->assertStringContainsString('/kaleem/enter?pass=', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        // Arriving in the other office (here: this test app, pretending to be Kaleem's).
        auth()->logout();
        config(['office.profile' => 'kaleem']);
        $this->get(route('enter', ['pass' => $query['pass']]))->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($owner);

        auth()->logout();
        $this->get(route('enter', ['pass' => $query['pass']]))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_a_forged_old_misdirected_or_outdated_pass_signs_nobody_in(): void
    {
        $owner = User::factory()->owner()->create(['email' => 'boss@example.com']);
        $switch = app(OfficeSwitch::class);

        $this->assertSame($owner->id, $switch->check($switch->pass($owner, 'wanaan'))?->id);
        $this->assertNull($switch->check($switch->pass($owner, 'kaleem')), 'A pass for Kaleem does not open Wanaan.');
        $this->assertNull($switch->check(explode('.', $switch->pass($owner, 'wanaan'))[0].'.'.str_repeat('0', 64)), 'Forged.');
        $this->assertNull($switch->check($switch->pass($owner, 'wanaan', time() - 1)), 'Expired.');

        $pass = $switch->pass($owner, 'wanaan');
        $owner->forceFill(['password' => 'a-new-password'])->save();
        $this->assertNull($switch->check($pass), 'A password changed or reset in one office stops the switch.');

        $pass = $switch->pass($owner->refresh(), 'wanaan');
        config(['office.offices_key' => null]);
        $this->assertNull($switch->check($pass), 'Without the shared key, no pass works.');
    }

    public function test_staff_get_no_switch(): void
    {
        $this->actingAs(User::factory()->create())->get(route('switch', 'kaleem'))->assertForbidden();
    }

    public function test_reports_are_shared_only_with_the_key_and_managers_read_them(): void
    {
        MonthlyReport::create(['agent' => 'mkt', 'month' => '2026-11', 'title' => 'November', 'body' => 'Orders up.']);
        $this->getJson(route('shared.reports'))->assertForbidden();
        $this->getJson(route('shared.reports'), ['Authorization' => 'Bearer wrong'])->assertForbidden();
        $this->getJson(route('shared.reports'), ['Authorization' => 'Bearer '.str_repeat('k', 40)])->assertForbidden();
        $this->getJson(route('shared.reports'), ['Authorization' => 'Bearer '.OfficeSwitch::keyFor('shared-reports')])->assertOk()->assertJsonPath('reports.0.title', 'November');

        Http::fake(['office.wanaan-bh.com/kaleem/shared/reports*' => Http::response(['office' => 'Kaleem', 'reports' => [['report_id' => 3, 'title' => 'Kaleem November']]])]);
        $tool = collect(app(Team::class)->toolsFor('mkt'))->firstWhere('name', 'office_other_offices_reports');
        $this->assertNotNull($tool);
        $this->assertStringContainsString('Kaleem November', ($tool->run)(['office' => 'kaleem']));
        Http::assertSent(fn ($request): bool => $request->hasHeader('Authorization', 'Bearer '.OfficeSwitch::keyFor('shared-reports')));

        $this->assertNull(collect(app(Team::class)->toolsFor('res'))->firstWhere('name', 'office_other_offices_reports'), 'Employees do not get it.');
    }
}
