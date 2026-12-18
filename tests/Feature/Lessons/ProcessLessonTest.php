<?php

use App\Domain\Ai\AiFailureReason;
use App\Domain\Ai\AiRequest;
use App\Domain\Ai\AiResponse;
use App\Domain\Ai\AiTask;
use App\Domain\Ai\Contracts\AiProvider;
use App\Domain\Ai\Exceptions\AiProviderException;
use App\Domain\Ai\Providers\FakeAiProvider;
use App\Domain\Ai\StructuredGenerator;
use App\Domain\Lessons\LessonStatus;
use App\Jobs\ProcessLesson;
use App\Models\Lesson;
use App\Models\LessonReview;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\AiFixtures;

beforeEach(function () {
    $this->ai = app(FakeAiProvider::class)
        ->respondWith(AiTask::Cards, AiFixtures::cards())
        ->respondWith(AiTask::Activities, AiFixtures::activities())
        ->respondWith(AiTask::Reading, AiFixtures::reading());
    $this->lesson = Lesson::factory()->create();
    $this->lesson->forceFill(['extracted_text' => str_repeat('I have worked here since 2022. ', 12)])->save();
});

function runJob(Lesson $lesson): void
{
    app()->call([new ProcessLesson($lesson->id), 'handle']);
}

test('a lesson goes from queued to ready with its review stored', function () {
    $this->ai->respondWith(AiTask::LessonReview, AiFixtures::lessonReview());

    runJob($this->lesson);

    $lesson = $this->lesson->fresh();
    $review = LessonReview::withoutGlobalScopes()->where('lesson_id', $lesson->id)->sole();

    expect($lesson->status)->toBe(LessonStatus::Ready)
        ->and($lesson->word_count)->toBe(72)
        ->and($review->summary)->toBe(AiFixtures::lessonReview()['summary'])
        ->and(array_map(fn (array $concept) => array_diff_key($concept, ['key' => true]), $review->concepts))->toBe(AiFixtures::lessonReview()['concepts'])
        ->and($review->provider)->toBe('fake')
        ->and($review->prompt_version)->toBe('v1');
});

test('the stored review is encrypted at rest', function () {
    $this->ai->respondWith(AiTask::LessonReview, AiFixtures::lessonReview());

    runJob($this->lesson);

    $raw = (array) DB::table('lesson_reviews')->first();

    expect($raw['summary'])->not->toContain('Present Perfect')
        ->and($raw['concepts'])->not->toContain('worked here');
});

test('the AI never receives personal data of the student', function () {
    $this->ai->respondWith(AiTask::LessonReview, AiFixtures::lessonReview());
    $user = User::findOrFail($this->lesson->user_id);

    runJob($this->lesson);

    $request = $this->ai->sent(AiTask::LessonReview)[0];

    expect($request->instructions.$request->material)->not->toContain($user->email)
        ->and($request->instructions.$request->material)->not->toContain($user->name);
});

test('a short material fails with a reason and no AI call', function () {
    $this->lesson->forceFill(['extracted_text' => 'muito curto'])->save();

    runJob($this->lesson);

    expect($this->lesson->fresh()->status)->toBe(LessonStatus::Failed)
        ->and($this->lesson->fresh()->failure_reason)->toBe('too_short');
    $this->ai->assertSentCount(0);
});

test('invalid AI output fails the lesson after one retry', function () {
    $this->ai->respondWith(AiTask::LessonReview, ['summary' => 'x'], ['summary' => 'x']);

    runJob($this->lesson);

    expect($this->lesson->fresh()->failure_reason)->toBe('ai_invalid_output');
});

test('an overloaded provider is retried by the queue, keeping the progress', function () {
    $this->ai->respondWith(AiTask::LessonReview, new AiProviderException('busy', retryable: true), AiFixtures::lessonReview());

    expect(fn () => runJob($this->lesson))->toThrow(AiProviderException::class);
    expect($this->lesson->fresh()->status)->toBe(LessonStatus::Generating);

    runJob($this->lesson);

    expect($this->lesson->fresh()->status)->toBe(LessonStatus::Ready);
});

test('a queue retry after a later step failed does not pay for the review again', function () {
    // Um provedor novo, para o erro dos cartões vir antes da resposta boa.
    $ai = (new FakeAiProvider)
        ->respondWith(AiTask::LessonReview, AiFixtures::lessonReview())
        ->respondWith(AiTask::Cards, new AiProviderException('busy', retryable: true), AiFixtures::cards())
        ->respondWith(AiTask::Activities, AiFixtures::activities())
        ->respondWith(AiTask::Reading, AiFixtures::reading());
    app()->instance(AiProvider::class, $ai);
    app()->forgetInstance(StructuredGenerator::class);

    expect(fn () => runJob($this->lesson))->toThrow(AiProviderException::class);
    expect($this->lesson->fresh()->review_generated_at)->not->toBeNull();

    runJob($this->lesson);

    expect($this->lesson->fresh()->status)->toBe(LessonStatus::Ready);
    $ai->assertSentCount(1, AiTask::LessonReview);
});

