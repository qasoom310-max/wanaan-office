<?php

namespace App\Office;

use App\Models\Idea;
use App\Models\Message;
use App\Models\Mission;
use App\Models\User;
use App\Models\WebJob;

/**
 * The chats: the private Secretary chat, the shared Everyone chat, and a private
 * direct chat with each agent ("direct:<agent>"), and the discussion on each IT board
 * request ("idea:<id>") between the owner and the agent who asked.
 */
class Channels
{
    public function __construct(private Team $team) {}

    public function isValid(string $channel): bool
    {
        if (in_array($channel, [Message::SECRETARY, Message::EVERYONE, Message::MANAGERS], true)) {
            return true;
        }

        if (self::ideaId($channel) !== null) {
            return Idea::whereKey(self::ideaId($channel))->exists();
        }

        if (self::webJobId($channel) !== null) {
            return WebJob::whereKey(self::webJobId($channel))->exists();
        }

        if (self::missionId($channel) !== null) {
            return Mission::whereKey(self::missionId($channel))->exists();
        }

        return str_starts_with($channel, 'direct:') && $this->team->exists(substr($channel, 7));
    }

    /**
     * Whether a person may open this chat at all. The managers room is the boss's only;
     * a paused agent's private chat stays readable (history is never lost).
     */
    public function canRead(string $channel, User $user): bool
    {
        return $this->isValid($channel) && (! self::isBossOnly($channel) || $user->isBoss());
    }

    /** The managers room and the mission rooms: the managers' own work, read by the boss only. */
    public static function isBossOnly(string $channel): bool
    {
        return $channel === Message::MANAGERS || self::missionId($channel) !== null;
    }

    /** The mission a room belongs to ("mission:<id>"), or null. */
    public static function missionId(string $channel): ?int
    {
        return preg_match('/^mission:(\d+)$/', $channel, $match) === 1 ? (int) $match[1] : null;
    }

    /** How every car's SEO room name starts. */
    public const FARE_SEO = 'fareseo:';

    /**
     * The Marketing Manager's own work room for one Rent Car Fares car's SEO
     * ("fareseo:<company>:<car>"): kept apart from every chat, with a reduced tool
     * set ({@see Team::toolsFor()}), because it carries text typed in the ERP.
     */
    public static function fareSeo(int $company, int $car): string
    {
        return self::FARE_SEO.$company.':'.$car;
    }

    /** @return array{company: int, car: int}|null */
    public static function fareSeoCar(string $channel): ?array
    {
        return preg_match('/^fareseo:(\d+):(\d+)$/', $channel, $match) === 1 ? ['company' => (int) $match[1], 'car' => (int) $match[2]] : null;
    }

    /** The website request a discussion is about ("web:<id>"), or null. */
    public static function webJobId(string $channel): ?int
    {
        return preg_match('/^web:(\d+)$/', $channel, $match) === 1 ? (int) $match[1] : null;
    }

    public static function idea(int $id): string
    {
        return 'idea:'.$id;
    }

    /** The IT board request a discussion is about, or null when it is another chat. */
    public static function ideaId(string $channel): ?int
    {
        return preg_match('/^idea:(\d+)$/', $channel, $match) === 1 ? (int) $match[1] : null;
    }

    public function direct(string $agent): string
    {
        return 'direct:'.$agent;
    }

    /** The private chat with an agent: the Secretary keeps her own, every other agent its direct chat. */
    public function privateWith(string $agent): string
    {
        return $agent === 'sec' ? Message::SECRETARY : $this->direct($agent);
    }

    /**
     * Who answers a new message: the Secretary in her chat, the agent in its direct
     * chat, and in Everyone the agent mentioned with @, else the Secretary.
     */
    public function answererFor(string $channel, string $text): string
    {
        return match (true) {
            str_starts_with($channel, 'direct:') => substr($channel, 7),
            self::ideaId($channel) !== null => Idea::find(self::ideaId($channel))?->agent ?? 'it',
            self::webJobId($channel) !== null => 'it',
            self::missionId($channel) !== null => Mission::find(self::missionId($channel))?->agent ?? 'sec',
            $channel === Message::EVERYONE => $this->team->mentionedIn($text) ?? 'sec',
            $channel === Message::MANAGERS => $this->team->mentionedIn($text) ?? 'sec',
            default => 'sec',
        };
    }

    public function title(string $channel): string
    {
        return match (true) {
            str_starts_with($channel, 'direct:') => $this->team->label(substr($channel, 7)),
            self::ideaId($channel) !== null => 'IT request: '.(Idea::find(self::ideaId($channel))?->title ?? ''),
            self::webJobId($channel) !== null => 'Website request: '.(WebJob::find(self::webJobId($channel))?->title ?? ''),
            self::missionId($channel) !== null => 'Mission: '.(Mission::find(self::missionId($channel))?->title ?? ''),
            $channel === Message::EVERYONE => 'Everyone',
            $channel === Message::MANAGERS => 'Managers room',
            default => $this->team->label('sec'),
        };
    }
}
