<?php

namespace App\Office\Erp;

use App\Models\AgentRun;
use App\Models\Message;
use App\Models\Setting;
use App\Models\User;
use App\Office\Channels;
use App\Office\Team;
use App\Office\Tools\AgentTool;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Rent Car Fares SEO by the Marketing Manager (owner, 2026-12-06).
 *
 * Someone in the ERP asks for a car's SEO. The office timer checks the ERP at most
 * every CHECK_MINUTES for cars waiting, and hands each one, once, to the Marketing
 * Manager: one turn per car, in his chat with the owner, with the car's facts. He
 * writes from his playbook and the SEO system, and sends the draft back with
 * erp_fare_seo_draft. The ERP keeps it as a draft until a person approves it.
 *
 * Off until the owner switches it on (office:fare-seo on): the ERP key must also be
 * allowed to write drafts there (office:key fare-seo on the ERP).
 */
class FareSeo
{
    /** '1' when the owner switched this on. */
    public const SWITCH = 'erp_fare_seo';

    private const CHECKED = 'erp_fare_seo_checked_at';

    /** {"<company>:<car>:<asked at>": "<handed at>"} — so a car is handed once per request. */
    private const HANDED = 'erp_fare_seo_handed';

    public const CHECK_MINUTES = 10;

    /** New cars handed in one check; the rest wait for the next. */
    public const PER_CHECK = 5;

    public function __construct(private ErpClient $erp, private Team $team, private Channels $channels) {}

    public function isOn(): bool
    {
        return Setting::read(self::SWITCH) === '1' && $this->erp->isConnected()
            && $this->team->exists('mkt') && ! $this->team->isPaused('mkt');
    }

    public function switchOn(bool $on): void
    {
        Setting::write(self::SWITCH, $on ? '1' : null);
    }

    /**
     * Look for cars waiting for SEO and hand each new one to the Marketing Manager.
     * Returns how many were handed. Cheap: one GET per company, at most every
     * CHECK_MINUTES unless forced.
     */
    public function check(bool $force = false): int
    {
        if (! $this->isOn()) {
            return 0;
        }
        $last = Setting::read(self::CHECKED);
        if (! $force && $last !== null && now()->diffInMinutes($last, true) < self::CHECK_MINUTES) {
            return 0;
        }
        Setting::write(self::CHECKED, now()->toIso8601String());

        $handed = (array) (json_decode((string) Setting::read(self::HANDED), true) ?: []);
        $count = 0;
        foreach ($this->erp->workspaceIds() as $company) {
            try {
                $cars = (array) ($this->erp->get('rental/fare-seo-requests', $company)['data'] ?? []);
            } catch (ErpProblem $problem) {
                Log::warning('Fare SEO: could not read the ERP', ['company' => $company, 'error' => $problem->getMessage()]);

                continue;
            }
            foreach ($cars as $car) {
                if (! is_array($car) || ! isset($car['id']) || $count >= self::PER_CHECK) {
                    continue;
                }
                $key = $company.':'.(int) $car['id'].':'.($car['requested_at'] ?? '');
                if (isset($handed[$key])) {
                    continue;
                }
                try {
                    $this->hand($company, $car);
                } catch (Throwable $e) {
                    Log::error('Fare SEO: could not hand a car to the Marketing Manager', ['error' => $e->getMessage()]);

                    continue;
                }
                $handed[$key] = now()->toIso8601String();
                $count++;
            }
        }

        // Keep the memory small: the newest 300 hand-overs are plenty.
        arsort($handed);
        Setting::write(self::HANDED, (string) json_encode(array_slice($handed, 0, 300, true)));

        return $count;
    }

