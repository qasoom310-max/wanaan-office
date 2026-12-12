<?php

namespace App\Office;

use App\Jobs\RunAgent;
use App\Models\AgentRun;
use App\Models\Idea;
use App\Models\Message;
use App\Models\MessageFile;
use App\Models\User;
use Illuminate\Http\UploadedFile;

/**
 * Posting to a chat, from the office page or from a connected Claude: the same rules
 * either way. The message is saved first, then the right agent works on it; nothing
 * that happens to the agent can lose a saved message.
 */
class ChatPoster
{
    public function __construct(private Channels $channels, private Team $team) {}

    /**
     * @param  list<UploadedFile>  $files
     * @return array{message: Message, agents: list<string>}
     */
    public function post(User $user, string $channel, string $body, array $files = []): array
    {
        abort_unless($this->channels->canRead($channel, $user), 404);
        // A paused agent's chat stays readable, but it does not answer until switched on.
        if (str_starts_with($channel, 'direct:')) {
            abort_if($this->team->isPaused(substr($channel, 7)), 422, 'This agent is paused. The owner can switch it on in Settings.');
        }
        // Website requests are discussed on the Website work page.
        abort_if(Channels::webJobId($channel) !== null, 404);
        if (($ideaId = Channels::ideaId($channel)) !== null) {
            abort_unless($user->can('owner'), 403);
            abort_unless(Idea::find($ideaId)?->isOpenForDiscussion(), 422, 'This request is already decided.');
        }

        $ownerId = Message::isPrivate($channel) ? $user->id : null;
        $body = trim($body);
        if ($body === '') {
            $body = count($files) === 1 ? 'Sent a file.' : 'Sent '.count($files).' files.';
        }

        $message = Message::create([
            'channel' => $channel,
            'owner_id' => $ownerId,
            'user_id' => $user->id,
            'body' => $body,
        ]);

        foreach ($files as $file) {
            MessageFile::create([
                'message_id' => $message->id,
                'name' => mb_substr($file->getClientOriginalName(), 0, 200),
                // Private disk, random name: only reachable through the chat, after a permission check.
                'path' => $file->store('chat-files/'.now()->format('Y/m'), 'local'),
                'mime' => (string) $file->getMimeType(),
                'size' => (int) $file->getSize(),
            ]);
        }

        $answerer = $this->channels->answererFor($channel, $body);
        $group = in_array($channel, [Message::EVERYONE, Message::MANAGERS], true);
        $meeting = $group && $this->team->mentionedIn($body) === null;

        // A meeting: every agent at work (in the managers room, every manager) reads it
        // and takes its turn, in team order, each seeing what the ones before it said.
        // Paused agents sit it out. Otherwise one agent answers.
        $agents = ! $meeting ? [$answerer] : ($channel === Message::MANAGERS ? $this->team->managers() : $this->team->active());

        foreach (array_values($agents) as $position => $agent) {
            $run = AgentRun::create([
                'agent' => $agent,
                'channel' => $channel,
                'owner_id' => $ownerId,
                'message_id' => $message->id,
                'meeting' => $meeting,
                'status' => $position === 0 ? AgentRun::WORKING : AgentRun::WAITING,
                'step' => $position === 0 ? 'Reading your message' : 'Waiting for their turn',
                'heartbeat_at' => now(),
            ]);

            RunAgent::dispatchAfterResponse($run);
        }

        return ['message' => $message, 'agents' => array_values($agents)];
    }
}
