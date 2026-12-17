<?php

namespace App\Domain\Ai;

/**
 * Por que uma chamada à IA falhou. Decide se vale tentar de novo, se vale
 * passar ao próximo modelo da cadeia e qual mensagem o aluno vê.
 */
enum AiFailureReason: string
{
    /** Cota ou limite por minuto do provedor (HTTP 429). */
    case RateLimited = 'rate_limited';

    /** Provedor sobrecarregado (HTTP 503, "high demand"). */
    case Overloaded = 'overloaded';

    /** Erro interno do provedor (HTTP 500, 502, 504). */
    case ServerError = 'server_error';

    /** O provedor não respondeu no tempo limite. */
    case Timeout = 'timeout';

    /** Sem conexão com o provedor (DNS, rede, TLS). */
    case Unreachable = 'unreachable';

    /** Respondeu, mas o texto não era um objeto JSON. */
    case InvalidJson = 'invalid_json';

    /** A resposta foi cortada antes de terminar (limite de tokens). */
    case Truncated = 'truncated';

    /** O provedor recusou o conteúdo (filtros de segurança). */
    case Blocked = 'blocked';

    /** Chave ausente, inválida ou sem permissão (HTTP 401, 403). */
    case Misconfigured = 'misconfigured';

    /** O modelo configurado não existe ou não está disponível (HTTP 404). */
    case ModelNotFound = 'model_not_found';

    /** Pedido recusado como inválido (HTTP 400): esquema ou parâmetros. */
    case BadRequest = 'bad_request';

    /** Teto mensal de gasto atingido (IAS-03). */
    case BudgetExceeded = 'budget_exceeded';

    case Unknown = 'unknown';

    /**
     * Outra tentativa mais tarde (pela fila) pode dar certo.
     */
    public function retryable(): bool
    {
        return match ($this) {
            self::RateLimited, self::Overloaded, self::ServerError, self::Timeout,
            self::Unreachable, self::InvalidJson => true,
            default => false,
        };
    }

    /**
     * Vale repetir logo em seguida no mesmo modelo. Timeout fica de fora:
     * esperar o mesmo tempo de novo só atrasa o aluno, melhor trocar de modelo.
     */
    public function retrySameModel(): bool
    {
        return match ($this) {
            self::RateLimited, self::Overloaded, self::ServerError, self::InvalidJson => true,
            default => false,
        };
    }

    /**
     * Código gravado na aula (`failure_reason`) e traduzido no frontend.
     */
    public function lessonFailureCode(): string
    {
        return match ($this) {
            self::RateLimited => 'ai_rate_limited',
            self::Timeout => 'ai_timeout',
            self::Misconfigured, self::ModelNotFound, self::BadRequest => 'ai_misconfigured',
            self::Blocked => 'ai_blocked',
            self::InvalidJson, self::Truncated => 'ai_invalid_output',
            self::BudgetExceeded => 'ai_budget_reached',
            default => 'ai_unavailable',
        };
    }
}
