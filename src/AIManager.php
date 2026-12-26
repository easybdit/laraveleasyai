<?php

namespace EasyAI\LaravelAI;

use EasyAI\LaravelAI\Contracts\AIProviderInterface;
use EasyAI\LaravelAI\Drivers\AnthropicDriver;
use EasyAI\LaravelAI\Drivers\CustomDriver;
use EasyAI\LaravelAI\Drivers\DeepSeekDriver;
use EasyAI\LaravelAI\Drivers\GeminiDriver;
use EasyAI\LaravelAI\Drivers\GroqDriver;
use EasyAI\LaravelAI\Drivers\OllamaDriver;
use EasyAI\LaravelAI\Drivers\OpenAIDriver;
use EasyAI\LaravelAI\Drivers\TogetherDriver;
use EasyAI\LaravelAI\Exceptions\AIException;
use EasyAI\LaravelAI\Support\Budget;
use EasyAI\LaravelAI\Support\TokenEstimator;
use EasyAI\LaravelAI\Testing\FakeDriver;
use EasyAI\LaravelAI\Text\Structured;
use EasyAI\LaravelAI\Text\Summarizer;
use Illuminate\Support\Manager;

/**
 * @method AIProviderInterface provider(string $name = null)
 */
class AIManager extends Manager
{
    /** Set by fake(): every provider() / driver() call gets it instead of a real provider. */
    protected ?FakeDriver $fake = null;

    /**
     * Tests: no AI request leaves the app from here on. Each chat() gets the next of $responses (a string,
     * an array for structured data, an AIResponse, a Throwable to throw, or fn (array $messages, array $request)).
     * Check what was sent with AI::assertSent(fn ($request) => ...), assertSentCount(), assertNothingSent().
     */
    public function fake(array $responses = []): FakeDriver
    {
        return $this->fake = new FakeDriver($responses);
    }

    public function isFaking(): bool
    {
        return $this->fake !== null;
    }

    /** Ends fake() — later calls reach the real providers again. */
    public function stopFaking(): void
    {
        $this->fake = null;
    }

    public function driver($driver = null)
    {
        if ($this->fake !== null) {
            return $this->fake->as($driver ?? $this->getDefaultDriver());
        }

        return parent::driver($driver);
    }

    /** Summary of text of any length; see Text\Summarizer for the options (style, language, provider, model, ...). */
    public function summarize(string $text, array $options = []): string
    {
        return (new Summarizer($this))->summarize($text, $options);
    }

    /** A reply that matches the JSON $schema, checked and retried; see Text\Structured. */
    public function structured(string|array $prompt, array $schema, array $options = []): array
    {
        return (new Structured($this))->structured($prompt, $schema, $options);
    }

    /** One of $labels (a list, or label => meaning) for $text, or $options['default'] when none fits. */
    public function classify(string $text, array $labels, array $options = []): ?string
    {
        return (new Structured($this))->classify($text, $labels, $options);
    }

    /** Fields (name => type) taken from free text; a field the text does not give is null. */
    public function extract(string $text, array $fields, array $options = []): array
    {
        return (new Structured($this))->extract($text, $fields, $options);
    }

    public function translate(string $text, string $language, array $options = []): string
    {
        return (new Structured($this))->translate($text, $language, $options);
    }

    /** Estimated USD spent today / this month (from the usage log), see config('ai.budget'). */
    public function spend(string $period = 'today', ?string $provider = null): float
    {
        return Budget::spent($period, $provider);
    }

    public function getDefaultDriver(): string
    {
        return $this->config->get('ai.default', 'ollama');
    }

    /**
     * Alias for driver() — more readable. Also the entry point for named
     * custom (OpenAI-compatible) endpoints via "custom:slug", since
     * Manager's create{Driver}Driver() convention can't address a
     * config('ai.custom_providers') entry by an arbitrary key.
     */
    public function provider(?string $name = null): AIProviderInterface
    {
        $name ??= $this->getDefaultDriver();

        if ($this->fake !== null) {
            return $this->fake->as($name);
        }

        if (str_starts_with($name, 'custom:')) {
            return $this->custom(substr($name, 7));
        }

        return $this->driver($name);
    }

    /**
     * Resolve a named custom (OpenAI-compatible) provider from
     * config('ai.custom_providers.<key>'). Not cached by Manager's driver
     * registry — each call builds a fresh instance, matching how the other
     * drivers behave once forgetDrivers() is called between requests.
     */
    public function custom(string $key): CustomDriver
    {
        $config = $this->config->get("ai.custom_providers.{$key}");

        if (!$config) {
            throw new AIException("Custom AI provider [{$key}] is not configured.", "custom:{$key}");
        }

        return new CustomDriver($config, "custom:{$key}");
    }

    protected function createOllamaDriver(): OllamaDriver
    {
        return new OllamaDriver($this->getProviderConfig('ollama'));
    }

    protected function createOpenaiDriver(): OpenAIDriver
    {
        return new OpenAIDriver($this->getProviderConfig('openai'));
    }

    protected function createAnthropicDriver(): AnthropicDriver
    {
        return new AnthropicDriver($this->getProviderConfig('anthropic'));
    }

    protected function createDeepseekDriver(): DeepSeekDriver
    {
        return new DeepSeekDriver($this->getProviderConfig('deepseek'));
    }

    protected function createGeminiDriver(): GeminiDriver
    {
        return new GeminiDriver($this->getProviderConfig('gemini'));
    }

    protected function createGroqDriver(): GroqDriver
    {
        return new GroqDriver($this->getProviderConfig('groq'));
    }

    protected function createTogetherDriver(): TogetherDriver
    {
        return new TogetherDriver($this->getProviderConfig('together'));
    }

    protected function getProviderConfig(string $name): array
    {
        $config = $this->config->get("ai.providers.{$name}");

        if (!$config) {
            throw new AIException("AI provider [{$name}] is not configured.", $name);
        }

        return $config;
    }

    /**
     * Estimate tokens for a string or messages array.
     */
    public function estimateTokens(string|array $input): int
    {
        if (is_string($input)) {
            return TokenEstimator::estimate($input);
        }

        return TokenEstimator::estimateMessages($input);
    }

    public function rag(): \EasyAI\LaravelAI\RAG\RAGManager
{
    return $this->container->make(\EasyAI\LaravelAI\RAG\RAGManager::class);
}

}
