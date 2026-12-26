<?php

namespace EasyAI\LaravelAI\Testing;

use EasyAI\LaravelAI\Contracts\AIResponseInterface;
use EasyAI\LaravelAI\Drivers\AbstractDriver;
use EasyAI\LaravelAI\Response\AIResponse;
use PHPUnit\Framework\Assert;

/**
 * Stands in for every provider after AI::fake(): no request leaves the app, each chat() gets the next queued
 * reply, and every request is kept for the assert*() methods. A queued reply can be a string, an array (sent
 * back as JSON and as structured data), an AIResponse, or a closure fn (array $messages, array $request) that
 * returns one of those. When the queue is empty, the fallback reply is used ('' unless set).
 *
 *     AI::fake(['Hello!', ['label' => 'outage']]);
 *     ... code under test ...
 *     AI::assertSent(fn (array $request) => str_contains($request['prompt'], 'internet'));
 *     AI::assertSentCount(2);
 */
class FakeDriver extends AbstractDriver
{
    /**
     * Queue, recorded requests, fallback and embedding live in one shared object, so a clone of this driver
     * (the text helpers work on a copy of the provider) still takes from the same queue and records here.
     * recorded: array<int, array{provider, model, messages, prompt, system, format, temperature, tools}>
     */
    protected \stdClass $state;

    protected string $name = 'fake';

    public function __construct(array $responses = [])
    {
        parent::__construct(['model' => 'fake-model']);
        $this->state = (object) ['queue' => array_values($responses), 'recorded' => [], 'fallback' => '', 'embedding' => [0.1, 0.2, 0.3]];
    }

    /** The provider name requests are recorded under (AI::fake() sets it per provider() call). */
    public function as(string $provider): static
    {
        $this->name = $provider;

        return $this;
    }

    public function push(mixed ...$responses): static
    {
        array_push($this->state->queue, ...$responses);

        return $this;
    }

    public function fallback(mixed $response): static
    {
        $this->state->fallback = $response;

        return $this;
    }

    /** The vector embed() returns for every input. */
    public function embedding(array $vector): static
    {
        $this->state->embedding = $vector;

        return $this;
    }

    protected function doChat(array $messages): AIResponseInterface
    {
        $all = $this->prependSystemPrompt($messages);
        $last = '';
        foreach (array_reverse($messages) as $m) {
            if (($m['role'] ?? '') === 'user') {
                $last = is_string($m['content'] ?? null) ? $m['content'] : json_encode($m['content'] ?? '');
                break;
            }
        }
        $request = [
            'provider'    => $this->name,
            'model'       => $this->currentModel,
            'messages'    => $all,
            'prompt'      => $last,
            'system'      => $this->currentSystemPrompt,
            'format'      => $this->currentFormat,
            'temperature' => $this->currentTemp,
            'tools'       => array_map(fn ($t) => $t->name ?? null, $this->currentTools),
        ];
        $this->state->recorded[] = $request;

        $reply = $this->state->queue !== [] ? array_shift($this->state->queue) : $this->state->fallback;
        if ($reply instanceof \Closure) {
            $reply = $reply($all, $request);
        }
        if ($reply instanceof \Throwable) {
            $this->resetOverrides();
            throw $reply;
        }

        $callback = $this->streamCallback;
        $this->resetOverrides();
        if ($reply instanceof AIResponseInterface) {
            return $reply;
        }

        $content = is_array($reply) ? json_encode($reply, JSON_UNESCAPED_UNICODE) : (string) $reply;
        if ($callback !== null && $content !== '') {
            $callback($content);
        }

        return new AIResponse(
            content: $content,
            promptTokens: $this->estimateTokens(json_encode($all)),
            completionTokens: $this->estimateTokens($content),
            model: $this->currentModel,
            provider: $this->name,
            structured: is_array($reply) ? $reply : ($request['format'] !== null ? (json_decode($content, true) ?: null) : null),
        );
    }

    /** Fake replies are never cached (each call must take the next queued reply) and never count against a budget. */
    protected function shouldCache(): bool
    {
        return false;
    }

    protected function checkBudget(array $messages): ?AIResponseInterface
    {
        return null;
    }

    protected function appendToolExchange(array $messages, AIResponseInterface $response, array $results): array
    {
        $messages[] = ['role' => 'assistant', 'content' => $response->getContent()];
        foreach ($results as $r) {
            $messages[] = ['role' => 'tool', 'content' => is_string($r) ? $r : json_encode($r)];
        }

        return $messages;
    }

    public function embed(string|array $input): array
    {
        return is_array($input) ? array_map(fn () => $this->state->embedding, $input) : $this->state->embedding;
    }

    public function health(): bool
    {
        return true;
    }

    public function models(): array
    {
        return [$this->currentModel];
    }

    public function getProviderName(): string
    {
        return $this->name;
    }

    /** @return array<int, array> every request so far, oldest first */
    public function recorded(): array
    {
        return $this->state->recorded;
    }

    public function assertSent(?callable $check = null): void
    {
        $hits = $check === null ? $this->state->recorded : array_filter($this->state->recorded, $check);
        Assert::assertNotEmpty($hits, 'No AI request matching the check was sent.');
    }

    public function assertNotSent(callable $check): void
    {
        Assert::assertEmpty(array_filter($this->state->recorded, $check), 'An AI request matching the check was sent.');
    }

    public function assertSentCount(int $count): void
    {
        Assert::assertCount($count, $this->state->recorded, "Expected {$count} AI request(s), " . count($this->state->recorded) . ' sent.');
    }

    public function assertNothingSent(): void
    {
        Assert::assertEmpty($this->state->recorded, count($this->state->recorded) . ' AI request(s) were sent, none expected.');
    }
}
