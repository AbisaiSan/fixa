<?php

namespace App\Domain\Ai\Providers;

use App\Domain\Ai\AiFailureReason;
use App\Domain\Ai\AiRequest;
use App\Domain\Ai\AiResponse;
use App\Domain\Ai\Contracts\AiProvider;
use App\Domain\Ai\Exceptions\AiBudgetExceeded;
use App\Domain\Ai\Exceptions\AiProviderException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * Cadeia de provedores ou modelos (ADR 0008). Em cada elo, repete logo em
 * seguida as falhas passageiras (limite, sobrecarga, erro do servidor) e,
 * se o elo não se recuperar, passa ao próximo. Só falha quando a cadeia toda
 * falhou, e a falha final diz o que aconteceu em cada tentativa.
 *
 * Quem chama (StructuredGenerator, ProcessLesson) continua vendo um único
 * AiProvider: a cadeia é configuração.
 */
final class FallbackProvider implements AiProvider
{
    private const MAX_WAIT_SECONDS = 15;

    /**
     * @param  non-empty-list<AiProvider>  $chain
     */
    public function __construct(
        private array $chain,
        private int $attemptsPerLink = 2,
        private int $baseDelayMilliseconds = 1500,
    ) {}

    public function name(): string
    {
        return $this->chain[0]->name();
    }

    public function generate(AiRequest $request): AiResponse
    {
        /** @var list<AiProviderException> $failures */
        $failures = [];

        foreach ($this->chain as $link => $provider) {
            for ($attempt = 1; $attempt <= max(1, $this->attemptsPerLink); $attempt++) {
                try {
                    $response = $provider->generate($request);
                } catch (AiBudgetExceeded $exception) {
                    throw $exception;
                } catch (AiProviderException $exception) {
                    $failures[] = $exception;
                    $sameModelAgain = $attempt < $this->attemptsPerLink && $exception->reason->retrySameModel();
                    $nextLink = isset($this->chain[$link + 1]);

                    Log::warning('ai.attempt_failed', $exception->logContext() + [
                        'task' => $request->task->value,
                        'link' => $link + 1,
                        'attempt' => $attempt,
                        'next' => $sameModelAgain ? 'retry_same_model' : ($nextLink ? 'fallback' : 'give_up'),
                    ]);

                    if ($sameModelAgain) {
                        $this->wait($attempt, $exception->retryAfterSeconds);

                        continue;
                    }

                    break;
                }

                if ($failures !== []) {
                    Log::info('ai.recovered', [
                        'task' => $request->task->value,
                        'provider' => $response->provider,
                        'model' => $response->model,
                        'failed_attempts' => count($failures),
                        'used_fallback' => $link > 0,
                    ]);
                }

                return $response;
            }
        }

        throw $this->summarize($failures);
    }

    private function wait(int $attempt, ?int $retryAfter): void
    {
        $seconds = $retryAfter !== null
            ? min($retryAfter, self::MAX_WAIT_SECONDS)
            : min(($this->baseDelayMilliseconds * (2 ** ($attempt - 1))) / 1000, self::MAX_WAIT_SECONDS);

        Sleep::for($seconds)->seconds();
    }

    /**
     * Uma falha só para a cadeia toda. Se alguma tentativa foi passageira, a
     * causa é passageira (vale a fila tentar mais tarde e o aluno ver "instável",
     * não "configuração"); senão vale a última.
     *
     * @param  list<AiProviderException>  $failures
     */
    private function summarize(array $failures): AiProviderException
    {
        $chosen = null;

        foreach ($failures as $failure) {
            if ($failure->retryable) {
                $chosen = $failure;
                break;
            }
        }

        $chosen ??= $failures[array_key_last($failures)] ?? AiProviderException::because(AiFailureReason::Unknown, 'No AI provider is configured.');

        $trail = array_map(fn (AiProviderException $failure) => [
            'provider' => $failure->provider,
            'model' => $failure->model,
            'reason' => $failure->reason->value,
            'http_status' => $failure->httpStatus,
        ], $failures);

        return new AiProviderException(
            'All AI attempts failed: '.implode('; ', array_map(
                fn (array $step) => trim(($step['model'] ?? '?').' '.$step['reason'].($step['http_status'] ? " {$step['http_status']}" : '')),
                $trail,
            )).'.',
            retryable: $chosen->retryable,
            reason: $chosen->reason,
            httpStatus: $chosen->httpStatus,
            provider: $chosen->provider,
            model: $chosen->model,
            retryAfterSeconds: $chosen->retryAfterSeconds,
            apiStatus: $chosen->apiStatus,
            trail: $trail,
        );
    }
}