test('when retries run out the lesson shows as failed', function () {
    $this->lesson->forceFill(['status' => LessonStatus::Generating])->save();

    (new ProcessLesson($this->lesson->id))->failed(new AiProviderException('busy', retryable: true));

    expect($this->lesson->fresh()->failure_reason)->toBe('ai_unavailable');
});

test('sending a lesson queues its processing', function () {
    Queue::fake();
    $user = User::findOrFail($this->lesson->user_id);

    $this->actingAs($user)->post(route('lessons.store'), [
        'source' => 'text', 'title' => 'Aula', 'lesson_date' => '2026-10-21', 'rights' => '1',
        'text' => str_repeat('palavra ', 60),
    ]);

    Queue::assertPushed(ProcessLesson::class);
});

test('the lesson page carries the review when ready', function () {
    $this->ai->respondWith(AiTask::LessonReview, AiFixtures::lessonReview());
    runJob($this->lesson);

    $this->actingAs(User::findOrFail($this->lesson->user_id))
        ->get(route('lessons.show', $this->lesson))
        ->assertInertia(fn (Assert $page) => $page
            ->where('lesson.status', 'ready')
            ->where('review.summary', AiFixtures::lessonReview()['summary'])
            ->has('review.concepts', 1)
            ->missing('lesson.extracted_text'));
});

test('a provider failure that cannot be fixed by waiting fails the lesson with its own code', function (AiFailureReason $reason, string $code) {
    $this->ai->respondWith(AiTask::LessonReview, AiProviderException::because($reason, 'nope', 403, 'gemini', 'gemini-x'));

    runJob($this->lesson);

    expect($this->lesson->fresh()->status)->toBe(LessonStatus::Failed)
        ->and($this->lesson->fresh()->failure_reason)->toBe($code);
})->with([
    'chave recusada' => [AiFailureReason::Misconfigured, 'ai_misconfigured'],
    'modelo inexistente' => [AiFailureReason::ModelNotFound, 'ai_misconfigured'],
    'conteúdo barrado' => [AiFailureReason::Blocked, 'ai_blocked'],
    'resposta cortada' => [AiFailureReason::Truncated, 'ai_invalid_output'],
]);

test('when retries run out the lesson keeps the reason of the last failure', function (AiFailureReason $reason, string $code) {
    $this->lesson->forceFill(['status' => LessonStatus::Generating])->save();

    (new ProcessLesson($this->lesson->id))->failed(AiProviderException::because($reason, 'busy'));

    expect($this->lesson->fresh()->failure_reason)->toBe($code);
})->with([
    'limite' => [AiFailureReason::RateLimited, 'ai_rate_limited'],
    'timeout' => [AiFailureReason::Timeout, 'ai_timeout'],
    'sobrecarga' => [AiFailureReason::Overloaded, 'ai_unavailable'],
]);

test('a bug in the pipeline is logged with the exception location and then retried', function () {
    Log::spy();
    // Um provedor que quebra com um erro de programação, não com uma falha de IA.
    app()->instance(AiProvider::class, new class implements AiProvider
    {
        public function name(): string
        {
            return 'broken';
        }

        public function generate(AiRequest $request): AiResponse
        {
            throw new RuntimeException('segredo do aluno');
        }
    });
    app()->forgetInstance(StructuredGenerator::class);

    expect(fn () => runJob($this->lesson))->toThrow(RuntimeException::class);

    Log::shouldHaveReceived('error')->with('lesson.processing_error', Mockery::on(fn (array $context) => $context['lesson_id'] === $this->lesson->id
        && $context['exception'] instanceof RuntimeException));
});

test('every way a lesson fails leaves a log line with ids only', function () {
    Log::spy();
    $this->ai->respondWith(AiTask::LessonReview, AiProviderException::because(AiFailureReason::Misconfigured, 'denied', 403, 'gemini', 'gemini-x'));

    runJob($this->lesson);

    Log::shouldHaveReceived('error')->with('lesson.ai_failed', Mockery::on(fn (array $context) => $context['failure_code'] === 'ai_misconfigured'
        && $context['reason'] === 'misconfigured'
        && $context['http_status'] === 403
        && $context['model'] === 'gemini-x'
        && ! str_contains(json_encode($context), 'worked here')));
});

test('a failed AI call is stored with its reason, status and duration', function () {
    $this->ai->respondWith(AiTask::LessonReview, AiProviderException::because(AiFailureReason::Overloaded, 'busy', 503, 'gemini', 'gemini-x'));

    expect(fn () => runJob($this->lesson))->toThrow(AiProviderException::class);

    $call = DB::table('ai_calls')->where('task', 'lesson_review')->sole();

    expect($call->outcome)->toBe('error')
        ->and($call->error_reason)->toBe('overloaded')
        ->and($call->http_status)->toBe(503)
        ->and($call->model)->toBe('gemini-x')
        ->and($call->duration_ms)->toBeInt();
});
