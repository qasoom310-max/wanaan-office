<?php

namespace App\Http\Controllers;

use App\Models\AgentRun;
use App\Models\Message;
use App\Models\MessageFile;
use App\Models\MessageRead;
use App\Models\Question;
use App\Office\Channels;
use App\Office\Spending;
use App\Office\Team;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What the office page asks for every couple of seconds: new messages in the chats it
 * shows, and what each agent is doing right now.
 */
class StateController extends Controller
{
    public function show(Request $request, Channels $channels, Team $team): JsonResponse
    {
        $user = $request->user();
        $after = (array) $request->query('after', []);

        $messages = [];
        foreach ($after as $channel => $lastId) {
            if (! is_string($channel) || ! $channels->canRead($channel, $user)) {
                continue;
            }
            $messages[$channel] = Message::with(['user', 'files'])->visibleIn($channel, $user)
                ->where('id', '>', (int) $lastId)->orderBy('id')->limit(200)->get()
                ->map(fn (Message $message): array => self::shape($message, $team))->all();
        }

        /** @var array<string, string> $names display name => agent */
        $names = collect(array_keys($team->all()))->mapWithKeys(fn (string $agent): array => [$team->displayName($agent) => $agent])->all();

        // Only runs this person may see: the shared chat's, and their own private ones.
        $runs = AgentRun::whereIn('status', [AgentRun::WAITING, AgentRun::WORKING])
            ->where(fn ($query) => $query->whereNull('owner_id')->orWhere('owner_id', $user->id))
            // What happens in the managers room is the boss's only.
            ->when(! $user->isBoss(), fn ($query) => $query->where('channel', '!=', Message::MANAGERS)->where('channel', 'not like', 'mission:%'))
            ->orderBy('id')->get()
            ->map(fn (AgentRun $run): array => [
                'id' => $run->id,
                'agent' => $run->agent,
                'name' => $team->displayName($run->agent),
                'channel' => $run->channel,
                'step' => $run->step,
                'waiting' => $run->status === AgentRun::WAITING,
                'meeting' => (bool) $run->meeting,
                // A colleague answering shows who asked, so the 3D office can draw the light between them.
                'asked_by' => str_starts_with((string) $run->step, 'Answering ') ? $names[mb_substr((string) $run->step, 10)] ?? null : null,
                'step_number' => $run->step_number,
                'step_total' => $run->step_total,
                'stuck' => $run->isStuck(),
                'seconds' => (int) $run->created_at->diffInSeconds(now()),
            ])->all();

        $payload = ['messages' => $messages, 'runs' => $runs, 'reads' => self::reads($team)];

        // The 3D office also shows each agent's spending and the questions it is waiting on.
        if ($request->boolean('scene')) {
            $payload['scene'] = [
                'spending' => array_map(fn (float $cost): float => round($cost, 2), app(Spending::class)->byAgentThisMonth()),
                'questions' => Question::whereNull('answered_at')->get()->countBy('agent')->all(),
                'hour' => (int) now('Asia/Bahrain')->format('G'),
            ];
        }

        return response()->json($payload);
    }

    /**
     * Who has read the owner's recent messages in the Everyone chat.
     *
     * @return array<int, list<string>>
     */
    public static function reads(Team $team): array
    {
        $ids = Message::where('channel', Message::EVERYONE)->whereNull('agent')->orderByDesc('id')->limit(30)->pluck('id');

        return MessageRead::whereIn('message_id', $ids)->orderBy('id')->get()
            ->groupBy('message_id')
            ->map(fn ($reads): array => $reads->map(fn (MessageRead $read): string => $team->displayName($read->agent))->values()->all())
            ->all();
    }

    /**
     * @return array{id: int, mine: bool, author: string, body: string, at: string, files: list<array{name: string, url: string, image: bool, size: int}>}
     */
    public static function shape(Message $message, Team $team): array
    {
        return [
            'id' => $message->id,
            // The office's own automatic messages (routines) are not "from you".
            'mine' => ! $message->isFromAgent() && $message->user_id !== null,
            'author' => $message->isFromAgent() ? $team->label($message->agent) : ($message->user_id === null ? 'Office (automatic)' : ($message->user?->name ?? 'Someone')),
            'body' => $message->body,
            'at' => $message->created_at->toIso8601String(),
            'files' => $message->files->map(fn (MessageFile $file): array => [
                'name' => $file->name,
                'url' => route('office.file', $file),
                'image' => $file->isImage(),
                'size' => $file->size,
            ])->values()->all(),
        ];
    }
}
