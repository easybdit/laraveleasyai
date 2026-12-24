<?php

namespace EasyAI\LaravelAI\Tests\Feature;

use EasyAI\LaravelAI\Agent\Tool;
use EasyAI\LaravelAI\Exceptions\ProviderException;
use EasyAI\LaravelAI\Facades\AI;
use EasyAI\LaravelAI\Response\AIResponse;
use EasyAI\LaravelAI\Support\ModelLifecycle;
use EasyAI\LaravelAI\Tests\TestCase;
use Illuminate\Support\Facades\Http;

/**
 * v2.23.0: streamed errors, OpenAI reasoning models, Anthropic health and
 * prompt caching, stop reasons, the model shutdown list and the doctor.
 * Each new rule has a test proving the old request is unchanged.
 */
class ReliabilityTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('ai.providers.gemini', [
            'driver' => 'gemini', 'api_key' => 'test-key',
            'url' => 'https://generativelanguage.googleapis.com/v1beta',
            'model' => 'gemini-3.6-flash', 'timeout' => 30, 'options' => [],
        ]);
        $app['config']->set('ai.providers.groq', [
            'driver' => 'groq', 'api_key' => 'test-key',
            'url' => 'https://api.groq.com/openai/v1',
            'model' => 'openai/gpt-oss-120b', 'timeout' => 30,
            'options' => ['temperature' => 0.7, 'max_tokens' => 100],
        ]);
    }

    private function sentBody(int $i = 0): array
    {
        return Http::recorded()[$i][0]->data();
    }

    private function openaiOk(): void
    {
        Http::fake(['api.openai.com/*' => Http::response([
            'choices' => [['message' => ['content' => 'ok'], 'finish_reason' => 'stop']],
            'usage'   => ['prompt_tokens' => 1, 'completion_tokens' => 1],
        ])]);
    }

    // ─── Streamed errors are real errors ──────────────────────────

    public static function streamProviders(): array
    {
        return [
            'openai'    => ['openai', 'api.openai.com/*'],
            'anthropic' => ['anthropic', 'api.anthropic.com/*'],
            'gemini'    => ['gemini', 'generativelanguage.googleapis.com/*'],
            'ollama'    => ['ollama', '127.0.0.1:11434/*'],
            'deepseek'  => ['deepseek', 'api.deepseek.com/*'],
        ];
    }

    /** @dataProvider streamProviders */
    #[\PHPUnit\Framework\Attributes\DataProvider('streamProviders')]
    public function test_a_rejected_stream_throws_instead_of_returning_an_empty_reply(string $provider, string $url): void
    {
        Http::fake([$url => Http::response(['error' => ['message' => 'Invalid API key']], 401)]);

        try {
            AI::provider($provider)->stream([['role' => 'user', 'content' => 'Hi']], function () {});
            $this->fail("{$provider}: expected an exception");
        } catch (ProviderException $e) {
            $this->assertStringContainsString('401', $e->getMessage());
            $this->assertStringContainsString('Invalid API key', $e->getMessage());
        }
    }

    public function test_a_successful_stream_still_works(): void
    {
        $sse = "data: " . json_encode(['choices' => [['delta' => ['content' => 'Hello']]]]) . "\n\ndata: [DONE]\n\n";
        Http::fake(['api.openai.com/*' => Http::response($sse)]);

        $out = '';
        $r = AI::provider('openai')->stream([['role' => 'user', 'content' => 'Hi']], function ($c) use (&$out) { $out .= $c; });

        $this->assertSame('Hello', $out);
        $this->assertSame('Hello', $r->getContent());
    }

    // ─── OpenAI reasoning models ──────────────────────────────────

    public function test_reasoning_model_gets_max_completion_tokens_and_no_temperature(): void
    {
        $this->openaiOk();

        AI::provider('openai')->model('gpt-6-luna')->temperature(0.3)->chat([['role' => 'user', 'content' => 'Hi']]);

        $body = $this->sentBody();
        $this->assertArrayNotHasKey('temperature', $body);
        $this->assertArrayNotHasKey('max_tokens', $body);
        $this->assertSame(8192, $body['max_completion_tokens']);
        $this->assertArrayNotHasKey('reasoning_effort', $body);
    }

    public function test_reasoning_effort_config_and_luna_tool_rule(): void
    {
        config(['ai.providers.openai.reasoning_effort' => 'low']);
        $this->openaiOk();
        $tool = Tool::make('t', 'Test tool', ['type' => 'object', 'properties' => new \stdClass()], fn () => 'x');

        AI::provider('openai')->model('gpt-5.4')->chat([['role' => 'user', 'content' => 'Hi']]);
        AI::provider('openai')->model('gpt-6-luna')->tools([$tool])->chat([['role' => 'user', 'content' => 'Hi']]);

        $this->assertSame('low', $this->sentBody(0)['reasoning_effort']);
        // OpenAI: function calling on gpt-6-luna via Chat Completions only with 'none'.
        $this->assertSame('none', $this->sentBody(1)['reasoning_effort']);
    }

    public function test_reasoning_model_detection(): void
    {
        $this->openaiOk();
        foreach (['o3', 'o4-mini', 'gpt-5', 'gpt-5.4', 'gpt-6-luna'] as $m) {
            AI::provider('openai')->model($m)->chat([['role' => 'user', 'content' => 'Hi']]);
        }
        foreach (['gpt-4o-mini', 'gpt-4.1', 'omni-moderation-latest'] as $m) {
            AI::provider('openai')->model($m)->chat([['role' => 'user', 'content' => 'Hi']]);
        }

        $recorded = Http::recorded();
        for ($i = 0; $i < 5; $i++) {
            $this->assertArrayHasKey('max_completion_tokens', $recorded[$i][0]->data(), "request {$i}");
        }
        for ($i = 5; $i < 8; $i++) {
            $this->assertSame(100, $recorded[$i][0]->data()['max_tokens'], "request {$i}");
            $this->assertArrayHasKey('temperature', $recorded[$i][0]->data());
        }
    }

    public function test_older_openai_model_and_openai_compatible_providers_are_unchanged(): void
    {
        Http::fake([
            'api.openai.com/*' => Http::response(['choices' => [['message' => ['content' => 'ok']]], 'usage' => []]),
            'api.groq.com/*'   => Http::response(['choices' => [['message' => ['content' => 'ok']]], 'usage' => []]),
        ]);

        AI::provider('openai')->chat([['role' => 'user', 'content' => 'Hi']]); // gpt-4o-mini
        AI::provider('groq')->model('openai/gpt-5-compatible')->chat([['role' => 'user', 'content' => 'Hi']]);

        foreach ([0, 1] as $i) {
            $body = $this->sentBody($i);
            $this->assertSame(0.7, $body['temperature']);
            $this->assertSame(100, $body['max_tokens']);
            $this->assertArrayNotHasKey('max_completion_tokens', $body);
        }
    }

    // ─── Anthropic health + prompt caching ────────────────────────

    public function test_anthropic_health_uses_the_free_models_endpoint(): void
    {
        Http::fake(['api.anthropic.com/v1/models/*' => Http::response(['id' => 'claude-sonnet-4-20250514'])]);

        $this->assertTrue(AI::provider('anthropic')->health());

        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r->method() === 'GET' && str_ends_with($r->url(), '/models/claude-sonnet-4-20250514'));
    }

    public function test_anthropic_health_on_a_proxy_without_models_endpoint_falls_back_to_a_ping(): void
    {
        config(['ai.providers.anthropic.url' => 'https://gateway.example.com/anthropic/v1']);
        Http::fake([
            'gateway.example.com/anthropic/v1/models/*' => Http::response('Not Found', 404),
            'gateway.example.com/anthropic/v1/messages' => Http::response(['content' => [], 'usage' => []]),
        ]);

        $this->assertTrue(AI::provider('anthropic')->health());
    }

    public function test_anthropic_health_reports_a_bad_key(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response(['error' => ['type' => 'authentication_error']], 401)]);

        $this->assertFalse(AI::provider('anthropic')->health());
    }

    public function test_anthropic_prompt_cache_is_off_by_default_and_on_when_configured(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => 'ok']], 'usage' => []])]);

        AI::provider('anthropic')->chat([['role' => 'user', 'content' => 'Hi']]);
        config(['ai.providers.anthropic.prompt_cache' => true]);
        app('laravel-ai')->forgetDrivers();
        AI::provider('anthropic')->chat([['role' => 'user', 'content' => 'Hi']]);

        $this->assertArrayNotHasKey('cache_control', $this->sentBody(0));
        $this->assertSame(['type' => 'ephemeral'], $this->sentBody(1)['cache_control']);
    }

    // ─── Stop reasons ─────────────────────────────────────────────

    public function test_stop_reason_refusal_and_truncation_helpers(): void
    {
        $make = fn (array $raw) => new AIResponse('', 1, 1, 'm', 'p', $raw);

        $this->assertTrue($make(['stop_reason' => 'refusal'])->wasRefused());
        $this->assertTrue($make(['choices' => [['finish_reason' => 'content_filter']]])->wasRefused());
        $this->assertTrue($make(['choices' => [['message' => ['refusal' => 'I cannot help'], 'finish_reason' => 'stop']]])->wasRefused());
        $this->assertTrue($make(['candidates' => [['finishReason' => 'SAFETY']]])->wasRefused());
        $this->assertTrue($make(['promptFeedback' => ['blockReason' => 'SAFETY']])->wasRefused());
        $this->assertFalse($make(['stop_reason' => 'end_turn'])->wasRefused());
        $this->assertFalse($make([])->wasRefused());

        $this->assertTrue($make(['stop_reason' => 'max_tokens'])->wasTruncated());
        $this->assertTrue($make(['choices' => [['finish_reason' => 'length']]])->wasTruncated());
        $this->assertSame('STOP', $make(['candidates' => [['finishReason' => 'STOP']]])->getStopReason());
        $this->assertNull($make([])->getStopReason());
    }

    public function test_anthropic_stream_keeps_the_stop_reason(): void
    {
        $sse = implode("\n", [
            'data: ' . json_encode(['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Hi']]),
            'data: ' . json_encode(['type' => 'message_delta', 'delta' => ['stop_reason' => 'max_tokens'], 'usage' => ['output_tokens' => 1]]),
        ]) . "\n\n";
        Http::fake(['api.anthropic.com/*' => Http::response($sse)]);

        $r = AI::provider('anthropic')->stream([['role' => 'user', 'content' => 'Hi']], function () {});

        $this->assertSame('max_tokens', $r->getStopReason());
        $this->assertTrue($r->wasTruncated());
    }

    // ─── Model shutdown list + doctor ─────────────────────────────

    public function test_model_lifecycle(): void
    {
        $day = new \DateTimeImmutable('2026-12-24');

        $this->assertSame('retired', ModelLifecycle::check('anthropic', 'claude-sonnet-4-20250514', $day)['status']);
        $this->assertSame('retiring', ModelLifecycle::check('openai', 'gpt-4o-mini', $day)['status']);
        $this->assertSame('gpt-6-luna', ModelLifecycle::check('openai', 'gpt-4o-mini', $day)['replacement']);
        $this->assertSame('retired', ModelLifecycle::check('openai', 'gpt-4o-mini', new \DateTimeImmutable('2027-01-14'))['status']);
        $this->assertNull(ModelLifecycle::check('anthropic', 'claude-sonnet-5-5', $day));
        $this->assertNull(ModelLifecycle::check('openai', null, $day));
    }

    public function test_shipped_defaults_are_not_on_the_shutdown_list(): void
    {
        // Guards against shipping a dead default again.
        $config = require __DIR__ . '/../../config/ai.php';
        $today  = new \DateTimeImmutable('now');

        foreach ($config['providers'] as $name => $p) {
            $life = ModelLifecycle::check($p['driver'] ?? $name, $p['model'] ?? null, $today);
            $this->assertTrue($life === null || $life['status'] !== 'retired', "{$name} default {$p['model']} is shut down");
        }
    }

    public function test_doctor_flags_a_shut_down_model_and_fails(): void
    {
        config(['ai.default' => 'anthropic']);

        $this->artisan('laravelai:doctor', ['--offline' => true])
            ->expectsOutputToContain('claude-sonnet-4-20250514 was shut down on 2026-06-15')
            ->expectsOutputToContain('AI_ANTHROPIC_MODEL=claude-sonnet-5-5')
            ->assertExitCode(1);
    }

    public function test_doctor_passes_a_good_setup(): void
    {
        config([
            'ai.default'   => 'anthropic',
            'ai.providers' => ['anthropic' => array_merge(config('ai.providers.anthropic'), ['model' => 'claude-sonnet-5-5'])],
        ]);
        Http::fake(['api.anthropic.com/v1/models/*' => Http::response(['id' => 'claude-sonnet-5-5'])]);

        $this->artisan('laravelai:doctor')
            ->expectsOutputToContain('anthropic (claude-sonnet-5-5): reachable, key accepted')
            ->assertExitCode(0);
    }

    public function test_doctor_reports_a_missing_key(): void
    {
        config([
            'ai.default'   => 'openai',
            'ai.providers' => ['openai' => array_merge(config('ai.providers.openai'), ['api_key' => null])],
        ]);

        $this->artisan('laravelai:doctor', ['--offline' => true])
            ->expectsOutputToContain('openai: no API key')
            ->expectsOutputToContain('AI_OPENAI_KEY')
            ->assertExitCode(1);
    }
}
