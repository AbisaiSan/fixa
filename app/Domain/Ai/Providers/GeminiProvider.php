<?php

namespace App\Domain\Ai\Providers;

use App\Domain\Ai\AiFailureReason;
use App\Domain\Ai\AiRequest;
use App\Domain\Ai\AiResponse;
use App\Domain\Ai\Contracts\AiProvider;
use App\Domain\Ai\Exceptions\AiProviderException;
use App\Domain\Ai\ModelTier;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\Response;
use JsonException;

/**
 * Adaptador do Gemini pela API REST generateContent (ADR 0002).
 *
 * Sem ferramentas, sem histórico: cada chamada leva só as instruções do
 * prompt, o material delimitado e o esquema de saída.
 *
 * Toda falha sai como AiProviderException classificada (AiFailureReason),
 * com status HTTP e modelo, e nunca com texto do aluno (IAS-04).
 */
final class GeminiProvider implements AiProvider
{
    /** Motivos de fim de geração que significam recusa do conteúdo. */
    private const BLOCKED_FINISH_REASONS = ['SAFETY', 'PROHIBITED_CONTENT', 'BLOCKLIST', 'SPII', 'RECITATION', 'IMAGE_SAFETY'];

    public function __construct(
        private Http $http,
        private string $apiKey,
        private string $baseUrl,
        private string $strongModel,
        private string $lightModel,
        private int $timeoutSeconds,
    ) {}

    public function name(): string
    {
        return 'gemini';
    }

    public function generate(AiRequest $request): AiResponse
    {
        $model = $request->task->tier() === ModelTier::Light ? $this->lightModel : $this->strongModel;

        if ($this->apiKey === '') {
            throw $this->failure(AiFailureReason::Misconfigured, 'Gemini API key is not configured.', $model);
        }

        try {
            $response = $this->http
                ->withHeaders(['x-goog-api-key' => $this->apiKey])
                ->acceptJson()
                ->timeout($this->timeoutSeconds)
                ->post(rtrim($this->baseUrl, '/')."/models/{$model}:generateContent", $this->payload($request));
        } catch (ConnectionException $exception) {
            $timedOut = str_contains($exception->getMessage(), 'cURL error 28') || stripos($exception->getMessage(), 'timed out') !== false;

            throw $this->failure(
                $timedOut ? AiFailureReason::Timeout : AiFailureReason::Unreachable,
                $timedOut ? "Gemini did not answer within {$this->timeoutSeconds}s." : 'Gemini could not be reached.',
                $model,
            );
        }

        if ($response->failed()) {
            throw $this->httpFailure($response, $model);
        }

        $finishReason = (string) $response->json('candidates.0.finishReason', 'UNKNOWN');

        if ($finishReason !== 'STOP') {
            throw $this->finishFailure($response, $finishReason, $model);
        }

        $text = '';
        $parts = $response->json('candidates.0.content.parts', []);

        foreach (is_array($parts) ? $parts : [] as $part) {
            if (is_array($part) && is_string($part['text'] ?? null)) {
                $text .= $part['text'];
            }
        }

        try {
            $data = json_decode($text, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw $this->failure(AiFailureReason::InvalidJson, 'Gemini did not return valid JSON.', $model);
        }

        if (! is_array($data)) {
            throw $this->failure(AiFailureReason::InvalidJson, 'Gemini did not return a JSON object.', $model);
        }

        return new AiResponse(
            data: $data,
            provider: $this->name(),
            model: $model,
            inputTokens: (int) $response->json('usageMetadata.promptTokenCount', 0),
            outputTokens: (int) $response->json('usageMetadata.candidatesTokenCount', 0)
                + (int) $response->json('usageMetadata.thoughtsTokenCount', 0),
        );
    }

    private function httpFailure(Response $response, string $model): AiProviderException
    {
        $status = $response->status();
        $apiStatus = $this->apiStatus($response);
        $apiMessage = (string) $response->json('error.message', '');

        // O Google responde 400 INVALID_ARGUMENT quando a chave é inválida.
        $reason = match (true) {
            $status === 400 && stripos($apiMessage, 'API key') !== false => AiFailureReason::Misconfigured,
            $status === 400 => AiFailureReason::BadRequest,
            in_array($status, [401, 403], true) => AiFailureReason::Misconfigured,
            $status === 404 => AiFailureReason::ModelNotFound,
            $status === 429 => AiFailureReason::RateLimited,
            $status === 503 => AiFailureReason::Overloaded,
            $status >= 500 => AiFailureReason::ServerError,
            default => AiFailureReason::Unknown,
        };

        $message = "Gemini answered with HTTP {$status}".($apiStatus !== null ? " ({$apiStatus})" : '').'.';

        // Só erros de configuração repassam a mensagem do Google: ela fala da
        // chave ou do modelo, nunca do conteúdo enviado.
        if (in_array($reason, [AiFailureReason::Misconfigured, AiFailureReason::ModelNotFound], true) && $apiMessage !== '') {
            $message .= ' '.mb_substr($apiMessage, 0, 200);
        }

        return $this->failure($reason, $message, $model, $status, $this->retryAfter($response), $apiStatus);
    }

    private function finishFailure(Response $response, string $finishReason, string $model): AiProviderException
    {
        $blockReason = $response->json('promptFeedback.blockReason');

        return match (true) {
            is_string($blockReason) => $this->failure(AiFailureReason::Blocked, "Gemini blocked the request ({$blockReason}).", $model),
            in_array($finishReason, self::BLOCKED_FINISH_REASONS, true) => $this->failure(AiFailureReason::Blocked, "Gemini stopped with reason {$finishReason}.", $model),
            $finishReason === 'MAX_TOKENS' => $this->failure(AiFailureReason::Truncated, 'Gemini cut the answer at the token limit.', $model),
            default => $this->failure(AiFailureReason::Unknown, "Gemini stopped with reason {$finishReason}.", $model),
        };
    }

    private function failure(
        AiFailureReason $reason,
        string $message,
        string $model,
        ?int $httpStatus = null,
        ?int $retryAfter = null,
        ?string $apiStatus = null,
    ): AiProviderException {
        return AiProviderException::because($reason, $message, $httpStatus, $this->name(), $model, $retryAfter, $apiStatus);
    }

    private function apiStatus(Response $response): ?string
    {
        $status = $response->json('error.status');

        return is_string($status) && preg_match('/^[A-Z_]{3,40}$/', $status) === 1 ? $status : null;
    }

    private function retryAfter(Response $response): ?int
    {
        $header = $response->header('Retry-After');

        return is_numeric($header) ? max(0, (int) $header) : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(AiRequest $request): array
    {
        return [
            'systemInstruction' => ['parts' => [['text' => $request->instructions]]],
            'contents' => [['role' => 'user', 'parts' => [['text' => $request->material]]]],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'responseSchema' => $request->schema,
                'temperature' => 0.3,
            ],
        ];
    }
}
