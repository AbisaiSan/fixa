<?php

namespace App\Providers;

use App\Domain\Ai\Contracts\AiProvider;
use App\Domain\Ai\Prompts\PromptLibrary;
use App\Domain\Ai\Providers\FakeAiProvider;
use App\Domain\Ai\Providers\FallbackProvider;
use App\Domain\Ai\Providers\GeminiProvider;
use App\Domain\Lessons\Scanning\ClamAvScanner;
use App\Domain\Lessons\Scanning\FakeVirusScanner;
use App\Domain\Lessons\Scanning\VirusScanner;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

/**
 * Escolhe o provedor de IA pela configuração (FIXA_AI_PROVIDER).
 */
class AiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(FakeAiProvider::class);
        $this->app->singleton(PromptLibrary::class, fn () => new PromptLibrary(resource_path('prompts')));

        $this->app->singleton(FakeVirusScanner::class);
        $this->app->singleton(VirusScanner::class, fn ($app) => config('fixa.antivirus.driver') === 'clamav'
            ? new ClamAvScanner((string) config('fixa.antivirus.host'), (int) config('fixa.antivirus.port'))
            : $app->make(FakeVirusScanner::class));

        $this->app->singleton(AiProvider::class, fn ($app) => match (config('fixa.ai.provider')) {
            'fake' => $app->make(FakeAiProvider::class),
            'gemini' => $this->geminiChain($app->make(Http::class)),
            default => throw new InvalidArgumentException('Unknown AI provider ['.config('fixa.ai.provider').'].'),
        });
    }

    /**
     * Gemini com cadeia de modelos (ADR 0008): o principal e, depois, os
     * modelos de GEMINI_FALLBACK_MODELS, cada um servindo as duas faixas.
     */
    private function geminiChain(Http $http): AiProvider
    {
        $make = fn (string $strong, string $light) => new GeminiProvider(
            http: $http,
            apiKey: (string) config('services.gemini.key'),
            baseUrl: (string) config('services.gemini.url'),
            strongModel: $strong,
            lightModel: $light,
            timeoutSeconds: (int) config('services.gemini.timeout'),
        );

        $strong = (string) config('services.gemini.models.strong');
        $light = (string) config('services.gemini.models.light');
        $chain = [$make($strong, $light)];

        foreach ((array) config('services.gemini.fallback_models') as $model) {
            if (is_string($model) && $model !== '' && $model !== $strong && $model !== $light) {
                $chain[] = $make($model, $model);
            }
        }

        return new FallbackProvider($chain, (int) config('fixa.ai.attempts_per_model'), (int) config('fixa.ai.retry_delay_ms'));
    }
}
