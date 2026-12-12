<?php

namespace App\Office\Mcp;

use App\Models\AgentRun;
use App\Models\Fact;
use App\Models\Idea;
use App\Models\Message;
use App\Models\MonthlyReport;
use App\Models\Question;
use App\Models\User;
use App\Models\WebChange;
use App\Models\WebJob;
use App\Office\Channels;
use App\Office\ChatPoster;
use App\Office\QuestionAnswers;
use App\Office\Team;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * What a connected Claude can do in the office, as the owner who connected it. Reading
 * follows the same rules as the office pages; the only things it can change are what
 * the owner can do by hand: write in a chat, and (the boss) answer an agent's question.
 * It cannot approve website changes, decide IT requests, or touch settings and users.
 */
class OfficeMcpTools
{
    public function __construct(
        private Team $team,
        private Channels $channels,
        private ChatPoster $poster,
        private QuestionAnswers $answers,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function definitions(): array
    {
        $read = ['readOnlyHint' => true, 'destructiveHint' => false, 'openWorldHint' => false];
        $write = ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false];
        $chat = ['type' => 'string', 'description' => 'The chat: "secretary", "everyone", "managers" (the boss only), an agent key like "it" for your private chat with that agent, "idea:<id>" for an IT request, or "web:<id>" for a website request.'];

        return [
            $this->tool('office_overview', 'Office overview', 'The team (agents, their names, who is paused, who is working right now) and what is waiting for you: open questions, IT requests, website changes. Start here.', [], [], $read),
            $this->tool('read_chat', 'Read a chat', 'The latest messages of one chat, oldest first, and which agents are still working on an answer in it.', [
                'chat' => $chat,
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'description' => 'How many messages, newest last (default 20).'],
                'before_id' => ['type' => 'integer', 'description' => 'Only messages older than this message id, to page back.'],
            ], ['chat'], $read),
            $this->tool('send_message', 'Write in a chat', 'Write a message in a chat as yourself, exactly as on the office page. The agent answers in the background within a minute or two: read the chat again with read_chat to see the answer. In "everyone" or "managers" without an @mention it starts a meeting where each agent answers in turn.', [
                'chat' => $chat,
                'text' => ['type' => 'string', 'maxLength' => 8000, 'description' => 'The message.'],
            ], ['chat', 'text'], $write),
            $this->tool('list_questions', 'Questions from the agents', 'The questions the agents asked you. Each answer becomes a fact the agent remembers.', [
                'answered' => ['type' => 'boolean', 'description' => 'Also list the 20 latest answered ones (default false).'],
            ], [], $read),
            $this->tool('answer_question', 'Answer a question', 'Answer an agent\'s open question (the boss only). The answer is saved as a fact for that agent. Some questions do something when answered Yes (they say so).', [
                'id' => ['type' => 'integer', 'description' => 'The question id from list_questions.'],
                'answer' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Your answer.'],
            ], ['id', 'answer'], $write),
            $this->tool('list_it_board', 'IT board', 'The requests to IT, by section (waiting for you, writing the requirement, ready to build, being built, done, not now).', [
                'status' => ['type' => 'string', 'enum' => array_keys(Idea::STATUSES), 'description' => 'Only one section.'],
            ], [], $read),
            $this->tool('read_it_request', 'Read an IT request', 'One IT request in full, with the requirement the IT Manager wrote (ready to build from).', [
                'id' => ['type' => 'integer', 'description' => 'The request id from list_it_board.'],
            ], ['id'], $read),
            $this->tool('list_website_work', 'Website work', 'Open website requests and the changes waiting for a check before they go live. Approving is done on the Website work page.', [], [], $read),
            $this->tool('list_facts', 'Facts', 'What the office knows for sure: the facts you and the other owners confirmed.', [
                'search' => ['type' => 'string', 'description' => 'Only facts containing this text.'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'description' => 'How many (default 50, newest first).'],
            ], [], $read),
            $this->tool('list_reports', 'Monthly reports', 'The agents\' monthly reports, newest first.', [], [], $read),
            $this->tool('read_report', 'Read a monthly report', 'One monthly report in full.', [
                'id' => ['type' => 'integer', 'description' => 'The report id from list_reports.'],
            ], ['id'], $read),
        ];
    }

    /**
     * Run a tool. A refusal (not allowed, not found, already answered) comes back as an
     * error result Claude can read, never as a broken connection.
     *
     * @param  array<string, mixed>  $args
     * @return array{content: list<array{type: string, text: string}>, isError: bool}
     */
    public function call(string $name, array $args, User $user): array
    {
        try {
            $result = match ($name) {
                'office_overview' => $this->overview($user),
                'read_chat' => $this->readChat($user, $args),
                'send_message' => $this->sendMessage($user, $args),
                'list_questions' => $this->questions((bool) ($args['answered'] ?? false)),
                'answer_question' => $this->answerQuestion($user, $args),
                'list_it_board' => $this->itBoard(isset($args['status']) ? (string) $args['status'] : null),
                'read_it_request' => $this->itRequest((int) ($args['id'] ?? 0)),
                'list_website_work' => $this->websiteWork(),
                'list_facts' => $this->facts(isset($args['search']) ? (string) $args['search'] : null, (int) ($args['limit'] ?? 50)),
                'list_reports' => $this->reports(),
                'read_report' => $this->report((int) ($args['id'] ?? 0)),
            };
        } catch (ValidationException $refused) {
            return $this->error(collect($refused->errors())->flatten()->first() ?? 'Not accepted.');
        } catch (HttpExceptionInterface $refused) {
            return $this->error(match (true) {
                $refused->getMessage() !== '' => $refused->getMessage(),
                $refused->getStatusCode() === 403 => 'You are not allowed to do that.',
                default => 'Not found, or not yours to read.',
            });
        }

        return ['content' => [['type' => 'text', 'text' => (string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]], 'isError' => false];
    }

    public function exists(string $name): bool
    {
        return in_array($name, array_column($this->definitions(), 'name'), true);
    }

    /** @return array<string, mixed> */
    private function overview(User $user): array
    {
        $working = AgentRun::whereIn('status', [AgentRun::WORKING, AgentRun::WAITING])
            ->where(fn ($query) => $query->whereNull('owner_id')->orWhere('owner_id', $user->id))
            ->get()->groupBy('agent');

        $agents = [];
        foreach ($this->team->all() as $key => $agent) {
            $run = $working->get($key)?->first();
            $agents[] = [
                'key' => $key,
                'name' => $this->team->displayName($key),
                'title' => $agent['title'],
                'team' => $agent['team'],
                'manager' => $this->team->isManager($key),
                'paused' => $this->team->isPaused($key),
                'working_now' => $run !== null ? ['chat' => $run->channel, 'step' => $run->step] : null,
            ];
        }

        return [
            'office' => config('office.company.office_name'),
            'you' => ['name' => $user->name, 'boss' => $user->isBoss()],
            'agents' => $agents,
            'waiting_for_you' => [
                'open_questions' => Question::whereNull('answered_at')->count(),
                'it_requests_waiting' => Idea::where('status', 'wait')->count(),
                'website_changes_to_check' => WebChange::awaitingCheck()->count(),
                'website_requests_open' => WebJob::whereIn('status', WebJob::OPEN)->count(),
            ],
            'office_page' => url('/'),
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function readChat(User $user, array $args): array
    {
        $channel = $this->channelFrom((string) ($args['chat'] ?? ''));
        abort_unless($this->channels->canRead($channel, $user), 404, 'No such chat, or it is not yours to read.');

        $limit = max(1, min(50, (int) ($args['limit'] ?? 20)));
        $messages = Message::visibleIn($channel, $user)->with(['user', 'files'])
            ->when(isset($args['before_id']), fn ($query) => $query->where('id', '<', (int) $args['before_id']))
            ->orderByDesc('id')->limit($limit)->get()->reverse()->values();

        $ownerId = Message::isPrivate($channel) ? $user->id : null;
        $working = AgentRun::where('channel', $channel)->where('owner_id', $ownerId)
            ->whereIn('status', [AgentRun::WORKING, AgentRun::WAITING])->orderBy('id')->get();

        return [
            'chat' => $channel,
            'title' => $this->channels->title($channel),
            'messages' => $messages->map(fn (Message $message): array => [
                'id' => $message->id,
                'from' => $message->isFromAgent()
                    ? ($this->team->exists($message->agent) ? $this->team->label($message->agent) : $message->agent)
                    : ($message->user?->name ?? 'Someone'),
                'at' => $message->created_at?->toIso8601String(),
                'text' => $message->body,
                'files' => $message->files->pluck('name')->all(),
            ])->all(),
            'still_working' => $working->map(fn (AgentRun $run): array => [
                'agent' => $this->team->exists($run->agent) ? $this->team->label($run->agent) : $run->agent,
                'step' => $run->step,
            ])->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function sendMessage(User $user, array $args): array
    {
        $channel = $this->channelFrom((string) ($args['chat'] ?? ''));
        $text = trim((string) ($args['text'] ?? ''));
        if ($text === '' || mb_strlen($text) > 8000) {
            throw ValidationException::withMessages(['text' => 'Write a message of up to 8000 characters.']);
        }

        $posted = $this->poster->post($user, $channel, $text);

        return [
            'sent' => true,
            'message_id' => $posted['message']->id,
            'chat' => $channel,
            'answering' => array_map(fn (string $agent): string => $this->team->label($agent), $posted['agents']),
            'next' => 'The answer comes in the background. Read this chat again with read_chat in a minute.',
        ];
    }

    /** @return array<string, mixed> */
    private function questions(bool $withAnswered): array
    {
        $open = Question::whereNull('answered_at')->orderBy('id')->get()->map(fn (Question $question): array => [
            'id' => $question->id,
            'from' => $this->label($question->agent),
            'question' => $question->question,
            'why' => $question->why,
            'asked' => $question->created_at?->toIso8601String(),
            'note' => $question->action === Question::OPEN_SEO_PROJECT ? 'Answering "Yes" opens this project in the SEO system.' : null,
        ])->all();

        $result = ['open' => $open];
        if ($withAnswered) {
            $result['answered'] = Question::whereNotNull('answered_at')->latest('answered_at')->limit(20)->get()->map(fn (Question $question): array => [
                'id' => $question->id,
                'from' => $this->label($question->agent),
                'question' => $question->question,
                'answer' => $question->answer,
                'answered' => $question->answered_at?->toIso8601String(),
            ])->all();
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function answerQuestion(User $user, array $args): array
    {
        abort_unless($user->isBoss(), 403, 'Only the boss answers the agents\' questions.');
        $question = Question::find((int) ($args['id'] ?? 0));
        abort_if($question === null, 404, 'No question with that id.');
        $answer = trim((string) ($args['answer'] ?? ''));
        if ($answer === '' || mb_strlen($answer) > 2000) {
            throw ValidationException::withMessages(['answer' => 'Write an answer of up to 2000 characters.']);
        }

        return ['saved' => true, 'answer' => $this->answers->answer($question, $answer, $user), 'agent' => $this->label($question->agent)];
    }

    /** @return array<string, mixed> */
    private function itBoard(?string $status): array
    {
        abort_if($status !== null && ! array_key_exists($status, Idea::STATUSES), 404, 'No such section.');

        return [
            'sections' => collect(Idea::STATUSES)
                ->when($status !== null, fn ($sections) => $sections->only([$status]))
                ->map(fn (string $label, string $key): array => [
                    'section' => $label,
                    'requests' => Idea::where('status', $key)->orderBy('id')->get()->map(fn (Idea $idea): array => [
                        'id' => $idea->id,
                        'title' => $idea->title,
                        'asked_by' => $this->label($idea->agent),
                        'size' => $idea->size,
                        'why' => Str::limit($idea->why, 600),
                        'note' => $idea->note,
                        'requirement_written' => $idea->requirement !== null,
                    ])->all(),
                ])->values()->all(),
            'decide_on' => url('it'),
        ];
    }

    /** @return array<string, mixed> */
    private function itRequest(int $id): array
    {
        $idea = Idea::find($id);
        abort_if($idea === null, 404, 'No IT request with that id.');

        return [
            'id' => $idea->id,
            'title' => $idea->title,
            'status' => Idea::STATUSES[$idea->status] ?? $idea->status,
            'asked_by' => $this->label($idea->agent),
            'size' => $idea->size,
            'why' => $idea->why,
            'note' => $idea->note,
            'your_reason_sent_back' => $idea->owner_reason,
            'requirement' => $idea->requirement,
            'for_claude_code' => $idea->requirement !== null ? $idea->forClaudeCode() : null,
            'discussion_chat' => Channels::idea($idea->id),
        ];
    }

    /** @return array<string, mixed> */
    private function websiteWork(): array
    {
        return [
            'open_requests' => WebJob::whereIn('status', WebJob::OPEN)->with('user')->orderBy('id')->get()->map(fn (WebJob $job): array => [
                'id' => $job->id,
                'title' => $job->title,
                'status' => WebJob::STATUSES[$job->status] ?? $job->status,
                'asked_by' => $job->agent !== null ? $this->label($job->agent) : ($job->user?->name ?? 'Someone'),
                'page' => $job->page,
                'details' => Str::limit($job->details, 800),
                'it_reason' => $job->it_reason,
                'discussion_chat' => $job->channel(),
            ])->all(),
            'changes_to_check' => WebChange::with('job')->awaitingCheck()->orderBy('id')->get()->map(fn (WebChange $change): array => [
                'id' => $change->id,
                'request_id' => $change->web_job_id,
                'request' => $change->job?->title,
                'kind' => WebChange::KINDS[$change->kind] ?? $change->kind,
                'page' => $change->wp_title,
                'link' => $change->wp_link,
                'why_it_needs_a_check' => $change->why_approval,
                'before' => Str::limit((string) json_encode($change->before, JSON_UNESCAPED_UNICODE), 1500),
                'after' => Str::limit((string) json_encode($change->after, JSON_UNESCAPED_UNICODE), 1500),
            ])->all(),
            'approve_on' => url('website'),
        ];
    }

    /** @return array<string, mixed> */
    private function facts(?string $search, int $limit): array
    {
        return [
            'facts' => Fact::with('confirmer')
                ->when($search !== null && trim($search) !== '', fn ($query) => $query->where('text', 'like', '%'.addcslashes(trim((string) $search), '%_\\').'%'))
                ->latest('id')->limit(max(1, min(200, $limit)))->get()->map(fn (Fact $fact): array => [
                    'id' => $fact->id,
                    'text' => $fact->text,
                    'for' => $fact->agents === null ? 'everyone' : array_map(fn (string $agent): string => $this->label($agent), (array) $fact->agents),
                    'confirmed_by' => $fact->confirmer?->name,
                    'at' => $fact->created_at?->toIso8601String(),
                ])->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function reports(): array
    {
        return [
            'reports' => MonthlyReport::orderByDesc('month')->orderBy('agent')->limit(60)->get()->map(fn (MonthlyReport $report): array => [
                'id' => $report->id,
                'agent' => $this->label($report->agent),
                'month' => $report->monthName(),
                'title' => $report->title,
            ])->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function report(int $id): array
    {
        $report = MonthlyReport::find($id);
        abort_if($report === null, 404, 'No report with that id.');

        return [
            'id' => $report->id,
            'agent' => $this->label($report->agent),
            'month' => $report->monthName(),
            'title' => $report->title,
            'body' => Str::limit($report->body, 60000),
        ];
    }

    /** "it" means your private chat with the IT agent; a full chat name stays as it is. */
    private function channelFrom(string $chat): string
    {
        $chat = trim($chat);

        return ! $this->channels->isValid($chat) && $this->team->exists($chat) ? $this->channels->privateWith($chat) : $chat;
    }

    private function label(string $agent): string
    {
        return $this->team->exists($agent) ? $this->team->label($agent) : $agent;
    }

    /**
     * @param  array<string, mixed>  $properties
     * @param  list<string>  $required
     * @param  array<string, bool>  $annotations
     * @return array<string, mixed>
     */
    private function tool(string $name, string $title, string $description, array $properties, array $required, array $annotations): array
    {
        $schema = ['type' => 'object', 'properties' => (object) $properties];
        if ($required !== []) {
            $schema['required'] = $required;
        }

        return ['name' => $name, 'title' => $title, 'description' => $description, 'inputSchema' => $schema, 'annotations' => ['title' => $title] + $annotations];
    }

    /** @return array{content: list<array{type: string, text: string}>, isError: bool} */
    private function error(string $message): array
    {
        return ['content' => [['type' => 'text', 'text' => $message]], 'isError' => true];
    }
}
