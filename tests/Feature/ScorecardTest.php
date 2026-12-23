<?php

namespace Tests\Feature;

use App\Models\Goal;
use App\Models\Scorecard;
use App\Models\Setting;
use App\Models\User;
use App\Office\Erp\ErpClient;
use App\Office\Missions;
use App\Office\Scorecard\ScorecardMaker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The morning numbers (owner, 2026-12-12): read from the ERP by code once a day, so
 * agents quote real progress instead of typing their own.
 */
class ScorecardTest extends TestCase
{
    use RefreshDatabase;

    private bool $erpDown = false;

    /** @var array<string, string> ERP paths that fail for one company: path => company. */
    private array $failing = [];

    protected function setUp(): void
    {
        parent::setUp();
        Setting::write(ErpClient::URL, 'https://erp.test');
        Setting::write(ErpClient::KEY, 'office_test_key_0123456789abcdef');
        Setting::write(ErpClient::WORKSPACES, '1,2');
        $this->travelTo(Carbon::parse('2026-12-12 06:00', 'Asia/Bahrain'));

        Http::fake(function (Request $request) {
            $company = $request->header('X-Workspace')[0];
            $path = (string) str(parse_url($request->url(), PHP_URL_PATH))->after('/api/office/v1/');
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return match (true) {
                $this->erpDown || ($this->failing[$path] ?? null) === $company => Http::response(['error' => 'down'], 500),
                $path === 'workspace' => Http::response(['name' => $company === '1' ? 'Wanaan' : 'Kaleem']),
                // Company 2 runs no limousine, no rental and no website chat.
                $company === '2' => Http::response(['error' => 'Not found'], 404),
                $path === 'limousine/trips' && $query['from'] === '2026-12-01' => ($query['after_id'] ?? null) === null
                    ? Http::response(['data' => [
                        ['id' => 1, 'start_at' => '2026-12-03T10:00:00+03:00', 'line_total' => '100.000', 'status' => 'done'],
                        ['id' => 2, 'start_at' => '2026-12-11T10:00:00+03:00', 'line_total' => '50.500', 'status' => 'done'],
                    ], 'next_after_id' => 2])
                    : Http::response(['data' => [
                        ['id' => 3, 'start_at' => '2026-12-05T10:00:00+03:00', 'line_total' => '999', 'status' => 'cancelled'],
                        ['id' => 4, 'start_at' => '2026-12-20T10:00:00+03:00', 'line_total' => '200', 'status' => 'confirmed'],
                    ], 'next_after_id' => null]),
                $path === 'limousine/trips' => Http::response(['data' => [['id' => 5, 'start_at' => '2026-12-14T10:00:00+03:00', 'line_total' => '30', 'status' => 'confirmed']], 'next_after_id' => null]),
                $path === 'money/in' => Http::response(['data' => [
                    ['source' => 'limousine receipt', 'amount' => '120.000'],
                    ['source' => 'rent-a-car receipt', 'amount' => '300.000'],
                ]]),
                // A monthly rental from 2026-11-22 to 2026-12-21 (30 days, 300 BHD): 12 of its days are in December up to today.
                $path === 'rental/orders' => Http::response(['data' => [
                    ['id' => 9, 'state' => 'active', 'start_date' => '2026-11-22', 'end_date' => '2026-12-21', 'total' => '300', 'car' => 'Camry 12345'],
                    ['id' => 10, 'state' => 'cancelled', 'start_date' => '2026-12-02', 'end_date' => '2026-12-03', 'total' => '80', 'car' => 'Yaris 777'],
                ], 'next_after_id' => null]),
                $path === 'rental/fleet' => Http::response(['data' => [
                    ['name' => 'Camry', 'plate' => '12345', 'active' => true, 'outside_car' => false],
                    ['name' => 'Yaris', 'plate' => '777', 'active' => true, 'outside_car' => false],
                    ['name' => 'Partner car', 'plate' => '1', 'active' => true, 'outside_car' => true],
                ]]),
                $path === 'abdullah/web-stats' => Http::response([
                    'data' => [['date' => '2026-12-11', 'chats' => 7, 'booking_requests' => 2, 'bookings_paid' => 1, 'handover_reasons' => []]],
                    'today' => ['date' => '2026-12-12', 'chats' => 3, 'booking_requests' => 1, 'bookings_paid' => 0, 'handover_reasons' => []],
                ]),
                default => Http::response(['error' => 'unexpected '.$path], 500),
            };
        });
    }

