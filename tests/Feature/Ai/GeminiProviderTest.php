<?php

use App\Domain\Ai\AiFailureReason;
use App\Domain\Ai\AiRequest;
use App\Domain\Ai\AiTask;
use App\Domain\Ai\Contracts\AiProvider;
use App\Domain\Ai\Exceptions\AiProviderException;
use App\Domain\Ai\Providers\FakeAiProvider;
use App\Domain\Ai\Providers\FallbackProvider;
use App\Domain\Ai\Providers\GeminiProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

beforeEach(function () {
    config([
        'fixa.ai.provider' => 'gemini',
        'services.gemini.key' => 'test-key',
        'services.gemini.models.strong' => 'gemini-strong',
        'services.gemini.models.light' => 'gemini-light',
        'services.gemini.fallback_models' => ['gemini-backup'],
        'fixa.ai.attempts_per_model' => 2,
    ]);
    Sleep::fake();
    app()->forgetInstance(AiProvider::class);
});

function bareGemini(string $model = 'gemini-strong'): GeminiProvider
{
    return new GeminiProvider(app(HttpFactory::class), 'test-key', 'https://gemini.test/v1beta', $model, $model, 30);
}

function geminiRequest(AiTask $task = AiTask::LessonReview): AiRequest
{
    return new AiRequest(
        task: $task,
        promptVersion: 'v1',
        instructions: 'Instruções do sistema.',
        material: '<material>texto da aula</material>',
        schema: ['type' => 'OBJECT', 'properties' => ['summary' => ['type' => 'STRING']]],
    );
}

function geminiAnswer(array $data, string $finish = 'STOP'): array
{
    return [
        'candidates' => [['content' => ['parts' => [['text' => json_encode($data)]]], 'finishReason' => $finish]],
        'usageMetadata' => ['promptTokenCount' => 120, 'candidatesTokenCount' => 40, 'thoughtsTokenCount' => 10],
    ];
}

test('the configured provider is a gemini chain', function () {
    $provider = app(AiProvider::class);

    expect($provider)->toBeInstanceOf(FallbackProvider::class)
        ->and($provider->name())->toBe('gemini');
});

test('it sends instructions, delimited material and schema, without tools', function () {
    Http::fake(['*' => Http::response(geminiAnswer(['summary' => 'ok']))]);

    $response = app(AiProvider::class)->generate(geminiRequest());

    expect($response->data)->toBe(['summary' => 'ok'])
        ->and($response->provider)->toBe('gemini')
        ->and($response->model)->toBe('gemini-strong')
        ->and($response->inputTokens)->toBe(120)
        ->and($response->outputTokens)->toBe(50);

    Http::assertSent(function (Request $request) {
        $body = $request->data();

        return str_ends_with($request->url(), '/models/gemini-strong:generateContent')
            && $request->header('x-goog-api-key') === ['test-key']
            && ! str_contains($request->url(), 'test-key')
            && $body['systemInstruction']['parts'][0]['text'] === 'Instruções do sistema.'
            && $body['contents'][0]['parts'][0]['text'] === '<material>texto da aula</material>'
            && $body['generationConfig']['responseMimeType'] === 'application/json'
            && isset($body['generationConfig']['responseSchema'])
            && ! array_key_exists('tools', $body);
    });
});

test('light tasks use the light model', function () {
    Http::fake(['*' => Http::response(geminiAnswer(['ok' => true]))]);

    $response = app(AiProvider::class)->generate(geminiRequest(AiTask::TextCorrection));

    expect($response->model)->toBe('gemini-light');
});

test('failures become provider exceptions without student text', function (array|string $fake, bool $retryable) {
    Http::fake(['*' => is_array($fake) ? Http::response($fake) : Http::response('', (int) $fake)]);

    try {
        app(AiProvider::class)->generate(geminiRequest());
        $this->fail('Expected an AiProviderException.');
    } catch (AiProviderException $exception) {
        expect($exception->retryable)->toBe($retryable)
            ->and($exception->getMessage())->not->toContain('texto da aula');
    }
})->with([
    'limite de uso' => ['429', true],
    'erro do servidor' => ['503', true],
    'pedido inválido' => ['400', false],
    'bloqueio de segurança' => [fn () => geminiAnswer([], 'SAFETY'), false],
    'texto que não é JSON' => [fn () => ['candidates' => [['content' => ['parts' => [['text' => 'não é json']]], 'finishReason' => 'STOP']]], true],
]);

test('a missing key fails before any request', function () {
    config(['services.gemini.key' => '']);
    app()->forgetInstance(AiProvider::class);
    Http::fake();

    expect(fn () => app(AiProvider::class)->generate(geminiRequest()))->toThrow(AiProviderException::class);
    Http::assertNothingSent();
});

test('tests use the fake provider by default', function () {
    config(['fixa.ai.provider' => 'fake']);
    app()->forgetInstance(AiProvider::class);

    $fake = app(FakeAiProvider::class)->respondWith(AiTask::LessonReview, ['summary' => 'falso']);

    expect(app(AiProvider::class)->generate(geminiRequest())->data)->toBe(['summary' => 'falso']);
    $fake->assertSentCount(1, AiTask::LessonReview);
});

