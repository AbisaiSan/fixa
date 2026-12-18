<?php

namespace App\Jobs;

use App\Domain\Ai\Exceptions\AiBudgetExceeded;
use App\Domain\Ai\Exceptions\AiOutputInvalidException;
use App\Domain\Ai\Exceptions\AiProviderException;
use App\Domain\Cards\CardGenerator;
use App\Domain\Lessons\Extraction\TextExtractor;
use App\Domain\Lessons\LessonRejected;
use App\Domain\Lessons\LessonReviewer;
use App\Domain\Lessons\LessonStatus;
use App\Domain\Lessons\WordCounter;
use App\Domain\Plan\RefreshUpcomingPlan;
use App\Domain\Practice\ActivityGenerator;
use App\Domain\Practice\ReadingGenerator;
use App\Models\Lesson;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Processa a aula na fila (J2-B11): antivírus e extração, depois a revisão,
 * os cartões, a escrita e a leitura pela IA. O envio responde na hora e a
 * tela acompanha os estados.
 *
 * Falhas temporárias (IA sobrecarregada, antivírus fora) tentam de novo com
 * espera. Recusas e saída inválida da IA terminam a aula como "falhou",
 * guardando só o código do motivo (IAS-04).
 */
#[Tries(4)]
#[Backoff([20, 60, 180])]
#[Timeout(300)]
class ProcessLesson implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    public function __construct(public int $lessonId) {}

    public function handle(TextExtractor $extractor, LessonReviewer $reviewer, CardGenerator $cards, ActivityGenerator $activities, ReadingGenerator $reading, RefreshUpcomingPlan $plan): void
    {
        $lesson = Lesson::withoutGlobalScopes()->find($this->lessonId);

        if ($lesson === null || ! $lesson->status->isProcessing()) {
            return;
        }

        try {
            if (in_array($lesson->status, [LessonStatus::Queued, LessonStatus::Extracting], true)) {
                $this->extract($lesson, $extractor);
            }

            if ($lesson->status === LessonStatus::Generating) {
                // Numa retentativa da fila a revisão já feita não é paga de novo.
                if ($lesson->review_generated_at === null) {
                    $reviewer->review($lesson);
                }
                // Cartões na mesma tarefa, só na primeira geração (J3-B1).
                $cards->generate($lesson);
                // Sessão de escrita da aula, também só na primeira geração (J4-B1).
                $activities->generate($lesson);
                // Texto de leitura da aula (J4-B6).
                $reading->generate($lesson);
                $lesson->transitionTo(LessonStatus::Validating);
            }

            if ($lesson->status === LessonStatus::Validating) {
                $lesson->transitionTo(LessonStatus::Ready);
                // A aula entra no plano no mesmo dia (J5-B3, PLA-05).
                $plan->for($lesson->user);
            }
        } catch (LessonRejected $exception) {
            Log::info('lesson.rejected', $this->context($lesson) + ['failure_code' => $exception->reason]);
            $lesson->transitionTo(LessonStatus::Failed, $exception->reason);
        } catch (AiOutputInvalidException $exception) {
            Log::warning('lesson.ai_output_invalid', $this->context($lesson) + ['failed_fields' => $exception->failedFields]);
            $lesson->transitionTo(LessonStatus::Failed, 'ai_invalid_output');
        } catch (AiBudgetExceeded) {
            Log::warning('lesson.ai_budget_reached', $this->context($lesson));
            $lesson->transitionTo(LessonStatus::Failed, 'ai_budget_reached');
        } catch (AiProviderException $exception) {
            if ($exception->retryable) {
                // A fila tenta de novo com espera; o motivo fica no log de cada tentativa.
                Log::warning('lesson.ai_retry_scheduled', $this->context($lesson) + $exception->logContext());

                throw $exception;
            }

            Log::error('lesson.ai_failed', $this->context($lesson) + $exception->logContext() + ['failure_code' => $exception->failureCode()]);
            $lesson->transitionTo(LessonStatus::Failed, $exception->failureCode());
        } catch (Throwable $exception) {
            // Bug ou falha de infraestrutura (banco, disco, antivírus): registra e deixa a fila repetir.
            Log::error('lesson.processing_error', $this->context($lesson) + ['exception' => $exception]);

            throw $exception;
        }
    }

    /**
     * Esgotadas as tentativas, a aula aparece como "falhou" com "tentar de novo".
     */
    public function failed(?Throwable $exception): void
    {
        $lesson = Lesson::withoutGlobalScopes()->find($this->lessonId);
        $code = $exception instanceof AiProviderException ? $exception->failureCode() : 'processing_failed';

        Log::error('lesson.failed_for_good', [
            'lesson_id' => $this->lessonId,
            'failure_code' => $code,
            'exception' => $exception,
        ] + ($exception instanceof AiProviderException ? $exception->logContext() : []));

        if ($lesson !== null && $lesson->status->canTransitionTo(LessonStatus::Failed)) {
            $lesson->transitionTo(LessonStatus::Failed, $code);
        }
    }

    /**
     * Só IDs e metadados (IAS-04).
     *
     * @return array<string, mixed>
     */
    private function context(Lesson $lesson): array
    {
        return [
            'lesson_id' => $lesson->id,
            'user_id' => $lesson->user_id,
            'status' => $lesson->status->value,
            'attempt' => $this->job?->attempts() ?? 1,
        ];
    }

    private function extract(Lesson $lesson, TextExtractor $extractor): void
    {
        if ($lesson->status === LessonStatus::Queued) {
            $lesson->transitionTo(LessonStatus::Extracting);
        }

        $text = $extractor->extract($lesson);
        $lesson->forceFill(['extracted_text' => $text, 'word_count' => WordCounter::count($text)])->save();
        $lesson->transitionTo(LessonStatus::Generating);
    }
}
