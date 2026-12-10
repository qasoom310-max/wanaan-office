<?php

namespace App\Http\Controllers;

use App\Models\Fact;
use App\Models\Question;
use App\Office\Erp\ErpProblem;
use App\Office\Seo\SeoClient;
use App\Office\Team;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class QuestionController extends Controller
{
    public function index(Team $team): View
    {
        return view('questions.index', [
            'open' => Question::whereNull('answered_at')->orderBy('id')->get(),
            'answered' => Question::whereNotNull('answered_at')->latest('answered_at')->limit(50)->get(),
            'team' => $team,
        ]);
    }

    /** An answer becomes a fact for the agent that asked. */
    public function answer(Request $request, Question $question, SeoClient $seo): RedirectResponse
    {
        $data = $request->validate(['answer' => ['required', 'string', 'max:2000']]);

        if (! $question->isOpen()) {
            throw ValidationException::withMessages(['answer' => 'This question was already answered.']);
        }

        $answer = trim($data['answer']);
        if ($question->action === Question::OPEN_SEO_PROJECT && strcasecmp($answer, 'Yes') === 0) {
            $answer = $this->openSeoProject($question, $seo);
        }

        DB::transaction(function () use ($question, $answer, $request): void {
            // A double tap answers once.
            if (Question::whereKey($question->id)->lockForUpdate()->value('answered_at') !== null) {
                return;
            }
            $fact = Fact::create([
                'text' => rtrim($question->question, '?').': '.$answer,
                'agents' => [$question->agent],
                'confirmed_by' => $request->user()->id,
            ]);

            $question->update([
                'answer' => $answer,
                'answered_by' => $request->user()->id,
                'answered_at' => now(),
                'fact_id' => $fact->id,
            ]);
        });

        return back()->with('status', $question->action !== null ? $answer : 'Answer saved as a fact.');
    }

    /**
     * The owner said yes: open the project now. A refusal or a failure keeps the
     * question open, with the reason, so the owner can try again or answer No.
     */
    private function openSeoProject(Question $question, SeoClient $seo): string
    {
        $name = (string) ($question->action_data['name'] ?? '');
        $website = (string) ($question->action_data['website'] ?? '');

        try {
            $result = $seo->isConnected() ? $seo->openProject($name, $website) : ['refused' => 'the SEO system is not connected'];
        } catch (ErpProblem $problem) {
            $result = ['refused' => $problem->getMessage()];
        }
        if (isset($result['refused'])) {
            throw ValidationException::withMessages(['answer' => 'Not opened. The SEO system says: "'.rtrim($result['refused'], '.').'". The question stays open: answer No, or try again once it is allowed.']);
        }

        return 'Yes: '.($result['created'] ? 'opened' : 'it already existed as').' project '.$result['id'].' in the SEO system.';
    }
}