    public function test_the_morning_numbers_come_from_the_erp_and_add_up_across_companies(): void
    {
        $card = app(ScorecardMaker::class)->make();

        $this->assertSame(150.5, $card->value('limousine.month_value'), 'Trips up to today, cancelled left out.');
        $this->assertSame(350.5, $card->value('limousine.month_booked'));
        $this->assertSame(2.0, $card->value('limousine.trips'));
        $this->assertSame(1.0, $card->value('limousine.trips_next_7_days'));
        $this->assertSame(120.0, $card->value('limousine.cash_in'));
        $this->assertSame(120.0, $card->value('rental.month_value'), 'Only the December days of a rental count.');
        $this->assertSame(300.0, $card->value('rental.cash_in'));
        $this->assertSame(1.0, $card->value('rental.cars_idle'), 'The Yaris is free; a partner car is not ours.');
        $this->assertSame(10.0, $card->value('abdullah.chats'), 'Past days plus today so far.');
        $this->assertSame(1.0, $card->value('abdullah.bookings_paid'));
        $this->assertSame('Kaleem', $card->data['companies']['2']['name']);
        $this->assertNull($card->problems, 'A section a company does not run is not a problem.');
    }

    public function test_the_timer_makes_it_once_a_day_and_the_desk_shows_it(): void
    {
        Artisan::call('office:tick');
        Artisan::call('office:tick');
        $this->assertSame(1, Scorecard::count());
        $this->assertSame(2, collect(Http::recorded())->filter(fn ($pair): bool => str_contains($pair[0]->url(), 'abdullah/web-stats'))->count(), 'Read once per company, not once per beat.');

        $this->actingAs(User::factory()->owner()->create())->get(route('desk'))
            ->assertOk()->assertSee("Today's numbers", false)->assertSee('151 BHD');
    }

    public function test_an_erp_that_fails_is_written_down_not_hidden(): void
    {
        $this->erpDown = true;

        $card = app(ScorecardMaker::class)->make();

        $this->assertNull($card->value('limousine.month_value'));
        $this->assertStringContainsString('(500)', implode(' ', $card->problems));
    }

    public function test_a_number_with_a_company_missing_is_not_read_instead_of_zero_and_never_behind(): void
    {
        $goal = Goal::create(['title' => 'Limousine: 20,000 BHD a month', 'metric' => 'limousine.month_value', 'target' => 20000, 'agent' => 'limo', 'status' => Goal::ACTIVE]);
        $this->failing = ['limousine/trips' => '1'];

        $card = app(ScorecardMaker::class)->make();
        $this->assertNull($card->value('limousine.month_value'));
        $this->assertSame(120.0, $card->value('rental.month_value'), 'What was read still counts.');
        $this->assertSame(['value' => null, 'behind' => false], array_intersect_key($goal->progress($card), ['value' => 0, 'behind' => 0]));
        $this->assertStringContainsString('Do not call it zero or behind', $goal->line($card));

        // With an earlier number of the same month, that one shows, with its date. One that was cut short itself, or last month's, does not count.
        Scorecard::create(['day' => '2026-11-30', 'data' => ['all' => ['limousine' => ['month_value' => 24665]]]]);
        Scorecard::create(['day' => '2026-12-10', 'data' => ['all' => ['limousine' => ['month_value' => 8120]]]]);
        Scorecard::create(['day' => '2026-12-11', 'data' => ['all' => ['limousine' => ['month_value' => 0]]], 'problems' => ['Wanaan, limousine: The ERP answered (500).']]);
        $this->assertStringContainsString('8,120 of 20,000 this month on 10 Dec', $goal->line($card));
        $this->assertFalse($goal->progress($card)['behind']);
        $this->assertSame([], app(Missions::class)->raiseBehindGoals());

        $this->actingAs(User::factory()->owner()->create())->get(route('goals'))->assertOk()
            ->assertSee('Not read today')->assertSee('8,120')->assertDontSee('Behind');
    }

    public function test_the_timer_asks_again_every_half_hour_until_the_numbers_are_complete(): void
    {
        $this->failing = ['limousine/trips' => '1', 'workspace' => '2'];
        Artisan::call('office:tick');
        $this->assertEqualsCanonicalizing(ScorecardMaker::SECTIONS, Scorecard::sole()->data['missing'], 'Company 2 did not answer at all.');

        // Ten minutes later is too soon; after half an hour the limousine answers and the rental, read before, now fails.
        $this->failing = ['rental/orders' => '1'];
        $this->travel(10)->minutes();
        Artisan::call('office:tick');
        $this->assertNull(Scorecard::sole()->value('limousine.month_value'));
        $this->travel(25)->minutes();
        Artisan::call('office:tick');
        $card = Scorecard::sole();
        $this->assertSame([150.5, 120.0, null, 2], [$card->value('limousine.month_value'), $card->value('rental.month_value'), $card->problems, $card->data['tries']]);

        // Complete: not asked again.
        $this->travel(40)->minutes();
        Artisan::call('office:tick');
        $this->assertSame(2, Scorecard::sole()->data['tries']);
    }

    public function test_an_erp_that_stays_down_is_asked_twelve_times_a_day_at_most(): void
    {
        $this->erpDown = true;
        for ($try = 0; $try < ScorecardMaker::MAX_TRIES + 3; $try++) {
            Artisan::call('office:tick');
            $this->travel(30)->minutes();
        }

        $this->assertSame(ScorecardMaker::MAX_TRIES, Scorecard::sole()->data['tries']);
    }
}
