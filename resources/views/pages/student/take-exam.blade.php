<?php

use App\Ai\Agents\AutoGraderAgent;
use App\Ai\Agents\HintAgent;
use App\Ai\ResolvedProviders;
use App\Enums\QuestionType;
use App\Events\AttemptSubmittedEvent;
use App\Jobs\GenerateAttemptEmbeddingJob;
use App\Models\Attempt;
use App\Models\Exam;
use App\Services\AnswerGrader;
use App\Services\CodeRunner;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Ai\Streaming\Events\TextDelta;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('Take Exam')] class extends Component {
    public Exam $exam;
    public ?Attempt $attempt = null;

    /**
     * Answers keyed by question ID.
     * Shape: { value: string, flagged: bool }
     * After AI grading: { value, flagged, ai_graded, ai_score, ai_explanation, ai_suggestion, raw_answer }
     *
     * @var array<int|string, array<string, mixed>>
     */
    public array $answers = [];

    /** @var array<int|string, string> */
    public array $hints = [];

    public bool $timedOut = false;

    /** Questions still waiting for the online compiler / AI after the exam was saved. @var array<int, int> */
    #[Locked]
    public array $slowQueue = [];

    #[Locked]
    public ?string $resultsUrl = null;

    #[Locked]
    public bool $submitting = false;

    /** Last "Run code" result per coding question. @var array<int|string, array<string, mixed>> */
    public array $runResults = [];

    #[Url(as: 'preview', except: false)]
    public bool $isPreview = false;

    /** 'all' | 'flagged' */
    public string $filter = 'all';

    public function mount(): void
    {
        if ($this->isPreview) {
            // Only the exam's owner may preview
            abort_unless(auth()->id() === $this->exam->user_id, 403);
        } else {
            abort_unless($this->exam->isPublished(), 404);
        }

        if (! $this->isPreview) {
            $this->attempt = auth()->user()->attempts()
                ->where('exam_id', $this->exam->id)
                ->whereNull('completed_at')
                ->latest()
                ->first();

            if (! $this->attempt) {
                $this->attempt = auth()->user()->attempts()->create([
                    'exam_id'    => $this->exam->id,
                    'started_at' => now(),
                ]);
            }

            $this->answers = $this->attempt->answers ?? [];
        }

        $this->normalizeAnswers();
    }

    /**
     * Ensure every question slot uses the canonical { value, flagged } shape.
     * Handles three legacy cases:
     *   1. Slot missing entirely (new exam)
     *   2. Slot is a plain string (legacy attempt)
     *   3. Slot is an AI-graded array without the 'value' key (legacy AI-graded)
     */
    private function normalizeAnswers(): void
    {
        foreach ($this->exam->questions as $question) {
            $id  = $question->id;
            $raw = $this->answers[$id] ?? null;

            if ($raw === null) {
                $this->answers[$id] = ['value' => '', 'flagged' => false];
            } elseif (! is_array($raw)) {
                $this->answers[$id] = ['value' => $raw, 'flagged' => false];
            } elseif (! array_key_exists('value', $raw)) {
                // Old AI-graded shape: { raw_answer, ai_score, ... } — lift raw_answer into value
                $this->answers[$id] = array_merge(['value' => $raw['raw_answer'] ?? '', 'flagged' => false], $raw);
            }
            // Otherwise already in new shape — leave as-is

            // Coding questions remember which language the student picked.
            if ($question->type === QuestionType::Coding) {
                $languages = $question->codingConfig()['languages'] ?? ['python'];

                if (! in_array($this->answers[$id]['language'] ?? '', $languages, true)) {
                    $this->answers[$id]['language'] = $languages[0] ?? 'python';
                }
            }
        }
    }

    /**
     * Seconds remaining based on server time — cannot be spoofed by the client.
     * Returns 0 when the exam has no time limit.
     */
    #[Computed]
    public function timeRemaining(): int
    {
        if (! $this->exam->time_limit || ! $this->attempt) {
            return 0;
        }

        $elapsed = (int) $this->attempt->started_at->diffInSeconds(now(), absolute: true);
        $limit   = $this->exam->time_limit * 60;

        return max(0, $limit - $elapsed);
    }

    /**
     * Called by the Alpine ticker every second once the client countdown hits zero.
     * Validates real server-side elapsed time before auto-submitting.
     */
    public function checkTimer(): void
    {
        if (! $this->exam->time_limit) {
            return;
        }

        if ($this->timeRemaining <= 0) {
            $this->timedOut = true;
            $this->completeExam('timeout');
        }
    }

    /**
     * Toggle the flagged state for a question and auto-save to the database.
     * Also acts as an auto-save for the current answer value.
     */
    public function toggleFlag(int $questionId): void
    {
        if (! isset($this->answers[$questionId])) {
            $this->answers[$questionId] = ['value' => '', 'flagged' => true];
        } else {
            $this->answers[$questionId]['flagged'] = ! ($this->answers[$questionId]['flagged'] ?? false);
        }

        $this->attempt->update(['answers' => $this->answers]);
    }

    public function streamHint(int $questionId): void
    {
        if (Cache::has('ai_budget_exceeded:'.auth()->id()) ||
            ! RateLimiter::attempt('ai:'.auth()->id(), config('ai.rate_limit.per_minute', 30), fn () => true)) {
            $this->hints[$questionId] = 'AI is temporarily unavailable. Please try again later.';

            return;
        }

        $question = $this->exam->questions->firstWhere('id', $questionId);

        if (! $question) {
            return;
        }

        $this->hints[$questionId] = '';

        $answerData    = $this->answers[$questionId] ?? null;
        $currentAnswer = is_array($answerData) ? ($answerData['value'] ?? '') : ($answerData ?? '');

        try {
            $stream = (new HintAgent($question->question))
                ->stream(
                    $currentAnswer ?: 'I have not answered yet.',
                    provider: ResolvedProviders::list(),
                );

            foreach ($stream as $event) {
                if ($event instanceof TextDelta) {
                    $this->hints[$questionId] .= $event->delta;
                    $this->stream(to: "hint-{$questionId}", content: $event->delta);
                }
            }
        } catch (\Throwable $e) {
            logger()->warning('Hint streaming failed', ['error' => $e->getMessage()]);
            $this->hints[$questionId] = 'Hint unavailable — AI provider could not be reached. Please try again later.';
            $this->stream(to: "hint-{$questionId}", content: $this->hints[$questionId]);
        }
    }

    /**
     * "Run code" button for coding questions. The code is executed on the online compiler,
     * never on this website.
     */
    public function runCode(int $questionId, string $stdin = ''): void
    {
        $question = $this->exam->questions->firstWhere('id', $questionId);

        if (! $question || $question->type !== QuestionType::Coding) {
            return;
        }

        $config = $question->codingConfig();
        $language = (string) ($this->answers[$questionId]['language'] ?? '');
        $code = AnswerGrader::valueOf($this->answers[$questionId] ?? null);

        if (! in_array($language, $config['languages'], true) || $language === 'html') {
            return;
        }

        $fail = fn (string $message): array => [
            'ok' => false, 'status' => '', 'stdout' => '', 'stderr' => '', 'time' => null, 'error' => $message,
        ];

        if (trim($code) === '') {
            $this->runResults[$questionId] = $fail('Write some code first, then press Run.');

            return;
        }

        if (mb_strlen($code) > config('coding.max_code_length', 20000)) {
            $this->runResults[$questionId] = $fail('Your code is too long to run.');

            return;
        }

        if (! RateLimiter::attempt('code-run:'.auth()->id(), config('coding.runs_per_minute', 10), fn () => true)) {
            $this->runResults[$questionId] = $fail('You are running code too fast. Wait a few seconds and try again.');

            return;
        }

        $this->runResults[$questionId] = app(CodeRunner::class)->run($language, $code, mb_substr($stdin, 0, 2000));
    }

    public function submitExam(): void
    {
        $this->completeExam('manual');
    }

    /**
     * Automatically submit when the browser tab or window loses focus.
     */
    public function submitForTabSwitch(): void
    {
        $this->completeExam('tab_switch');
    }

    /**
     * Save the attempt. If the live database has not received the newest column
     * (submission_reason) yet, save again without it instead of failing the whole submit.
     *
     * @param  array<string, mixed>  $data
     */
    private function saveAttempt(array $data): void
    {
        try {
            $this->attempt->update($data);
        } catch (\Throwable $e) {
            if (! array_key_exists('submission_reason', $data)) {
                throw $e;
            }

            logger()->warning('Saving with submission_reason failed, retrying without it', ['error' => $e->getMessage()]);

            unset($data['submission_reason']);
            $this->attempt->refresh();
            $this->attempt->update($data);
        }
    }

    /**
     * Shared submission flow for manual, timeout and tab-switch submissions.
     */
    private function completeExam(string $reason): void
    {
        // Block submission in preview mode.
        if ($this->isPreview || ! $this->attempt) {
            return;
        }

        // Refresh status in case another request has already submitted it.
        $this->attempt->refresh();

        if ($this->attempt->isCompleted()) {
            $this->redirect(
                route('student.attempts.results', $this->attempt),
                navigate: true
            );

            return;
        }

        // Validate only manual submissions; automatic submissions may be partial.
        if ($reason === 'manual') {
            $this->validate([
                'answers'           => 'array',
                'answers.*.value'    => 'nullable|string|max:20000',
                'answers.*.flagged'  => 'nullable|boolean',
                'answers.*.language' => 'nullable|string|max:20',
            ]);
        }

        $questions = $this->exam->questions;
        $correct = 0;
        $grader = app(AnswerGrader::class);
        $slow = []; // answers that need the online compiler or the AI: checked AFTER the exam is saved

        // ── Phase 1: instant marking (no internet) ──
        foreach ($questions as $question) {
            try {
                $answerData = $this->answers[$question->id] ?? null;
                $given = AnswerGrader::valueOf($answerData);
                $flagged = is_array($answerData) && ($answerData['flagged'] ?? false);
                $language = is_array($answerData) ? (string) ($answerData['language'] ?? '') : '';

                // Keep ONLY what the student typed – grading fields are added by the server,
                // so nobody can fake a score from the browser.
                $this->answers[$question->id] = ['value' => $given, 'flagged' => (bool) $flagged];

                if ($question->type === QuestionType::Coding) {
                    $this->answers[$question->id]['language'] = $language;
                }

                if (trim($given) === '') {
                    continue;
                }

                if ($question->type === QuestionType::Coding) {
                    $config = $question->codingConfig();

                    if (! in_array($language, $config['languages'], true)) {
                        continue;
                    }

                    if ($language === 'html') {
                        if ($grader->htmlMatches($given, $config['html_reference'])) {
                            $correct++;
                        }
                    } else {
                        $slow[] = [$question, $given, $language, (bool) $flagged];
                    }

                    continue;
                }

                if ($grader->matches($given, (string) $question->correct_answer, $question->type === QuestionType::ShortAnswer)) {
                    $correct++;

                    continue;
                }

                if ($question->type === QuestionType::ShortAnswer) {
                    $slow[] = [$question, $given, $language, (bool) $flagged];
                }
            } catch (\Throwable $e) {
                logger()->warning('Grading failed for a question', ['question' => $question->id, 'error' => $e->getMessage()]);
            }
        }

        $total = $questions->count();
        $scoreOf = fn (int|float $c): int => $total > 0 ? (int) round(($c / $total) * 100) : 0;

        // Save the submission straight away, so it can never be lost.
        $this->saveAttempt([
            'answers'           => $this->answers,
            'score'             => $scoreOf($correct),
            'completed_at'      => now(),
            'submission_reason' => $reason,
        ]);

        if ($reason === 'timeout') {
            $this->dispatch(
                'toast',
                variant: 'warning',
                heading: "Time's up",
                text: 'Your exam has been automatically submitted.'
            );
        } elseif ($reason === 'tab_switch') {
            $this->dispatch(
                'toast',
                variant: 'danger',
                heading: 'Exam submitted',
                text: 'Your exam was automatically submitted because you switched tabs or windows.'
            );
        }

        // The slow work (online compiler, AI marking, background extras) now runs in small
        // separate steps from the "Submitting…" screen. The browser moves on to the results
        // page after at most ~45 seconds, whatever happens.
        $this->slowQueue = array_map(fn (array $item): int => $item[0]->id, $slow);
        $this->resultsUrl = route('student.attempts.results', $this->attempt);
        $this->submitting = true;
    }

    /**
     * Called again and again by the "Submitting…" screen. Handles ONE slow answer per call.
     * Returns true while there is more to do.
     */
    public function gradeNext(): bool
    {
        if (! $this->submitting || ! $this->attempt || ! $this->attempt->isCompleted()) {
            return false;
        }

        if ($this->slowQueue !== []) {
            $questionId = array_shift($this->slowQueue);
            $question = $this->exam->questions->firstWhere('id', $questionId);

            if ($question) {
                try {
                    $this->gradeSlowAnswer($question);
                } catch (\Throwable $e) {
                    logger()->warning('Slow grading failed', ['question' => $questionId, 'error' => $e->getMessage()]);
                }
            }

            return true;
        }

        // Nice-to-have extras. If one fails or is slow, the result is already safe.
        try {
            GenerateAttemptEmbeddingJob::dispatch($this->attempt)->onConnection('database');
        } catch (\Throwable $e) {
            logger()->warning('Embedding job could not be queued', ['error' => $e->getMessage()]);
        }

        try {
            if (config('broadcasting.default') === 'reverb') {
                AttemptSubmittedEvent::dispatch(
                    $this->exam->id,
                    $this->exam->attempts()->completed()->count(),
                    auth()->user()->name,
                );
            }
        } catch (\Throwable $e) {
            logger()->warning('Live counter failed', ['error' => $e->getMessage()]);
        }

        $this->submitting = false;

        return false;
    }

    private function gradeSlowAnswer(\App\Models\Question $question): void
    {
        $grader = app(AnswerGrader::class);
        $answer = $this->answers[$question->id] ?? [];
        $given = AnswerGrader::valueOf($answer);
        $flagged = (bool) ($answer['flagged'] ?? false);
        $language = (string) ($answer['language'] ?? '');

        if (trim($given) === '') {
            return;
        }

        if ($question->type === QuestionType::Coding) {
            $config = $question->codingConfig();

            if (! in_array($language, $config['languages'], true) || $language === 'html') {
                return;
            }

            $this->answers[$question->id]['coding'] = app(CodeRunner::class)
                ->grade($language, $given, $config['tests'], $grader, microtime(true) + 25, $config['output_mode']);
        } else {
            $result = (new AutoGraderAgent(
                $question->question,
                $question->correct_answer
            ))->prompt(
                $given,
                provider: ResolvedProviders::list()
            );

            $this->answers[$question->id] = [
                'value'          => $given,
                'flagged'        => $flagged,
                'raw_answer'     => $given,
                'ai_score'       => $result['score'],
                'ai_explanation' => $result['explanation'],
                'ai_suggestion'  => $result['suggestion'],
                'ai_graded'      => true,
            ];
        }

        // Re-count the score from scratch, so it is always consistent.
        $correct = 0;

        foreach ($this->exam->questions as $q) {
            if ($grader->isCorrect($q, $this->answers[$q->id] ?? null)) {
                $correct++;
            }
        }

        $total = $this->exam->questions->count();

        $this->saveAttempt([
            'answers' => $this->answers,
            'score'   => $total > 0 ? (int) round(($correct / $total) * 100) : 0,
        ]);
    }

    #[Computed]
    public function questions(): \Illuminate\Database\Eloquent\Collection
    {
        return $this->exam->questions;
    }

    #[Computed]
    public function filteredQuestions(): \Illuminate\Database\Eloquent\Collection
    {
        if ($this->filter === 'flagged') {
            return $this->questions->filter(
                fn ($q) => $this->answers[$q->id]['flagged'] ?? false
            )->values();
        }

        return $this->questions;
    }

    #[Computed]
    public function flaggedCount(): int
    {
        return collect($this->answers)->filter(fn ($a) => $a['flagged'] ?? false)->count();
    }
}; ?>