    /**
     * One turn for the Marketing Manager on one car, lined up for the office timer.
     *
     * @param  array<string, mixed>  $car
     */
    private function hand(int $company, array $car): void
    {
        $owner = User::where('is_owner', true)->orderBy('id')->first();
        $channel = $this->channels->privateWith('mkt');
        $facts = (string) json_encode($car, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        $name = (string) (($car['facts']['name']['en'] ?? null) ?: 'a car');

        $message = Message::create([
            'channel' => $channel,
            'owner_id' => $owner?->id,
            'body' => "Rent Car Fares SEO request from the ERP: {$name} (company {$company}, car {$car['id']}).\n\n"
                ."Write this car's SEO and GEO for the new car page on wanaan-bh.com, then send it with erp_fare_seo_draft (company_id {$company}, car_id {$car['id']}). It lands as a draft that a person approves in the ERP.\n\n"
                ."How:\n"
                ."1. Follow your playbook and the SEO system: check the keywords and the existing pages (seo_pages, seo_searches) so this page does not compete with a page the site already has; pick one main search for it.\n"
                ."2. Use ONLY the facts below. Never invent anything (no \"brand new\", no offers, no features not listed). If a fact is missing, leave it out.\n"
                ."3. Never write prices, discounts, phone numbers or links into the text: the website shows prices live.\n"
                ."4. English and natural Arabic (not word for word). The company is always وانان in Arabic.\n"
                ."5. Google title about 50–60 characters; description about 140–160; image alt text short and literal; summary 2–3 sentences an AI answer could quote; exactly 5 questions with answers in each language (the same 5, translated); areas served from the delivery places.\n"
                ."6. Suggest a slug only if slug_locked is false.\n"
                ."7. One draft, then reply here in one line saying it was sent.\n\n"
                ."The car's facts:\n".$facts,
        ]);

        AgentRun::create([
            'agent' => 'mkt', 'channel' => $channel, 'owner_id' => $owner?->id, 'message_id' => $message->id,
            'status' => AgentRun::WAITING, 'step' => 'Waiting for their turn', 'heartbeat_at' => now(),
        ]);
    }

    /** The Marketing Manager's way back: send the draft to the ERP. */
    public function tool(): AgentTool
    {
        $text = ['type' => 'string'];
        $faq = ['type' => 'array', 'maxItems' => 10, 'items' => ['type' => 'object', 'properties' => [
            'q_en' => $text, 'a_en' => $text, 'q_ar' => $text, 'a_ar' => $text,
        ], 'required' => ['q_en', 'a_en', 'q_ar', 'a_ar']]];

        return new AgentTool('erp_fare_seo_draft',
            'Send the SEO and GEO draft for one Rent Car Fares car to the ERP, where a person approves it. Only for a car the ERP asked you about (company_id and car_id from that request). Text only: never prices, discounts, phone numbers or links.',
            ['type' => 'object', 'properties' => [
                'company_id' => ['type' => 'integer'], 'car_id' => ['type' => 'integer'],
                'slug' => ['type' => 'string', 'description' => 'Only when the request says slug_locked is false: lowercase words joined by dashes.'],
                'seo_title_en' => $text, 'seo_title_ar' => $text,
                'seo_description_en' => $text, 'seo_description_ar' => $text,
                'focus_keyword' => $text,
                'long_description_en' => $text, 'long_description_ar' => $text,
                'image_alt_en' => $text, 'image_alt_ar' => $text,
                'summary_en' => $text, 'summary_ar' => $text,
                'faq' => $faq,
                'areas_served' => ['type' => 'array', 'items' => $text],
            ], 'required' => ['company_id', 'car_id', 'seo_title_en', 'seo_title_ar', 'seo_description_en', 'seo_description_ar', 'summary_en', 'summary_ar', 'faq']],
            fn (): string => 'Sending the car\'s SEO draft to the ERP',
            function (array $in): string {
                $draft = array_diff_key($in, ['company_id' => true, 'car_id' => true]);
                try {
                    $this->erp->postFareSeoDraft((int) ($in['company_id'] ?? 0), (int) ($in['car_id'] ?? 0), $draft);
                } catch (ErpProblem $problem) {
                    return 'Not sent: '.$problem->getMessage().'.';
                }

                return 'Sent. The draft waits in the ERP for a person to approve.';
            });
    }
}
