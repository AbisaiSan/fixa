<?php

use App\Domain\Ai\AiFailureReason;
use App\Domain\Ai\AiRequest;
use App\Domain\Ai\AiResponse;
use App\Domain\Ai\AiTask;
use App\Domain\Ai\Contracts\AiProvider;
use App\Domain\Ai\Exceptions\AiBudgetExceeded;
use App\Domain\Ai\Exceptions\AiProviderException;
use App\Domain\Ai\Providers\FallbackProvider;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * Provedor de teste que devolve, em ordem, o que foi combinado: um AiProviderException
 * é lançado, qualquer outra coisa vira a resposta.
 */
function scripted(string $model, AiProviderException|array ...$steps): AiProvider
{
    return new class($model, $steps) implements AiProvider
    {
        public int $calls = 0;

        /** @param list<AiProviderException|array<string, mixed>> $steps */
        public function __construct(private string $model, private array $steps) {}

        public function name(): string
        {
            return 'gemini';
        }

        public function generate(AiRequest $request): AiResponse
        {
            $step = $this->steps[$this->calls++] ?? throw new LogicException('Unexpected extra call to '.$this->model);

            if ($step instanceof AiProviderException) {
                throw $step;
            }

            return new AiResponse($step, 'gemini', $this->model, 10, 5);
        }
    };
}

function failure(AiFailureReason $reason, string $model, ?int $status = null, ?int $retryAfter = null): AiProviderException
{
    return AiProviderException::because($reason, "{$model} failed", $status, 'gemini', $model, $retryAfter);
}

function chainRequest(): AiRequest
{
    return new AiRequest(AiTask::LessonReview, 'v1', 'instruções', 'material', []);
}

beforeEach(function () {
    Sleep::fake();
});

test('a transient failure is repeated on the same model before falling back', function () {
    $main = scripted('main', failure(AiFailureReason::Overloaded, 'main', 503), ['ok' => true]);
    $backup = scripted('backup');

    $response = (new FallbackProvider([$main, $backup], attemptsPerLink: 2, baseDelayMilliseconds: 2000))->generate(chainRequest());

    expect($response->model)->toBe('main')->and($main->calls)->toBe(2)->and($backup->calls)->toBe(0);
    Sleep::assertSleptTimes(1);
    Sleep::assertSequence([Sleep::for(2)->seconds()]);
});

test('it falls back when the main model keeps failing', function () {
    $main = scripted('main', failure(AiFailureReason::Overloaded, 'main', 503), failure(AiFailureReason::Overloaded, 'main', 503));
    $backup = scripted('backup', ['ok' => true]);

    $response = (new FallbackProvider([$main, $backup]))->generate(chainRequest());

    expect($response->model)->toBe('backup')->and($main->calls)->toBe(2)->and($backup->calls)->toBe(1);
});

test('a timeout goes straight to the next model without waiting', function () {
    $main = scripted('main', failure(AiFailureReason::Timeout, 'main'));
    $backup = scripted('backup', ['ok' => true]);

    $response = (new FallbackProvider([$main, $backup]))->generate(chainRequest());

    expect($response->model)->toBe('backup')->and($main->calls)->toBe(1);
    Sleep::assertNeverSlept();
});

test('retry-after from the provider sets the wait, capped at 15 seconds', function () {
    $main = scripted('main', failure(AiFailureReason::RateLimited, 'main', 429, 120), ['ok' => true]);

    (new FallbackProvider([$main]))->generate(chainRequest());

    Sleep::assertSequence([Sleep::for(15)->seconds()]);
});

test('a configuration error is not repeated on the same model but still tries the next', function () {
    $main = scripted('main', failure(AiFailureReason::ModelNotFound, 'main', 404));
    $backup = scripted('backup', ['ok' => true]);

    $response = (new FallbackProvider([$main, $backup]))->generate(chainRequest());

    expect($response->model)->toBe('backup')->and($main->calls)->toBe(1);
    Sleep::assertNeverSlept();
});

test('the final failure lists every attempt and stays transient if any attempt was', function () {
    $main = scripted('main', failure(AiFailureReason::Overloaded, 'main', 503), failure(AiFailureReason::Overloaded, 'main', 503));
    $backup = scripted('backup', failure(AiFailureReason::ModelNotFound, 'backup', 404));

    try {
        (new FallbackProvider([$main, $backup]))->generate(chainRequest());
        $this->fail('Expected an AiProviderException.');
    } catch (AiProviderException $exception) {
        expect($exception->reason)->toBe(AiFailureReason::Overloaded)
            ->and($exception->retryable)->toBeTrue()
            ->and($exception->failureCode())->toBe('ai_unavailable')
            ->and($exception->trail)->toHaveCount(3)
            ->and($exception->trail[2])->toBe(['provider' => 'gemini', 'model' => 'backup', 'reason' => 'model_not_found', 'http_status' => 404])
            ->and($exception->getMessage())->toContain('main overloaded 503')->toContain('backup model_not_found 404');
    }
});

test('when every attempt is a configuration problem the failure is not retryable', function () {
    $main = scripted('main', failure(AiFailureReason::Misconfigured, 'main', 403));

    try {
        (new FallbackProvider([$main]))->generate(chainRequest());
        $this->fail('Expected an AiProviderException.');
    } catch (AiProviderException $exception) {
        expect($exception->retryable)->toBeFalse()->and($exception->failureCode())->toBe('ai_misconfigured');
    }
});

test('the budget error is never swallowed by the chain', function () {
    $main = scripted('main');
    $broken = new class implements AiProvider
    {
        public function name(): string
        {
            return 'gemini';
        }

        public function generate(AiRequest $request): AiResponse
        {
            throw new AiBudgetExceeded;
        }
    };

    expect(fn () => (new FallbackProvider([$broken, $main]))->generate(chainRequest()))->toThrow(AiBudgetExceeded::class);
    expect($main->calls)->toBe(0);
});

test('recovering after a failure is logged without any content', function () {
    Log::spy();
    $main = scripted('main', failure(AiFailureReason::Overloaded, 'main', 503), ['ok' => true]);

    (new FallbackProvider([$main]))->generate(chainRequest());

    Log::shouldHaveReceived('warning')->with('ai.attempt_failed', Mockery::on(fn (array $context) => $context['reason'] === 'overloaded' && $context['next'] === 'retry_same_model' && ! array_key_exists('material', $context)));
    Log::shouldHaveReceived('info')->with('ai.recovered', Mockery::on(fn (array $context) => $context['failed_attempts'] === 1 && $context['used_fallback'] === false));
});