<div
    class="mx-auto max-w-3xl flex flex-col gap-6"
    @if (! $isPreview)
        x-data="{
            violationSubmitted: false,
            submitForViolation() {
                if (this.violationSubmitted) return;

                this.violationSubmitted = true;
                $wire.submitForTabSwitch();
            },
            init() {
                document.addEventListener('visibilitychange', () => {
                    if (document.hidden) {
                        this.submitForViolation();
                    }
                });

                window.addEventListener('blur', () => {
                    // Clicking inside the code preview box is allowed (it is our own sandbox).
                    setTimeout(() => {
                        if (document.activeElement && document.activeElement.tagName === 'IFRAME') return;
                        this.submitForViolation();
                    }, 0);
                });
            }
        }"
    @endif
>
    @if ($isPreview)
        <flux:callout variant="warning" icon="eye">
            <flux:callout.heading>Preview Mode</flux:callout.heading>
            <flux:callout.text>You are previewing this exam as a teacher. Answers cannot be submitted.</flux:callout.text>
            <x-slot name="actions">
                <flux:button
                    size="sm"
                    variant="ghost"
                    :href="route('teacher.exams.questions', $exam)"
                    wire:navigate
                >
                    End Preview
                </flux:button>
            </x-slot>
        </flux:callout>
    @endif

    <div class="flex items-center justify-between">
        <div>
            <flux:heading size="xl">{{ $exam->title }}</flux:heading>
            <div class="flex items-center gap-3 mt-1">
                <flux:text>{{ $this->questions->count() }} questions</flux:text>
                @if ($exam->time_limit)
                    <flux:text>• {{ $exam->time_limit }} minute limit</flux:text>
                @endif
            </div>
        </div>
        <flux:button variant="ghost" :href="route('student.dashboard')" wire:navigate>Exit</flux:button>
    </div>

    {{-- ── Countdown Timer ── --}}
    @if ($exam->time_limit)
        <div
            x-data="{
                seconds: {{ $this->timeRemaining }},
                expired: false,
                get minutes() { return Math.floor(this.seconds / 60) },
                get secs()    { return String(this.seconds % 60).padStart(2, '0') },
                get isWarning() { return this.seconds <= 300 && this.seconds > 60 },
                get isDanger()  { return this.seconds <= 60 && !this.expired },
                init() {
                    if (this.seconds <= 0) { this.expired = true; $wire.checkTimer(); return; }
                    const tick = setInterval(() => {
                        if (this.seconds > 0) { this.seconds--; }
                        else { clearInterval(tick); this.expired = true; $wire.checkTimer(); }
                    }, 1000);
                }
            }"
            class="bento-flat py-3 px-4 flex items-center justify-between transition-colors duration-300"
            :class="{
                'border-amber-300 bg-amber-50': isWarning,
                'border-red-300 bg-red-50 animate-pulse': isDanger,
                'border-red-400 bg-red-100': expired
            }"
        >
            <div class="flex items-center gap-2">
                <svg xmlns="http://www.w3.org/2000/svg" class="size-4 shrink-0"
                    :class="{ 'text-amber-600': isWarning, 'text-red-600': isDanger || expired, 'text-charcoal-600': !isWarning && !isDanger && !expired }"
                    fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
                </svg>
                <span class="text-sm font-medium"
                    :class="{ 'text-amber-800': isWarning, 'text-red-800': isDanger || expired, 'text-charcoal-600': !isWarning && !isDanger && !expired }"
                    x-text="expired ? 'Time\'s up — submitting…' : 'Time Remaining'"></span>
            </div>
            <span class="font-mono text-lg font-bold tabular-nums"
                :class="{ 'text-amber-700': isWarning, 'text-red-700': isDanger || expired, 'text-charcoal-900': !isWarning && !isDanger && !expired }"
                x-text="expired ? '0:00' : `${minutes}:${secs}`"></span>
        </div>

        <div x-data="{ seconds: {{ $this->timeRemaining }} }" x-init="setInterval(() => { if (seconds > 0) seconds-- }, 1000)"
            x-show="seconds <= 300 && seconds > 60" x-cloak
            class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 flex items-center gap-2">
            <svg xmlns="http://www.w3.org/2000/svg" class="size-4 shrink-0 text-amber-600" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126ZM12 15.75h.007v.008H12v-.008Z" />
            </svg>
            <strong>5 minutes remaining</strong> — please start wrapping up.
        </div>

        <div x-data="{ seconds: {{ $this->timeRemaining }} }" x-init="setInterval(() => { if (seconds > 0) seconds-- }, 1000)"
            x-show="seconds <= 60 && seconds > 0" x-cloak
            class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 flex items-center gap-2">
            <svg xmlns="http://www.w3.org/2000/svg" class="size-4 shrink-0 text-red-600" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126ZM12 15.75h.007v.008H12v-.008Z" />
            </svg>
            <strong>Less than 1 minute remaining!</strong> Your exam will be submitted automatically.
        </div>
    @endif

    @if ($exam->description)
        <flux:callout icon="information-circle">{{ $exam->description }}</flux:callout>
    @endif

    {{-- ── Filter tabs ── --}}
    <div class="flex items-center gap-1 border-b border-gray-200">
        <button
            wire:click="$set('filter', 'all')"
            class="px-4 py-2 text-sm font-medium transition-colors border-b-2 -mb-px"
            :class="'{{ $filter }}' === 'all'
                ? 'border-teal-600 text-teal-700'
                : 'border-transparent text-charcoal-600 hover:text-charcoal-900'"
        >
            All Questions
            <span class="ml-1.5 inline-flex items-center justify-center rounded-full bg-gray-100 px-2 py-0.5 text-xs text-charcoal-600">
                {{ $this->questions->count() }}
            </span>
        </button>
        <button
            wire:click="$set('filter', 'flagged')"
            class="px-4 py-2 text-sm font-medium transition-colors border-b-2 -mb-px flex items-center gap-1.5"
            :class="'{{ $filter }}' === 'flagged'
                ? 'border-teal-600 text-teal-700'
                : 'border-transparent text-charcoal-600 hover:text-charcoal-900'"
        >
            <svg xmlns="http://www.w3.org/2000/svg" class="size-3.5" fill="{{ $this->flaggedCount > 0 ? 'currentColor' : 'none' }}" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" d="M17.593 3.322c1.1.128 1.907 1.077 1.907 2.185V21L12 17.25 4.5 21V5.507c0-1.108.806-2.057 1.907-2.185a48.507 48.507 0 0 1 11.186 0Z" />
            </svg>
            Review Later
            @if ($this->flaggedCount > 0)
                <span class="inline-flex items-center justify-center rounded-full bg-teal-100 px-2 py-0.5 text-xs font-semibold text-teal-700">
                    {{ $this->flaggedCount }}
                </span>
            @endif
        </button>
    </div>

    {{-- ── Empty state for flagged filter ── --}}
    @if ($filter === 'flagged' && $this->flaggedCount === 0)
        <div class="bento-flat text-center py-10 space-y-2">
            <svg xmlns="http://www.w3.org/2000/svg" class="size-8 mx-auto text-charcoal-400" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" d="M17.593 3.322c1.1.128 1.907 1.077 1.907 2.185V21L12 17.25 4.5 21V5.507c0-1.108.806-2.057 1.907-2.185a48.507 48.507 0 0 1 11.186 0Z" />
            </svg>
            <flux:text>No questions flagged for review yet.</flux:text>
            <flux:text class="text-sm">Click the bookmark icon on any question to flag it.</flux:text>
        </div>
    @endif

    <form wire:submit="submitExam" class="space-y-4">
        @foreach ($this->filteredQuestions as $index => $question)
            @php $isFlagged = $answers[$question->id]['flagged'] ?? false; @endphp
            <div
                class="bento-flat space-y-4 transition-colors duration-150"
                style="{{ $isFlagged ? 'border-color: #5EEAD4; background-color: #F0FDFA;' : '' }}"
                wire:key="q-{{ $question->id }}"
            >
                <div style="display:flex; align-items:flex-start; gap:.75rem;">
                    <span style="display:inline-flex; align-items:center; justify-content:center; min-width:1.75rem; height:1.75rem; border-radius:8px; background:#F0FDFA; color:#0F766E; font-size:.75rem; font-weight:700; flex-shrink:0; margin-top:1px;">
                        {{ $loop->index + 1 }}
                    </span>
                    <flux:heading style="flex:1; padding-top:2px;">{{ $question->question }}</flux:heading>

                    {{-- Bookmark / flag button --}}
                    <button
                        type="button"
                        wire:click="toggleFlag({{ $question->id }})"
                        wire:loading.attr="disabled"
                        wire:target="toggleFlag({{ $question->id }})"
                        title="{{ $isFlagged ? 'Remove flag' : 'Flag for review' }}"
                        class="shrink-0 mt-0.5 p-1 rounded-md transition-colors {{ $isFlagged ? 'text-teal-600 hover:text-teal-800' : 'text-charcoal-400 hover:text-charcoal-700' }}"
                    >
                        <svg xmlns="http://www.w3.org/2000/svg" class="size-5" fill="{{ $isFlagged ? 'currentColor' : 'none' }}" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M17.593 3.322c1.1.128 1.907 1.077 1.907 2.185V21L12 17.25 4.5 21V5.507c0-1.108.806-2.057 1.907-2.185a48.507 48.507 0 0 1 11.186 0Z" />
                        </svg>
                    </button>
                </div>

                @if ($question->type === QuestionType::Coding)
                    @php
                        $cfg = $question->codingConfig();
                        $langLabels = \App\Services\CodeRunner::labels();
                        $qid = $question->id;
                        $rr = $runResults[$qid] ?? null;
                        $startLang = $answers[$qid]['language'] ?? ($cfg['languages'][0] ?? 'python');
                    @endphp
                    <div class="space-y-3" x-data="{ lang: '{{ $startLang }}', running: false }" wire:key="code-{{ $qid }}">
                        <div style="display:flex; align-items:center; gap:.6rem; flex-wrap:wrap;">
                            <span style="font-size:.85rem; font-weight:600;">Language</span>
                            <select
                                wire:model="answers.{{ $qid }}.language"
                                x-on:change="lang = $event.target.value"
                                style="border:1px solid #D4D4D8; border-radius:8px; padding:.35rem .6rem; font-size:.85rem; background:#fff;"
                            >
                                @foreach ($cfg['languages'] as $lk)
                                    <option value="{{ $lk }}">{{ $langLabels[$lk] ?? $lk }}</option>
                                @endforeach
                            </select>
                        </div>

                        <textarea
                            x-ref="code"
                            wire:model="answers.{{ $qid }}.value"
                            rows="12"
                            spellcheck="false"
                            autocomplete="off"
                            autocapitalize="off"
                            placeholder="Write your code here…"
                            x-on:keydown.tab.prevent="const t = $event.target; t.setRangeText('    ', t.selectionStart, t.selectionEnd, 'end'); t.dispatchEvent(new Event('input', { bubbles: true }))"
                            style="width:100%; font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace; font-size:.85rem; line-height:1.5; tab-size:4; background:#0F172A; color:#E2E8F0; border-radius:10px; padding:.85rem; border:1px solid #1E293B; resize:vertical;"
                        ></textarea>

                        {{-- HTML: live preview, nothing is sent to the server --}}
                        <div x-show="lang === 'html'" x-cloak class="space-y-2">
                            <button type="button"
                                x-on:click="$refs.preview.srcdoc = $refs.code.value"
                                style="background:#0F766E; color:#fff; border-radius:8px; padding:.4rem .9rem; font-size:.85rem; font-weight:600;">
                                ▶ Run (show preview)
                            </button>
                            <div wire:ignore>
                                <iframe x-ref="preview" sandbox="allow-scripts" title="Preview"
                                    style="width:100%; height:260px; background:#fff; border:1px solid #D4D4D8; border-radius:10px;"></iframe>
                            </div>
                        </div>

                        {{-- C / C++ / Java / Python / JS / PHP: run on the online compiler --}}
                        <div x-show="lang !== 'html'" x-cloak class="space-y-2">
                            <div style="font-size:.8rem; color:#52525B;">Input for your program (optional – only if your program reads input)</div>
                            <textarea x-ref="stdin" rows="2" spellcheck="false"
                                style="width:100%; font-family:ui-monospace,Menlo,Consolas,monospace; font-size:.8rem; border:1px solid #D4D4D8; border-radius:8px; padding:.5rem;"></textarea>
                            <button type="button"
                                x-bind:disabled="running"
                                x-on:click="running = true; $wire.runCode({{ $qid }}, $refs.stdin.value).then(() => running = false).catch(() => running = false)"
                                style="background:#0F766E; color:#fff; border-radius:8px; padding:.4rem .9rem; font-size:.85rem; font-weight:600;"
                                x-bind:style="running ? 'opacity:.6' : ''">
                                <span x-show="!running">▶ Run code</span>
                                <span x-show="running" x-cloak>Running…</span>
                            </button>

                            @if ($rr)
                                <div style="border:1px solid {{ ($rr['ok'] ?? false) ? '#86EFAC' : '#FCA5A5' }}; background:{{ ($rr['ok'] ?? false) ? '#F0FDF4' : '#FFF5F5' }}; border-radius:10px; padding:.7rem .85rem; font-size:.82rem;">
                                    @if ($rr['error'])
                                        <div style="color:#B91C1C;">{{ $rr['error'] }}</div>
                                    @else
                                        <div style="font-weight:700; color:{{ $rr['ok'] ? '#15803D' : '#B91C1C' }};">
                                            {{ $rr['ok'] ? '✓ Ran successfully' : '✗ '.$rr['status'] }}
                                            @if ($rr['time']) <span style="font-weight:400; color:#52525B;">· {{ $rr['time'] }}s</span> @endif
                                        </div>
                                        @if ($rr['stdout'] !== '')
                                            <div style="margin-top:.4rem; color:#52525B;">Output</div>
                                            <pre style="white-space:pre-wrap; font-family:ui-monospace,Menlo,Consolas,monospace; margin:0;">{{ $rr['stdout'] }}</pre>
                                        @endif
                                        @if ($rr['stderr'] !== '')
                                            <div style="margin-top:.4rem; color:#B91C1C;">Errors</div>
                                            <pre style="white-space:pre-wrap; font-family:ui-monospace,Menlo,Consolas,monospace; margin:0; color:#B91C1C;">{{ $rr['stderr'] }}</pre>
                                        @endif
                                    @endif
                                </div>
                            @endif
                        </div>
                        <div style="font-size:.75rem; color:#71717A;">Your code is graded automatically when you submit: it runs against hidden test inputs and the output must match.</div>
                    </div>
                @elseif ($question->type->hasOptions())
                    <div class="space-y-2 pt-1">
                        @foreach ($question->choices() as $option)
                            <label class="quiz-option" wire:key="opt-{{ $question->id }}-{{ $loop->index }}">
                                <input
                                    type="radio"
                                    wire:model="answers.{{ $question->id }}.value"
                                    value="{{ $option }}"
                                />
                                <span>{{ $option }}</span>
                            </label>
                        @endforeach
                    </div>
                @else
                    @if ($question->expectsCode())
                        <textarea
                            wire:model="answers.{{ $question->id }}.value"
                            rows="6"
                            spellcheck="false"
                            autocomplete="off"
                            autocapitalize="off"
                            placeholder="Type your code here… (spacing and indentation do not matter)"
                            x-on:keydown.tab.prevent="const t = $event.target; t.setRangeText('    ', t.selectionStart, t.selectionEnd, 'end'); t.dispatchEvent(new Event('input', { bubbles: true }))"
                            style="width:100%; font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace; font-size:.85rem; line-height:1.5; tab-size:4; border:1px solid #D4D4D8; border-radius:10px; padding:.7rem; resize:vertical;"
                        ></textarea>
                    @else
                        <flux:input
                            wire:model="answers.{{ $question->id }}.value"
                            placeholder="Type your answer…"
                        />
                    @endif

                    {{-- Hint section for short-answer questions --}}
                    <div
                        x-data="{ showHint: {{ isset($hints[$question->id]) ? 'true' : 'false' }}, loading: false }"
                        class="space-y-2"
                    >
                        <div class="flex justify-end">
                            <flux:button
                                size="sm"
                                variant="ghost"
                                x-bind:disabled="loading"
                                x-on:click="loading = true; showHint = true; $wire.streamHint({{ $question->id }}).then(() => loading = false)"
                                :loading="false"
                            >
                                <span x-show="!loading" class="inline-flex items-center gap-1">
                                    <flux:icon.light-bulb class="size-4" />
                                    Get a Hint
                                </span>
                                <span x-show="loading" x-cloak class="inline-flex items-center gap-1">
                                    <svg class="animate-spin size-3.5" viewBox="0 0 24 24" fill="none"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"/></svg>
                                    Thinking…
                                </span>
                            </flux:button>
                        </div>

                        <div
                            x-show="showHint"
                            style="display: none"
                            class="p-3 rounded-lg bg-amber-50 border border-amber-200 text-sm text-amber-800"
                        >
                            <div class="flex items-start gap-2">
                                <flux:icon.light-bulb class="size-4 mt-0.5 shrink-0 text-amber-600" />
                                <span wire:stream="hint-{{ $question->id }}">{{ $hints[$question->id] ?? '' }}</span>
                            </div>
                        </div>
                    </div>
                @endif
            </div>
        @endforeach

        <div class="flex justify-end gap-3 pt-2 pb-4">
            @if ($isPreview)
                <flux:callout variant="warning" icon="eye" class="w-full">
                    <flux:callout.text>Preview mode — submission is disabled.</flux:callout.text>
                </flux:callout>
            @else
                <flux:button
                    variant="primary"
                    type="submit"
                    wire:loading.attr="disabled"
                    wire:target="submitExam"
                >
                    <span wire:loading.remove wire:target="submitExam" class="inline-flex items-center gap-1">
                        <flux:icon.check class="size-4" />
                        Submit Exam
                    </span>
                    <span wire:loading wire:target="submitExam" class="inline-flex items-center gap-1">
                        <svg class="animate-spin size-4" viewBox="0 0 24 24" fill="none"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"/></svg>
                        Grading…
                    </span>
                </flux:button>
            @endif
        </div>
    </form>

    {{-- Shown after Submit: marks slow answers in small steps, then opens the results page --}}
    @if ($submitting)
        <div
            wire:key="submitting-overlay"
            data-url="{{ $resultsUrl }}"
            x-data="{
                async run(url) {
                    const stop = Date.now() + 45000;
                    try {
                        let more = true;
                        while (more && Date.now() < stop) {
                            more = await Promise.race([
                                this.$wire.gradeNext(),
                                new Promise((resolve) => setTimeout(() => resolve(false), 40000)),
                            ]);
                        }
                    } catch (e) {}
                    if (window.Livewire && window.Livewire.navigate) { window.Livewire.navigate(url); } else { window.location.href = url; }
                }
            }"
            x-init="run($el.dataset.url)"
            style="position:fixed; inset:0; z-index:9999; background:rgba(255,255,255,.94); display:flex; flex-direction:column; align-items:center; justify-content:center; gap:.75rem; text-align:center; padding:2rem;"
        >
            <div style="width:42px; height:42px; border:4px solid #CCFBF1; border-top-color:#0F766E; border-radius:9999px; animation:spin 1s linear infinite;"></div>
            <div style="font-size:1.1rem; font-weight:700;">Your exam is submitted</div>
            <div style="font-size:.9rem; color:#52525B; max-width:26rem;">We are checking your code and written answers. Your results will open in a moment – please don't close this page.</div>
            <style>@keyframes spin { to { transform: rotate(360deg); } }</style>
        </div>
    @endif
</div>
