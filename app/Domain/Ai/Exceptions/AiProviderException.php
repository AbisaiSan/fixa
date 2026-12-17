<?php

namespace App\Domain\Ai\Exceptions;

use App\Domain\Ai\AiFailureReason;
use RuntimeException;

/**
 * Falha do provedor de IA. A mensagem nunca carrega texto do aluno (IAS-04).
 *
 * Além do `retryable` (a fila repete o job), guarda o motivo classificado e
 * metadados escalares para log e para a tabela ai_calls.
 */
class AiProviderException extends RuntimeException
{
    /**
     * @param  list<array{provider: string|null, model: string|null, reason: string, http_status: int|null}>  $trail  Tentativas que levaram a esta falha, quando houve fallback.
     */
    public function __construct(
        string $message,
        public readonly bool $retryable = false,
        public readonly AiFailureReason $reason = AiFailureReason::Unknown,
        public readonly ?int $httpStatus = null,
        public readonly ?string $provider = null,
        public readonly ?string $model = null,
        public readonly ?int $retryAfterSeconds = null,
        public readonly ?string $apiStatus = null,
        public readonly array $trail = [],
    ) {
        parent::__construct($message);
    }

    /**
     * Cria a falha a partir do motivo, que define se vale repetir.
     */
    public static function because(
        AiFailureReason $reason,
        string $message,
        ?int $httpStatus = null,
        ?string $provider = null,
        ?string $model = null,
        ?int $retryAfterSeconds = null,
        ?string $apiStatus = null,
    ): self {
        return new self(
            $message,
            retryable: $reason->retryable(),
            reason: $reason,
            httpStatus: $httpStatus,
            provider: $provider,
            model: $model,
            retryAfterSeconds: $retryAfterSeconds,
            apiStatus: $apiStatus,
        );
    }

    /**
     * Código gravado na aula para o aluno ver a mensagem certa.
     */
    public function failureCode(): string
    {
        return $this->reason->lessonFailureCode();
    }

    /**
     * Resumo escalar para log, sem conteúdo do aluno.
     *
     * @return array<string, mixed>
     */
    public function logContext(): array
    {
        return array_filter([
            'provider' => $this->provider,
            'model' => $this->model,
            'reason' => $this->reason->value,
            'http_status' => $this->httpStatus,
            'api_status' => $this->apiStatus,
            'retryable' => $this->retryable,
            'retry_after' => $this->retryAfterSeconds,
        ], fn ($value) => $value !== null);
    }
}
