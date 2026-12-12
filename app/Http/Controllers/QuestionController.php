<?php

namespace App\Http\Controllers;

use App\Models\Question;
use App\Office\QuestionAnswers;
use App\Office\Team;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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

    /** An answer becomes a fact for the agent that asked (see QuestionAnswers). */
    public function answer(Request $request, Question $question, QuestionAnswers $answers): RedirectResponse
    {
        $data = $request->validate(['answer' => ['required', 'string', 'max:2000']]);

        $answer = $answers->answer($question, $data['answer'], $request->user());

        return back()->with('status', $question->action !== null ? $answer : 'Answer saved as a fact.');
    }
}
