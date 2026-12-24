<?php

namespace EasyAI\LaravelAI\Tests\Feature;

use EasyAI\LaravelAI\Agent\Tool;
use EasyAI\LaravelAI\Drivers\AnthropicDriver;
use EasyAI\LaravelAI\Exceptions\ProviderException;
use EasyAI\LaravelAI\Facades\AI;
use EasyAI\LaravelAI\Tests\TestCase;
use Illuminate\Support\Facades\Http;

/**
 * Newer Claude models reject parts of the request this driver used to
 * send (temperature, thinking budget_tokens, forced tool_choice). Each
 * test here checks one rule on a newer model, and — for every rule — that
 * an older model still gets exactly the old request.
 */
class AnthropicModernModelsTest extends TestCase
{
    private const SCHEMA = [
        'type'       => 'object',
        'properties' => [
            'city'   => ['type' => 'string', 'minLength' => 2],
            'temp_c' => ['type' => 'number', 'minimum' => -90],
            'tags'   => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]]],
        ],
        'required'   => ['city', 'temp_c'],
    ];

    private function fakeText(string $text = 'ok'): void
    {
        Http::fake([
            'api.anthropic.com/*' => Http::response([
                'content'     => [['type' => 'text', 'text' => $text]],
                'stop_reason' => 'end_turn',
                'usage'       => ['input_tokens' => 3, 'output_tokens' => 3],
            ]),
        ]);
    }

    private function body(): array
    {
        $sent = Http::recorded()->first();
        return $sent[0]->data();
    }

    private function caps(string $model): array
    {
        $driver = AI::provider('anthropic')->model($model);
        $method = new \ReflectionMethod(AnthropicDriver::class, 'modelCapabilities');
        return $method->invoke($driver);
    }

    // ─── Model detection ──────────────────────────────────────────

    public function test_model_detection_keeps_old_models_on_the_old_request_shape(): void
    {
        $legacy = ['sampling' => true, 'adaptive' => false, 'nativeFormat' => false];

        $this->assertSame($legacy, $this->caps('claude-sonnet-4-20250514'));
        $this->assertSame($legacy, $this->caps('claude-opus-4-5-20251101'));
        $this->assertSame($legacy, $this->caps('claude-haiku-4-5'));
        $this->assertSame($legacy, $this->caps('claude-3-5-sonnet-20241022'));
        $this->assertSame($legacy, $this->caps('my-company-proxy-model'));
    }

    public function test_model_detection_for_newer_models(): void
    {
        $this->assertSame(['sampling' => true, 'adaptive' => true, 'nativeFormat' => false], $this->caps('claude-sonnet-4-6'));
        $this->assertSame(['sampling' => false, 'adaptive' => true, 'nativeFormat' => false], $this->caps('claude-opus-4-7'));
        $this->assertSame(['sampling' => false, 'adaptive' => true, 'nativeFormat' => false], $this->caps('claude-opus-5'));
        $this->assertSame(['sampling' => false, 'adaptive' => true, 'nativeFormat' => true], $this->caps('claude-opus-5-5'));
        $this->assertSame(['sampling' => false, 'adaptive' => true, 'nativeFormat' => true], $this->caps('claude-sonnet-5-5'));
        $this->assertSame(['sampling' => false, 'adaptive' => true, 'nativeFormat' => false], $this->caps('claude-haiku-5-5'));
        $this->assertSame(['sampling' => false, 'adaptive' => true, 'nativeFormat' => true], $this->caps('claude-fable-5-2'));
        // Platform-prefixed ids (Bedrock style) are recognized too.
        $this->assertSame(['sampling' => false, 'adaptive' => true, 'nativeFormat' => true], $this->caps('us.anthropic.claude-opus-5-5'));
    }

    // ─── Temperature ──────────────────────────────────────────────

    public function test_temperature_is_not_sent_to_a_model_that_rejects_it(): void
    {
        $this->fakeText();

        AI::provider('anthropic')->model('claude-sonnet-5-5')->temperature(0.5)->chat([['role' => 'user', 'content' => 'Hi']]);

        $this->assertArrayNotHasKey('temperature', $this->body());
    }

    public function test_temperature_is_still_sent_to_an_older_model(): void
    {
        $this->fakeText();

        AI::provider('anthropic')->model('claude-sonnet-4-6')->temperature(0.5)->chat([['role' => 'user', 'content' => 'Hi']]);

        $this->assertSame(0.5, $this->body()['temperature']);
    }

    // ─── Thinking + effort ────────────────────────────────────────

    public function test_think_on_a_newer_model_sends_adaptive_thinking_not_a_budget(): void
    {
        $this->fakeText();

        AI::provider('anthropic')->model('claude-opus-5-5')->think(true)->chat([['role' => 'user', 'content' => 'Hi']]);

        $body = $this->body();
        $this->assertSame(['type' => 'adaptive', 'display' => 'summarized'], $body['thinking']);
        $this->assertGreaterThanOrEqual(11024, $body['max_tokens']);
        $this->assertArrayNotHasKey('temperature', $body);
    }

    public function test_effort_is_sent_only_to_models_that_take_it(): void
    {
        config(['ai.providers.anthropic.effort' => 'low']);
        $this->fakeText();

        AI::provider('anthropic')->model('claude-sonnet-5-5')->chat([['role' => 'user', 'content' => 'Hi']]);
        AI::provider('anthropic')->model('claude-sonnet-4-20250514')->chat([['role' => 'user', 'content' => 'Hi']]);

        $recorded = Http::recorded();
        $this->assertSame(['effort' => 'low'], $recorded[0][0]->data()['output_config']);
        $this->assertArrayNotHasKey('output_config', $recorded[1][0]->data());
    }

    // ─── Structured output ────────────────────────────────────────

    public function test_format_schema_on_a_model_without_forced_tools_uses_native_structured_output(): void
    {
        $this->fakeText('{"city":"Dhaka","temp_c":31}');

        $response = AI::provider('anthropic')->model('claude-sonnet-5-5')
            ->format(self::SCHEMA)
            ->chat([['role' => 'user', 'content' => 'Weather in Dhaka?']]);

        $body = $this->body();
        $this->assertArrayNotHasKey('tool_choice', $body);
        $this->assertArrayNotHasKey('tools', $body);

        $schema = $body['output_config']['format']['schema'];
        $this->assertSame('json_schema', $body['output_config']['format']['type']);
        $this->assertFalse($schema['additionalProperties']);
        $this->assertFalse($schema['properties']['tags']['items']['additionalProperties']);
        $this->assertArrayNotHasKey('minLength', $schema['properties']['city']);
        $this->assertArrayNotHasKey('minimum', $schema['properties']['temp_c']);
        $this->assertSame(['city', 'temp_c'], $schema['required']);

        $this->assertSame(['city' => 'Dhaka', 'temp_c' => 31], $response->getStructuredData());
        $this->assertFalse($response->hasToolCalls());
    }

    public function test_format_json_on_a_model_without_forced_tools_asks_in_the_system_prompt(): void
    {
        $this->fakeText("```json\n{\"ok\":true}\n```");

        $response = AI::provider('anthropic')->model('claude-opus-5-5')
            ->format('json')
            ->chat([['role' => 'system', 'content' => 'Be brief.'], ['role' => 'user', 'content' => 'Hi']]);

        $body = $this->body();
        $this->assertArrayNotHasKey('tool_choice', $body);
        $this->assertStringStartsWith('Be brief.', $body['system']);
        $this->assertStringContainsString('valid JSON object', $body['system']);
        $this->assertSame(['ok' => true], $response->getStructuredData());
        $this->assertSame('{"ok":true}', $response->getContent());
    }

    public function test_format_on_a_model_that_still_allows_forced_tools_keeps_the_old_tool_call(): void
    {
        Http::fake([
            'api.anthropic.com/*' => Http::response([
                'content' => [['type' => 'tool_use', 'name' => '__laravelai_structured_response', 'input' => ['city' => 'Rome', 'temp_c' => 20]]],
                'usage'   => ['input_tokens' => 3, 'output_tokens' => 3],
            ]),
        ]);

        $response = AI::provider('anthropic')->model('claude-opus-5')
            ->format(self::SCHEMA)
            ->chat([['role' => 'user', 'content' => 'Weather in Rome?']]);

        $body = $this->body();
        $this->assertSame(['type' => 'tool', 'name' => '__laravelai_structured_response'], $body['tool_choice']);
        $this->assertSame(self::SCHEMA, $body['tools'][0]['input_schema']);
        $this->assertSame(['city' => 'Rome', 'temp_c' => 20], $response->getStructuredData());
    }

    // ─── Streaming tool loop keeps thinking blocks ────────────────

    public function test_streamed_tool_loop_sends_the_thinking_block_back_with_its_signature(): void
    {
        $sse = fn (array $events) => implode("\n", array_map(fn ($e) => 'data: ' . json_encode($e), $events)) . "\n\n";

        $first = $sse([
            ['type' => 'message_start', 'message' => ['usage' => ['input_tokens' => 10]]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'thinking', 'thinking' => '', 'signature' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'thinking_delta', 'thinking' => 'Need the weather tool.']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'signature_delta', 'signature' => 'sig-abc']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'get_weather', 'input' => new \stdClass()]],
            ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"city":"Paris"}']],
            ['type' => 'content_block_stop', 'index' => 1],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use'], 'usage' => ['output_tokens' => 20]],
        ]);
        $second = $sse([
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Sunny.']],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn']],
        ]);

        Http::fake(['api.anthropic.com/*' => Http::sequence()->push($first)->push($second)]);

        $tool = Tool::make('get_weather', 'Weather for a city.', ['type' => 'object', 'properties' => ['city' => ['type' => 'string']]], fn (array $a) => 'Sunny in ' . $a['city']);

        $response = AI::provider('anthropic')->model('claude-sonnet-5-5')->think(true)->tools([$tool])
            ->run([['role' => 'user', 'content' => 'Weather in Paris?']], 5, null, function () {});

        $this->assertSame('Sunny.', $response->getContent());

        $assistant = Http::recorded()[1][0]->data()['messages'][1];
        $this->assertSame('assistant', $assistant['role']);
        $this->assertSame(['type' => 'thinking', 'thinking' => 'Need the weather tool.', 'signature' => 'sig-abc'], $assistant['content'][0]);
        $this->assertSame('tool_use', $assistant['content'][1]['type']);
    }

    // ─── models() + errors ────────────────────────────────────────

    public function test_models_uses_the_live_list_and_falls_back_when_it_fails(): void
    {
        Http::fake(['api.anthropic.com/v1/models*' => Http::response(['data' => [['id' => 'claude-opus-5-5'], ['id' => 'claude-haiku-5-5']]])]);
        $this->assertSame(['claude-opus-5-5', 'claude-haiku-5-5'], AI::provider('anthropic')->models());
    }

    public function test_models_falls_back_to_current_models_offline(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response('', 500)]);
        $this->assertContains('claude-sonnet-5-5', AI::provider('anthropic')->models());
        $this->assertNotContains('claude-sonnet-4-20250514', AI::provider('anthropic')->models());
    }

    public function test_a_retired_model_404_says_what_to_change(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response(['type' => 'error', 'error' => ['type' => 'not_found_error', 'message' => 'model: claude-sonnet-4-20250514']], 404)]);

        try {
            AI::provider('anthropic')->model('claude-sonnet-4-20250514')->chat([['role' => 'user', 'content' => 'Hi']]);
            $this->fail('Expected ProviderException');
        } catch (ProviderException $e) {
            $this->assertStringContainsString('AI_ANTHROPIC_MODEL', $e->getMessage());
        }
    }
}
