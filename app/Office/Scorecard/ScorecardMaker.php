<?php

namespace App\Office\Scorecard;

use App\Models\Scorecard;
use App\Office\Erp\ErpClient;
use App\Office\Erp\ErpProblem;
use Illuminate\Support\Carbon;

/**
 * The morning numbers (owner, 2026-12-12; Fable's plan, step 0): read once a day from the
 * ERP by code, no AI, and kept as one Scorecard row. Agents and reports show these numbers
 * instead of typing their own, so progress cannot be made up.
 *
 * What each number means is written next to it in METRICS: the owner sees the same words.
 */
class ScorecardMaker
{
    public const TZ = 'Asia/Bahrain';

    /** Pages of 500 read at most per list, so one bad day cannot run for ever. */
    private const MAX_PAGES = 20;

    /**
     * The numbers a goal can follow, with what each one means.
     *
     * @var array<string, string>
     */
    public const METRICS = [
        'limousine.month_value' => 'Limousine: value of this month\'s trips up to today (BHD, cancelled trips left out)',
        'limousine.month_booked' => 'Limousine: value of all trips booked for this month, coming ones included (BHD)',
        'limousine.cash_in' => 'Limousine: money received this month (BHD, receipts)',
        'limousine.trips' => 'Limousine: trips this month up to today',
        'rental.month_value' => 'Rent a car: value of this month\'s rental days up to today (BHD)',
        'rental.cash_in' => 'Rent a car: money received this month (BHD, receipts)',
        'rental.cars_idle' => 'Rent a car: own cars standing idle today',
        'abdullah.chats' => 'Website chat (Abdullah): chats this month',
        'abdullah.booking_requests' => 'Website chat (Abdullah): booking requests this month',
        'abdullah.bookings_paid' => 'Website chat (Abdullah): paid bookings this month',
    ];

    public function __construct(private ErpClient $erp) {}

    /** Make (or remake) today's scorecard. Null when the ERP is not connected. */
    public function make(?Carbon $now = null): ?Scorecard
    {
        if (! $this->erp->isConnected()) {
            return null;
        }

        $local = ($now ?? now())->copy()->timezone(self::TZ);
        $today = $local->toDateString();
        $monthStart = $local->copy()->startOfMonth()->toDateString();
        $monthEnd = $local->copy()->endOfMonth()->toDateString();
        $problems = [];
        $companies = [];

        foreach ($this->erp->workspaceIds() as $workspace) {
            $company = ['name' => 'Company '.$workspace];
            try {
                $company['name'] = (string) ($this->erp->get('workspace', $workspace)['name'] ?? $company['name']);
            } catch (ErpProblem $problem) {
                $problems[] = $company['name'].': '.$problem->getMessage();

                continue;
            }

            foreach (['limousine', 'rental', 'abdullah'] as $section) {
                try {
                    $company[$section] = match ($section) {
                        'limousine' => $this->limousine($workspace, $local, $monthStart, $monthEnd, $today),
                        'rental' => $this->rental($workspace, $local, $monthStart, $today),
                        'abdullah' => $this->abdullah($workspace, $monthStart, $today),
                    };
                } catch (ErpProblem $problem) {
                    // A section this company does not run answers "not found": nothing to count.
                    if (! str_contains($problem->getMessage(), '(404)')) {
                        $problems[] = $company['name'].', '.$section.': '.$problem->getMessage();
                    }
                }
            }
            $companies[(string) $workspace] = $company;
        }

        return Scorecard::updateOrCreate(['day' => $today], [
            'data' => ['all' => self::sum($companies), 'companies' => $companies, 'as_of' => $local->toIso8601String()],
            'problems' => $problems === [] ? null : $problems,
        ]);
    }

    /**
     * @return array<string, float|int>
     */
    private function limousine(int $workspace, Carbon $local, string $monthStart, string $monthEnd, string $today): array
    {
        $trips = array_filter($this->pages('limousine/trips', $workspace, ['from' => $monthStart, 'to' => $monthEnd]), fn (array $trip): bool => ($trip['status'] ?? '') !== 'cancelled');
        $done = array_filter($trips, fn (array $trip): bool => substr((string) ($trip['start_at'] ?? ''), 0, 10) <= $today);
        $yesterday = $local->copy()->subDay()->toDateString();
        $coming = array_filter($this->pages('limousine/trips', $workspace, ['from' => $local->copy()->addDay()->toDateString(), 'to' => $local->copy()->addDays(7)->toDateString()]), fn (array $trip): bool => ($trip['status'] ?? '') !== 'cancelled');

        return [
            'month_value' => round(array_sum(array_map(fn (array $trip): float => (float) ($trip['line_total'] ?? 0), $done)), 3),
            'month_booked' => round(array_sum(array_map(fn (array $trip): float => (float) ($trip['line_total'] ?? 0), $trips)), 3),
            'trips' => count($done),
            'yesterday_value' => round(array_sum(array_map(fn (array $trip): float => (float) ($trip['line_total'] ?? 0), array_filter($done, fn (array $trip): bool => str_starts_with((string) ($trip['start_at'] ?? ''), $yesterday)))), 3),
            'trips_next_7_days' => count($coming),
            'cash_in' => $this->cashIn($workspace, 'limousine receipt', $monthStart, $today),
        ];
    }

