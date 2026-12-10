{{-- How the owner answers a question: a yes/no tap when it carries an action, words otherwise. --}}
<form class="inline-form" method="POST" action="{{ route('questions.answer', $question) }}">
    @csrf
    @if ($question->action === \App\Models\Question::OPEN_SEO_PROJECT)
        <button class="btn" type="submit" name="answer" value="Yes">Yes, open it</button>
        <button class="btn ghost" type="submit" name="answer" value="No">No</button>
    @else
        <input class="field" name="answer" maxlength="2000" placeholder="Your answer" aria-label="Answer to: {{ $question->question }}" required>
        <button class="btn" type="submit">Save as fact</button>
    @endif
</form>
