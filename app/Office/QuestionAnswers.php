<?php

namespace App\Office;

use App\Models\Fact;
use App\Models\Question;
use App\Models\User;
use App\Office\Erp\ErpProblem;
use App\Office\Seo\SeoClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The boss answering an agent's question, from the Questions page or from a connected
 * Claude. An answer becomes a fact for the agent that asked.
 */
class QuestionAnswers
{
    public function __construct(private SeoClient $seo) {}

    /**
     * @return string The answer as saved (an action question says what was done).
     *
     * @throws ValidationException When the question is closed or its action was refused.
     */
    public function answer(Question $question, string $answer, User $user): string
    {
        if (! $question->isOpen()) {
            throw ValidationException::withMessages(['answer' => 'This question was already answered.']);
        }

        $answer = trim($answer);
        if ($question->action === Question::OPEN_SEO_PROJECT && strcasecmp($answer, 'Yes') === 0) {
            $answer = $this->openSeoProject($question);
        }

        DB::transaction(function () use ($question, $answer, $user): void {
            // A double tap answers once.
            if (Question::whereKey($question->id)->lockForUpdate()->value('answered_at') !== null) {
                return;
            }
            $fact = Fact::create([
                'text' => rtrim($question->question, '?').': '.$answer,
                'agents' => [$question->agent],
                'confirmed_by' => $user->id,
            ]);

            $question->update([
                'answer' => $answer,
                'answered_by' => $user->id,
                'answered_at' => now(),
                'fact_id' => $fact->id,
            ]);
        });

        return $answer;
    }

    /**
     * The owner said yes: open the project now. A refusal or a failure keeps the
     * question open, with the reason, so the owner can try again or answer No.
     */
    private function openSeoProject(Question $question): string
    {
        $name = (string) ($question->action_data['name'] ?? '');
        $website = (string) ($question->action_data['website'] ?? '');

        try {
            $result = $this->seo->isConnected() ? $this->seo->openProject($name, $website) : ['refused' => 'the SEO system is not connected'];
        } catch (ErpProblem $problem) {
            $result = ['refused' => $problem->getMessage()];
        }
        if (isset($result['refused'])) {
            throw ValidationException::withMessages(['answer' => 'Not opened. The SEO system says: "'.rtrim($result['refused'], '.').'". The question stays open: answer No, or try again once it is allowed.']);
        }

        return 'Yes: '.($result['created'] ? 'opened' : 'it already existed as').' project '.$result['id'].' in the SEO system.';
    }
}