    /**
     * A rental's value counts for its days inside this month up to today, so a monthly
     * rental that started last month is not counted twice.
     *
     * @return array<string, float|int>
     */
    private function rental(int $workspace, Carbon $local, string $monthStart, string $today): array
    {
        $orders = array_filter($this->pages('rental/orders', $workspace, ['from' => $monthStart, 'to' => $today]), fn (array $order): bool => in_array($order['state'] ?? '', ['active', 'closed'], true));
        $value = 0.0;
        foreach ($orders as $order) {
            $start = (string) ($order['start_date'] ?? '');
            $end = (string) ($order['end_date'] ?? $today) ?: $today;
            if ($start === '') {
                continue;
            }
            $days = max(1, (int) Carbon::parse($start)->diffInDays(Carbon::parse($end)) + 1);
            $from = max($start, $monthStart);
            $to = min($end, $today);
            if ($to < $from) {
                continue;
            }
            $inMonth = (int) Carbon::parse($from)->diffInDays(Carbon::parse($to)) + 1;
            $value += (float) ($order['total'] ?? 0) * min(1, $inMonth / $days);
        }

        $fleet = (array) ($this->erp->get('rental/fleet', $workspace)['data'] ?? []);
        $own = array_filter($fleet, fn (array $car): bool => ($car['active'] ?? false) && ! ($car['outside_car'] ?? false));
        $out = array_map(fn (array $order): string => (string) ($order['car'] ?? ''), array_filter($orders, fn (array $order): bool => ($order['state'] ?? '') === 'active'));
        $idle = array_filter($own, fn (array $car): bool => ! in_array(trim(($car['name'] ?? '').' '.($car['plate'] ?? '')), $out, true));

        return [
            'month_value' => round($value, 3),
            'orders' => count($orders),
            'cars' => count($own),
            'cars_out' => count($own) - count($idle),
            'cars_idle' => count($idle),
            'cash_in' => $this->cashIn($workspace, 'rent-a-car receipt', $monthStart, $today),
        ];
    }

    /**
     * Abdullah's website chat, from the ERP's daily counts (no names or text).
     *
     * @return array<string, int>
     */
    private function abdullah(int $workspace, string $monthStart, string $today): array
    {
        $answer = $this->erp->get('abdullah/web-stats', $workspace, ['from' => $monthStart, 'to' => $today]);
        $days = (array) ($answer['data'] ?? []);
        if (is_array($answer['today'] ?? null) && ! in_array($today, array_column($days, 'date'), true)) {
            $days[] = $answer['today'];
        }
        $out = [];
        foreach (['chats', 'handovers', 'booking_requests', 'bookings_confirmed', 'bookings_paid', 'discounts_given'] as $field) {
            $out[$field] = (int) array_sum(array_map(fn ($day): int => (int) (((array) $day)[$field] ?? 0), $days));
        }

        return $out;
    }

    private function cashIn(int $workspace, string $source, string $from, string $to): float
    {
        $rows = (array) ($this->erp->get('money/in', $workspace, ['from' => $from, 'to' => $to])['data'] ?? []);

        return round(array_sum(array_map(fn (array $row): float => ($row['source'] ?? '') === $source ? (float) ($row['amount'] ?? 0) : 0.0, $rows)), 3);
    }

    /**
     * Every row of an ERP list, page after page.
     *
     * @param  array<string, string>  $query
     * @return list<array<string, mixed>>
     */
    private function pages(string $path, int $workspace, array $query): array
    {
        $rows = [];
        $after = null;
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $answer = $this->erp->get($path, $workspace, [...$query, 'limit' => 500, 'after_id' => $after]);
            array_push($rows, ...array_values((array) ($answer['data'] ?? [])));
            $after = $answer['next_after_id'] ?? null;
            if ($after === null) {
                break;
            }
        }

        return $rows;
    }

    /**
     * All companies added up, section by section.
     *
     * @param  array<string, array<string, mixed>>  $companies
     * @return array<string, array<string, float|int>>
     */
    private static function sum(array $companies): array
    {
        $all = [];
        foreach ($companies as $company) {
            foreach ($company as $section => $numbers) {
                if (! is_array($numbers)) {
                    continue;
                }
                foreach ($numbers as $key => $number) {
                    if (is_numeric($number)) {
                        $all[$section][$key] = round(($all[$section][$key] ?? 0) + $number, 3);
                    }
                }
            }
        }

        return $all;
    }
}