test('each kind of failure is classified with its HTTP status', function (int $status, array $body, AiFailureReason $reason, bool $retryable) {
    Http::fake(['*' => Http::response($body, $status, ['Retry-After' => '7'])]);

    try {
        bareGemini()->generate(geminiRequest());
        $this->fail('Expected an AiProviderException.');
    } catch (AiProviderException $exception) {
        expect($exception->reason)->toBe($reason)
            ->and($exception->retryable)->toBe($retryable)
            ->and($exception->httpStatus)->toBe($status)
            ->and($exception->model)->toBe('gemini-strong')
            ->and($exception->provider)->toBe('gemini');
    }
})->with([
    'sobrecarga' => [503, ['error' => ['code' => 503, 'status' => 'UNAVAILABLE', 'message' => 'high demand']], AiFailureReason::Overloaded, true],
    'limite' => [429, ['error' => ['status' => 'RESOURCE_EXHAUSTED']], AiFailureReason::RateLimited, true],
    'erro interno' => [500, ['error' => ['status' => 'INTERNAL']], AiFailureReason::ServerError, true],
    'chave sem permissão' => [403, ['error' => ['status' => 'PERMISSION_DENIED', 'message' => 'denied']], AiFailureReason::Misconfigured, false],
    'chave inválida vem como 400' => [400, ['error' => ['status' => 'INVALID_ARGUMENT', 'message' => 'API key not valid. Please pass a valid API key.']], AiFailureReason::Misconfigured, false],
    'modelo inexistente' => [404, ['error' => ['status' => 'NOT_FOUND', 'message' => 'models/x is not found']], AiFailureReason::ModelNotFound, false],
    'pedido inválido' => [400, ['error' => ['status' => 'INVALID_ARGUMENT', 'message' => 'schema problem']], AiFailureReason::BadRequest, false],
]);

test('retry-after and the API status are kept on the exception', function () {
    Http::fake(['*' => Http::response(['error' => ['status' => 'UNAVAILABLE']], 503, ['Retry-After' => '7'])]);

    try {
        bareGemini()->generate(geminiRequest());
    } catch (AiProviderException $exception) {
        expect($exception->retryAfterSeconds)->toBe(7)
            ->and($exception->apiStatus)->toBe('UNAVAILABLE')
            ->and($exception->getMessage())->toContain('503')->toContain('UNAVAILABLE');
    }
});

test('config errors repeat the provider message, content errors do not', function () {
    Http::fake(['*' => Http::response(['error' => ['status' => 'PERMISSION_DENIED', 'message' => 'The key is blocked.']], 403)]);
    expect(fn () => bareGemini()->generate(geminiRequest()))->toThrow(AiProviderException::class, 'The key is blocked.');

    Http::fake(['*' => Http::response(['error' => ['status' => 'INVALID_ARGUMENT', 'message' => 'echo of texto da aula']], 400)]);

    try {
        bareGemini()->generate(geminiRequest());
    } catch (AiProviderException $exception) {
        expect($exception->getMessage())->not->toContain('texto da aula');
    }
});

test('a timeout and an unreachable host are told apart', function (string $message, AiFailureReason $reason) {
    Http::fake(['*' => fn () => throw new ConnectionException($message)]);

    try {
        bareGemini()->generate(geminiRequest());
        $this->fail('Expected an AiProviderException.');
    } catch (AiProviderException $exception) {
        expect($exception->reason)->toBe($reason)->and($exception->retryable)->toBeTrue();
    }
})->with([
    'timeout' => ['cURL error 28: Operation timed out after 60001 milliseconds', AiFailureReason::Timeout],
    'rede' => ['cURL error 6: Could not resolve host', AiFailureReason::Unreachable],
]);

test('finish reasons become blocked or truncated', function (string $finish, AiFailureReason $reason) {
    Http::fake(['*' => Http::response(geminiAnswer([], $finish))]);

    try {
        bareGemini()->generate(geminiRequest());
        $this->fail('Expected an AiProviderException.');
    } catch (AiProviderException $exception) {
        expect($exception->reason)->toBe($reason);
    }
})->with([
    'segurança' => ['SAFETY', AiFailureReason::Blocked],
    'conteúdo proibido' => ['PROHIBITED_CONTENT', AiFailureReason::Blocked],
    'cortada' => ['MAX_TOKENS', AiFailureReason::Truncated],
    'outro' => ['OTHER', AiFailureReason::Unknown],
]);

test('a prompt blocked before any candidate is reported as blocked', function () {
    Http::fake(['*' => Http::response(['promptFeedback' => ['blockReason' => 'OTHER']])]);

    try {
        bareGemini()->generate(geminiRequest());
        $this->fail('Expected an AiProviderException.');
    } catch (AiProviderException $exception) {
        expect($exception->reason)->toBe(AiFailureReason::Blocked);
    }
});

test('the chain answers with the backup model when the main one is overloaded', function () {
    Http::fake([
        '*gemini-strong:generateContent' => Http::response(['error' => ['status' => 'UNAVAILABLE']], 503),
        '*gemini-backup:generateContent' => Http::response(geminiAnswer(['summary' => 'ok'])),
    ]);

    $response = app(AiProvider::class)->generate(geminiRequest());

    expect($response->model)->toBe('gemini-backup')->and($response->data)->toBe(['summary' => 'ok']);
    Http::assertSentCount(3);
    Sleep::assertSleptTimes(1);
});

test('a key problem fails fast with a configuration reason and writes to the log', function () {
    Log::spy();
    Http::fake(['*' => Http::response(['error' => ['status' => 'PERMISSION_DENIED', 'message' => 'denied']], 403)]);

    try {
        app(AiProvider::class)->generate(geminiRequest());
        $this->fail('Expected an AiProviderException.');
    } catch (AiProviderException $exception) {
        expect($exception->reason)->toBe(AiFailureReason::Misconfigured)
            ->and($exception->retryable)->toBeFalse()
            ->and($exception->failureCode())->toBe('ai_misconfigured')
            ->and($exception->trail)->toHaveCount(2);
    }

    Log::shouldHaveReceived('warning')->with('ai.attempt_failed', Mockery::on(fn (array $context) => $context['reason'] === 'misconfigured' && $context['http_status'] === 403));
});
