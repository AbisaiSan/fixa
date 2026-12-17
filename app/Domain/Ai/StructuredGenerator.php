<?php

namespace App\Domain\Ai;

use App\Domain\Ai\Contracts\AiProvider;
use App\Domain\Ai\Contracts\OutputSchema;
use App\Domain\Ai\Exceptions\AiOutputInvalidException;
use App\Domain\Ai\Exceptions\AiProviderException;
use App\Domain\Ai\Prompts\PromptLibrary;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Gera saída estruturada e confiável (J2-B8, IAS-02): monta o prompt
 * versionado, chama o provedor, valida contra o esquema, tenta uma vez de
 * novo se vier inválida e, depois, falha com AiOutputInvalidException.
 *
 * Falhas temporárias do provedor (limite, servidor fora) sobem como
 * AiProviderException e são repetidas pela fila, com espera entre tentativas.
 */
final class StructuredGenerator
{
    public const MAX_ATTEMPTS = 2;

    public function __construct(
        private AiProvider $provider,
        private PromptLibrary $prompts,
        private AiUsage $usage,
    ) {}

    /**
     * @param  array<string, string>  $variables
     */
    public function generate(
        AiTask $task,
        OutputSchema $schema,
        string $material,
        array $variables = [],
        AiCallContext $context = new AiCallContext,
    ): AiResponse {
        $prompt = $this->prompts->build($task, $material, $variables);
        $request = new AiRequest(
            task: $task,
            promptVersion: $prompt->version,
            instructions: $prompt->instructions,
            material: $prompt->material,
            schema: $schema->providerSchema(),
        );

        $failed = [];

        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            $this->usage->ensureWithinBudget();

            $started = hrtime(true);

            try {
                $response = $this->provider->generate($request);
            } catch (AiProviderException $exception) {
                $duration = $this->elapsedMilliseconds($started);
                $this->usage->record($task, $prompt->version, null, 'error', $context, $this->provider->name(), $exception, $duration);

                // Só IDs e metadados: a mensagem da falha nunca leva texto do aluno (IAS-04).
                Log::error('ai.generation_failed', $exception->logContext() + [
                    'task' => $task->value,
                    'template_version' => $prompt->version,
                    'lesson_id' => $context->lessonId,
                    'user_id' => $context->userId,
                    'attempt' => $attempt,
                    'duration_ms' => $duration,
                    'trail' => $exception->trail,
                ]);

                throw $exception;
            }

            $duration = $this->elapsedMilliseconds($started);
            $validator = Validator::make($response->data, $schema->rules());
            $this->usage->record($task, $prompt->version, $response, $validator->passes() ? 'ok' : 'invalid', $context, $this->provider->name(), null, $duration);

            if ($validator->fails()) {
                // Nomes dos campos que falharam, nunca os valores.
                Log::warning('ai.output_invalid', [
                    'task' => $task->value,
                    'template_version' => $prompt->version,
                    'provider' => $response->provider,
                    'model' => $response->model,
                    'lesson_id' => $context->lessonId,
                    'attempt' => $attempt,
                    'failed_fields' => array_keys($validator->failed()),
                ]);
            }

            if ($validator->passes()) {
                return new AiResponse(
                    data: $validator->validated(),
                    provider: $response->provider,
                    model: $response->model,
                    inputTokens: $response->inputTokens,
                    outputTokens: $response->outputTokens,
                );
            }

            $failed = array_keys($validator->failed());
        }

        throw new AiOutputInvalidException($failed);
    }

    private function elapsedMilliseconds(int $startedAt): int
    {
        return (int) round((hrtime(true) - $startedAt) / 1_000_000);
    }
}
