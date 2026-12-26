<?php

namespace EasyAI\LaravelAI\Tests\Feature;

use EasyAI\LaravelAI\Exceptions\BudgetExceededException;
use EasyAI\LaravelAI\Facades\AI;
use EasyAI\LaravelAI\Response\AIResponse;
use EasyAI\LaravelAI\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\AssertionFailedError;

/** v2.24.0: AI::fake() for tests, and the opt-in spend limits (config('ai.budget')). */
class FakeAndBudgetTest extends TestCase
{
    use RefreshDatabase;

    public function test_fake_answers_every_provider_and_records_requests(): void
    {
        Http::fake();
        AI::fake(['one', ['ok' => true], new AIResponse('built', 1, 1, 'm', 'p')]);

        $this->assertSame('one', AI::provider('openai')->model('gpt-x')->systemPrompt('Be short')->chat([['role' => 'user', 'content' => 'Hi']])->getContent());
        $this->assertSame(['ok' => true], AI::chat([['role' => 'user', 'content' => 'json please']])->getStructuredData());
        $this->assertSame('built', ai('third'));
        $this->assertSame('', AI::provider('custom:anything')->chat([['role' => 'user', 'content' => 'four']])->getContent());

        Http::assertNothingSent();
        AI::assertSentCount(4);
        AI::assertSent(fn ($r) => $r['provider'] === 'openai' && $r['model'] === 'gpt-x' && $r['system'] === 'Be short');
        AI::assertSent(fn ($r) => $r['provider'] === 'custom:anything');
        AI::assertNotSent(fn ($r) => $r['prompt'] === 'never');
        $this->assertTrue(AI::isFaking());
    }

    public function test_fake_assertions_fail_when_they_should(): void
    {
        AI::fake();
        AI::assertNothingSent();

        $this->expectException(AssertionFailedError::class);
        AI::assertSent();
    }

    public function test_fake_streams_throws_and_stops(): void
    {
        $fake = AI::fake(['streamed', new \RuntimeException('down')]);
        $chunks = [];

        AI::provider()->stream([['role' => 'user', 'content' => 'x']], function ($c) use (&$chunks) { $chunks[] = $c; });
        $this->assertSame(['streamed'], $chunks);

        try {
            AI::chat([['role' => 'user', 'content' => 'y']]);
            $this->fail('expected the queued exception');
        } catch (\RuntimeException $e) {
            $this->assertSame('down', $e->getMessage());
        }
        $this->assertSame([0.5, 0.5], $fake->embedding([0.5, 0.5])->embed('a'));

        AI::stopFaking();
        $this->assertFalse(AI::isFaking());
        $this->assertNotInstanceOf(\EasyAI\LaravelAI\Testing\FakeDriver::class, AI::provider('openai'));
    }

    private function spend(string $provider, float $usd, ?string $at = null): void
    {
        DB::table('ai_usage_logs')->insert([
            'provider' => $provider, 'model' => 'm', 'kind' => 'chat', 'prompt_tokens' => 0, 'completion_tokens' => 0,
            'image_count' => 0, 'estimated_cost' => $usd, 'created_at' => $at ?? now(),
        ]);
    }

    private function openaiOk(): void
    {
        Http::fake(['api.openai.com/*' => Http::response(['choices' => [['message' => ['content' => 'paid answer']]], 'usage' => [], 'model' => 'gpt-4o-mini'])]);
    }

    public function test_budget_off_by_default_changes_nothing(): void
    {
        $this->openaiOk();
        $this->spend('openai', 999);

        $this->assertSame('paid answer', AI::provider('openai')->chat([['role' => 'user', 'content' => 'x']])->getContent());
    }

    public function test_over_the_daily_limit_throws(): void
    {
        $this->openaiOk();
        config(['ai.budget.enabled' => true, 'ai.budget.daily' => 1.0, 'ai.budget.cache_seconds' => 0]);
        $this->spend('openai', 0.6);
        $this->spend('openai', 0.6, now()->subDay()->toDateTimeString());   // yesterday does not count

        $this->assertSame('paid answer', AI::provider('openai')->chat([['role' => 'user', 'content' => 'x']])->getContent());

        $this->spend('openai', 0.5);
        try {
            AI::provider('openai')->systemPrompt('left over?')->chat([['role' => 'user', 'content' => 'x']]);
            $this->fail('expected BudgetExceededException');
        } catch (BudgetExceededException $e) {
            $this->assertStringContainsString('daily limit $1.00 reached ($1.10 spent)', $e->getMessage());
        }
        Http::assertSentCount(1);
        $this->assertEqualsWithDelta(1.1, AI::spend('today'), 0.0001);
        $this->assertEqualsWithDelta(1.7, AI::spend('month'), 0.0001);
    }

    public function test_over_a_provider_limit_falls_back_to_ollama_with_the_same_request(): void
    {
        Http::fake([
            'api.openai.com/*'        => Http::response(['choices' => [['message' => ['content' => 'paid']]], 'usage' => [], 'model' => 'gpt-4o-mini']),
            '127.0.0.1:11434/api/chat' => Http::response(['message' => ['content' => 'local answer'], 'model' => 'llama3.1:8b']),
        ]);
        config(['ai.budget.enabled' => true, 'ai.budget.providers' => ['openai' => ['monthly' => 5]],
            'ai.budget.fallback' => 'ollama', 'ai.budget.cache_seconds' => 0]);
        $this->spend('openai', 5);
        $this->spend('ollama', 100);   // exempt: local, never stopped

        $out = AI::provider('openai')->systemPrompt('Be short')->chat([['role' => 'user', 'content' => 'x']]);

        $this->assertSame('local answer', $out->getContent());
        $sent = Http::recorded();
        $this->assertCount(1, $sent);
        $this->assertStringContainsString('11434', $sent[0][0]->url());
        $this->assertSame('Be short', $sent[0][0]->data()['messages'][0]['content']);

        // the openai driver's own settings were cleared, nothing leaks into its next call
        config(['ai.budget.enabled' => false]);
        AI::provider('openai')->chat([['role' => 'user', 'content' => 'y']]);
        $this->assertSame('user', Http::recorded()[1][0]->data()['messages'][0]['role']);
    }
}
