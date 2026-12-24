<?php

namespace EasyAI\LaravelAI\Drivers;

use EasyAI\LaravelAI\Agent\Tool;
use EasyAI\LaravelAI\Agent\ToolCall;
use EasyAI\LaravelAI\Contracts\AIResponseInterface;
use EasyAI\LaravelAI\Exceptions\ConnectionException;
use EasyAI\LaravelAI\Exceptions\ProviderException;
use EasyAI\LaravelAI\Response\AIResponse;
use EasyAI\LaravelAI\Support\MessageFormatter;
use Illuminate\Support\Facades\Http;

class AnthropicDriver extends AbstractDriver
{
    /**
     * Name of the synthetic forced tool used to implement ->format()
     * structured output — see doChat()'s "Structured output" comment.
     * Deliberately distinctive so it can never collide with a real
     * caller-defined Tool name.
     */
    private const STRUCTURED_TOOL_NAME = '__laravelai_structured_response';

    public function getProviderName(): string
    {
        return 'anthropic';
    }

    /**
     * What the current model's request shape allows. Newer Claude models
     * changed the Messages API in four ways this driver has to follow:
     *
     *  - sampling:     temperature/top_p/top_k are rejected (400) on
     *                  Opus 4.7+, Sonnet 5+, Haiku 5.5+, Fable/Mythos.
     *  - adaptive:     thinking is {type: adaptive} + output_config.effort;
     *                  {type: enabled, budget_tokens} is deprecated on 4.6
     *                  and rejected (400) on 4.7+ / 5.x.
     *  - nativeFormat: forced tool_choice (any/tool) is rejected (400) on
     *                  Opus 5.5, Sonnet 5.5, Fable/Mythos 5.1+, so ->format()
     *                  uses output_config.format there instead.
     *
     * Anything this can't place (older naming like claude-3-5-sonnet-...,
     * a custom/proxy model name) gets exactly the request it always got —
     * the old shape keeps working for every model that accepted it, so no
     * existing install changes behavior unless it is on a model that was
     * already failing.
     *
     * @return array{sampling: bool, adaptive: bool, nativeFormat: bool}
     */
    protected function modelCapabilities(): array
    {
        $legacy = ['sampling' => true, 'adaptive' => false, 'nativeFormat' => false];
        $model  = strtolower((string) $this->currentModel);

        if (preg_match('/claude-(fable|mythos)\b/', $model)) {
            return ['sampling' => false, 'adaptive' => true, 'nativeFormat' => true];
        }

        if (!preg_match('/claude-(opus|sonnet|haiku)-(\d+)(?:-(\d{1,2})(?!\d))?/', $model, $m)) {
            return $legacy;
        }

        $family  = $m[1];
        $version = (int) $m[2] + (isset($m[3]) ? (int) $m[3] / 10 : 0);

        return match ($family) {
            'opus'   => ['sampling' => $version < 4.7, 'adaptive' => $version >= 4.6, 'nativeFormat' => $version >= 5.5],
            'sonnet' => ['sampling' => $version < 5,   'adaptive' => $version >= 4.6, 'nativeFormat' => $version >= 5.5],
            'haiku'  => ['sampling' => $version < 5.5, 'adaptive' => $version >= 5,   'nativeFormat' => false],
        };
    }

    /**
     * Structured outputs (output_config.format) need additionalProperties:
     * false on every object and reject numeric/string-length constraints.
     * Schemas written for the old forced-tool path didn't need either, so
     * they are adjusted here rather than making every caller rewrite them.
     */
    protected static function strictSchema(array $schema): array
    {
        static $unsupported = [
            'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf',
            'minLength', 'maxLength', 'maxItems', 'uniqueItems',
        ];

        foreach ($unsupported as $key) {
            unset($schema[$key]);
        }
        if (isset($schema['minItems']) && $schema['minItems'] > 1) {
            unset($schema['minItems']);
        }

        if (($schema['type'] ?? null) === 'object' || isset($schema['properties'])) {
            $schema['additionalProperties'] = false;
        }

        foreach (['properties', '$defs', 'definitions'] as $mapKey) {
            if (isset($schema[$mapKey]) && is_array($schema[$mapKey])) {
                foreach ($schema[$mapKey] as $name => $sub) {
                    if (is_array($sub)) {
                        $schema[$mapKey][$name] = self::strictSchema($sub);
                    }
                }
            }
        }
        foreach (['anyOf', 'allOf', 'oneOf'] as $listKey) {
            if (isset($schema[$listKey]) && is_array($schema[$listKey])) {
                $schema[$listKey] = array_map(fn ($s) => is_array($s) ? self::strictSchema($s) : $s, $schema[$listKey]);
            }
        }
        if (isset($schema['items']) && is_array($schema['items'])) {
            $schema['items'] = self::strictSchema($schema['items']);
        }

        return $schema;
    }

    protected function doChat(array $messages): AIResponseInterface
    {
        $messages  = $this->prependSystemPrompt($messages);
        $formatted = MessageFormatter::normalize($messages, 'anthropic');
        $formatted['messages'] = MessageFormatter::toProviderContent($formatted['messages'], 'anthropic');
        $url       = rtrim($this->config['url'], '/') . '/messages';
        $isStream  = $this->streamCallback !== null;

        // ->format() is implemented here as a forced tool call (see below),
        // and handleStream() only decodes text/thinking deltas — it has no
        // parser for a streamed tool call's input_json_delta events. Rather
        // than silently returning empty content for this combination, fail
        // loudly: use ->format() with chat() (or drop ->stream() for this
        // call) on Anthropic specifically.
        if ($isStream && $this->currentFormat !== null) {
            throw new \BadMethodCallException(
                'Structured output (->format()) is not supported together with ->stream() on the Anthropic driver — the forced tool call this uses to get structured data isn\'t decodable from a text/thinking-only stream parser. Use ->format() with chat() instead.'
            );
        }

        $maxTokens = $this->getMaxTokens() ?? 2000;
        $caps      = $this->modelCapabilities();

        // Plain ->format('json') (no schema) on a model without forced tool
        // choice: there is no schema to constrain against, so ask for JSON
        // in the system prompt and decode the text reply below.
        $nativeFormat = $this->currentFormat !== null && $caps['nativeFormat'];
        if ($nativeFormat && !is_array($this->currentFormat)) {
            $jsonRule = 'Respond with only one valid JSON object and no other text.';
            $formatted['system'] = $formatted['system'] ? $formatted['system'] . "\n\n" . $jsonRule : $jsonRule;
        }

        $body = [
            'model'    => $this->currentModel,
            'messages' => $formatted['messages'],
            'stream'   => $isStream,
        ];

        if ($formatted['system']) {
            $body['system'] = $formatted['system'];
        }

        // Extended thinking. Anthropic requires max_tokens to exceed
        // budget_tokens, and rejects a custom temperature while thinking is
        // enabled (must be left at the API default) — both handled here so
        // ->think(true) alone is enough, no extra tuning required.
        //
        // Newer models (see modelCapabilities()) use adaptive thinking: the
        // model decides how much to think, steered by 'effort'. The
        // max_tokens floor is kept the same as the budget path so a
        // ->think(true) reply still has room for thinking plus the answer.
        $think = $this->currentThink ?? ($this->config['think'] ?? null);
        $outputConfig = [];
        if ($think) {
            $budgetTokens = (int) ($this->config['think_budget_tokens'] ?? 10000);
            $maxTokens    = max($maxTokens, $budgetTokens + 1024);
            $body['thinking'] = $caps['adaptive']
                // 'summarized' keeps the readable thinking text this driver
                // has always streamed; newer models default to an empty one.
                ? ['type' => 'adaptive', 'display' => $this->config['think_display'] ?? 'summarized']
                : ['type' => 'enabled', 'budget_tokens' => $budgetTokens];
        } elseif ($this->currentTemp !== null) {
            if ($caps['sampling']) {
                $body['temperature'] = $this->getTemperature();
            } else {
                // Sending it would be a 400 on this model; dropping it is
                // the only way the request can succeed at all.
                $this->log('Temperature not sent', ['model' => $this->currentModel, 'reason' => 'not supported by this model']);
            }
        }

        if ($caps['adaptive'] && !empty($this->config['effort'])) {
            $outputConfig['effort'] = $this->config['effort'];
        }

        $body['max_tokens'] = $maxTokens;

        if ($this->currentTools) {
            $body['tools'] = array_map(fn (Tool $t) => [
                'name'         => $t->name,
                'description'  => $t->description,
                'input_schema' => $t->parameters,
            ], $this->currentTools);
        }

        // Structured output — Anthropic has no native JSON-mode/response_format,
        // so this is built as a single forced tool call instead: a synthetic
        // tool whose input_schema is the requested shape (or a bare "object"
        // for a plain 'json' request, same guarantee as OpenAI's json_object
        // mode), with tool_choice pinned to it so the model can't do anything
        // but call it. Deliberately overrides $currentTools above rather than
        // merging with them — combining a real agent tool set with a forced
        // structured-output call isn't a coherent request (the model
        // couldn't choose a real tool if one is being forced), so schema
        // mode wins when both are set. The resulting tool_use block is
        // unpacked back into plain content/structured below, not surfaced
        // to the caller as a real tool call.
        if ($nativeFormat) {
            // Models without forced tool choice: real structured outputs.
            // The reply arrives as a JSON text block, decoded below.
            if (is_array($this->currentFormat)) {
                $outputConfig['format'] = ['type' => 'json_schema', 'schema' => self::strictSchema($this->currentFormat)];
            }
        } elseif ($this->currentFormat !== null) {
            $schema = is_array($this->currentFormat) ? $this->currentFormat : ['type' => 'object'];
            $body['tools'] = [[
                'name'         => self::STRUCTURED_TOOL_NAME,
                'description'  => 'Return the response as structured data in this exact shape.',
                'input_schema' => $schema,
            ]];
            $body['tool_choice'] = ['type' => 'tool', 'name' => self::STRUCTURED_TOOL_NAME];
        }

        if ($outputConfig) {
            $body['output_config'] = $outputConfig;
        }

        // Prompt caching (opt-in): the API caches the repeated start of the
        // request (system prompt, tools, earlier turns, RAG context) and
        // bills those tokens at a fraction of the price on the next call.
        if (!empty($this->config['prompt_cache'])) {
            $body['cache_control'] = ['type' => 'ephemeral'];
        }

        $this->log('Request', ['model' => $this->currentModel, 'messages_count' => count($formatted['messages'])]);

        try {
            if ($isStream) {
                return $this->handleStream($url, $body);
            }

            $response = $this->withRetry(
                Http::timeout($this->getTimeout())->withHeaders([
                    'x-api-key'         => $this->config['api_key'],
                    'anthropic-version' => $this->config['version'] ?? '2023-06-01',
                    'content-type'      => 'application/json',
                ])
            )->post($url, $body);

            if (!$response->successful()) {
                // A retired model answers 404 not_found_error. Installs with
                // a published config/ai.php keep their old model name after
                // a package update, so say what to change.
                $hint = $response->status() === 404 && str_contains($response->body(), 'model')
                    ? " (model '{$this->currentModel}' may be retired — set AI_ANTHROPIC_MODEL, e.g. claude-sonnet-5-5)"
                    : '';
                throw new ProviderException(
                    "Anthropic error: {$response->status()} - {$response->body()}{$hint}",
                    'anthropic',
                    ['status' => $response->status()],
                    $response->status()
                );
            }

            $data = $response->json();

            // Extract text and tool_use blocks. content can hold both (e.g. a
            // model "thinking out loud" in text before calling a tool), and
            // there can be more than one tool_use block (parallel tool calls).
            $content = '';
            $toolCalls = [];
            $structured = null;
            foreach ($data['content'] ?? [] as $block) {
                if (($block['type'] ?? '') === 'text') {
                    $content .= $block['text'];
                } elseif (($block['type'] ?? '') === 'tool_use') {
                    // The forced structured-output call above (this ->format()
                    // request's own synthetic tool, never a real caller tool)
                    // — unpack its input as the structured payload instead of
                    // surfacing it as a tool call the caller has to handle.
                    if (($block['name'] ?? '') === self::STRUCTURED_TOOL_NAME) {
                        $structured = $block['input'] ?? [];
                        $content = json_encode($structured);
                        continue;
                    }
                    $toolCalls[] = new ToolCall(
                        id:        $block['id'] ?? null,
                        name:      $block['name'] ?? '',
                        arguments: $block['input'] ?? [],
                    );
                }
            }

            if ($nativeFormat && $structured === null) {
                // Tolerate a ```json fence around the reply (only possible
                // on the schema-less 'json' path; a schema reply is bare).
                $json = preg_replace('/^\s*```(?:json)?\s*|\s*```\s*$/i', '', $content);
                $decoded = json_decode($json, true);
                if (is_array($decoded)) {
                    $structured = $decoded;
                    $content    = $json;
                }
            }

            if (($data['stop_reason'] ?? null) === 'refusal') {
                // Newer models can decline a request with HTTP 200 and no
                // text. Not thrown (that would break callers that already
                // handle an empty reply); logged so it is not invisible.
                $this->log('Refusal', ['model' => $this->currentModel, 'details' => $data['stop_details'] ?? null]);
            }

            $result = new AIResponse(
                content:             $content,
                promptTokens:        $data['usage']['input_tokens'] ?? 0,
                completionTokens:    $data['usage']['output_tokens'] ?? 0,
                model:               $data['model'] ?? $this->currentModel,
                provider:            'anthropic',
                raw:                 $data,
                toolCalls:           $toolCalls,
                rawAssistantMessage: $data['content'] ?? [],
                structured:          $structured,
            );

            $this->log('Response', ['tokens' => $result->getTotalTokens()]);
            $this->resetOverrides();

            return $result;
        } catch (ProviderException $e) {
            $this->resetOverrides();
            throw $e;
        } catch (\Throwable $e) {
            $this->resetOverrides();
            throw new ConnectionException(
                "Anthropic connection failed: {$e->getMessage()}",
                'anthropic',
                ['url' => $url],
                0,
                $e
            );
        }
    }

    /**
     * Also reassembles tool_use blocks from content_block_start/_delta/_stop
     * events — needed so AbstractDriver::run() can stream every turn without
     * losing the ability to detect and execute a tool call. Confirmed
     * against Anthropic's own streaming docs: each content block (text OR
     * tool_use) gets its own index; a tool_use block's content_block_start
     * carries id/name complete with an empty input:{} placeholder, then one
     * or more content_block_delta/input_json_delta events each carry a
     * partial_json *string* fragment — concatenated by index, JSON-decoded
     * only once the stream ends (mirrors OpenAI's delta.tool_calls, in
     * Anthropic's own block/event shape rather than OpenAI's flatter one).
     */
    protected function handleStream(string $url, array $body): AIResponseInterface
    {
        $callback = $this->streamCallback;
        $fullContent = '';
        $inputTokens = 0;
        $outputTokens = 0;
        $stopReason = null;
        /** @var array<int, array{type: string, text?: string, id?: ?string, name?: string, input?: string}> $blocks */
        $blocks = [];

        $response = Http::timeout($this->getTimeout())
            ->withHeaders([
                'x-api-key'         => $this->config['api_key'],
                'anthropic-version' => $this->config['version'] ?? '2023-06-01',
                'content-type'      => 'application/json',
            ])
            ->withOptions(['stream' => true])
            ->post($url, $body);

        $this->failIfStreamRejected($response);

        $stream = $response->toPsrResponse()->getBody();
        $buffer = '';

        // Extended thinking streams a separate thinking_delta ahead of the
        // real text_delta. Forwarded as a distinctly-tagged chunk (2nd
        // callback arg), gated by reflection the same way as Ollama's
        // thinking support — a legacy single-parameter callback never
        // receives it, rather than silently getting reasoning text merged
        // into its content.
        $callbackAcceptsType = (new \ReflectionFunction(\Closure::fromCallable($callback)))->getNumberOfParameters() > 1;

        $handleLine = function (string $line) use ($callback, $callbackAcceptsType, &$fullContent, &$inputTokens, &$outputTokens, &$blocks, &$stopReason) {
            $line = trim($line);
            if (!str_starts_with($line, 'data: ')) {
                return;
            }
            $json = json_decode(substr($line, 6), true);
            if (!$json) {
                return;
            }

            $type  = $json['type'] ?? '';
            $index = $json['index'] ?? 0;

            if ($type === 'content_block_start') {
                $block = $json['content_block'] ?? [];
                $blocks[$index] = match ($block['type'] ?? '') {
                    'tool_use' => ['type' => 'tool_use', 'id' => $block['id'] ?? null, 'name' => $block['name'] ?? '', 'input' => ''],
                    // Thinking blocks must go back unchanged (signature
                    // included) in the next request of a tool loop, or
                    // newer models reject/ignore the continuation.
                    'thinking'          => ['type' => 'thinking', 'thinking' => $block['thinking'] ?? '', 'signature' => $block['signature'] ?? ''],
                    'redacted_thinking' => ['type' => 'redacted_thinking', 'data' => $block['data'] ?? ''],
                    default             => ['type' => 'text', 'text' => ''],
                };
            }

            if ($type === 'content_block_delta') {
                $deltaType = $json['delta']['type'] ?? '';

                if ($deltaType === 'signature_delta') {
                    $blocks[$index]['signature'] = ($blocks[$index]['signature'] ?? '') . ($json['delta']['signature'] ?? '');
                } elseif ($deltaType === 'thinking_delta') {
                    $thinkChunk = $json['delta']['thinking'] ?? '';
                    if (($blocks[$index]['type'] ?? '') === 'thinking') {
                        $blocks[$index]['thinking'] .= $thinkChunk;
                    }
                    if ($thinkChunk !== '' && $callbackAcceptsType) {
                        $callback($thinkChunk, 'thinking');
                    }
                } elseif ($deltaType === 'input_json_delta') {
                    $blocks[$index]['input'] = ($blocks[$index]['input'] ?? '') . ($json['delta']['partial_json'] ?? '');
                } else {
                    $chunk = $json['delta']['text'] ?? '';
                    if ($chunk !== '') {
                        $fullContent .= $chunk;
                        $blocks[$index]['text'] = ($blocks[$index]['text'] ?? '') . $chunk;
                        $callbackAcceptsType ? $callback($chunk, 'content') : $callback($chunk);
                    }
                }
            }
            if ($type === 'message_delta') {
                $outputTokens = $json['usage']['output_tokens'] ?? $outputTokens;
                $stopReason   = $json['delta']['stop_reason'] ?? $stopReason;
            }
            if ($type === 'message_start') {
                $inputTokens = $json['message']['usage']['input_tokens'] ?? 0;
            }
        };

        while (!$stream->eof()) {
            $buffer .= $stream->read(1024);
            $lines = explode("\n", $buffer);
            $buffer = array_pop($lines);

            foreach ($lines as $line) {
                $handleLine($line);
            }
        }
        // A final line with no trailing newline (arrives in the same read()
        // that hits EOF) would otherwise sit in $buffer unparsed.
        $handleLine($buffer);

        $toolCalls = [];
        $rawContentBlocks = [];
        ksort($blocks); // preserve block order, not accumulation-completion order
        foreach ($blocks as $block) {
            // A delta can in principle arrive for an index this parser never
            // saw a content_block_start for (defensive, not expected from a
            // real Anthropic stream, which always sends one first) — treat
            // it as a text block rather than crashing on a missing 'type'.
            if (($block['type'] ?? '') === 'thinking' || ($block['type'] ?? '') === 'redacted_thinking') {
                $rawContentBlocks[] = $block;
            } elseif (($block['type'] ?? 'text') === 'tool_use') {
                $input = json_decode($block['input'] ?: '{}', true) ?: [];
                $toolCalls[] = new ToolCall(id: $block['id'], name: $block['name'], arguments: $input);
                $rawContentBlocks[] = ['type' => 'tool_use', 'id' => $block['id'], 'name' => $block['name'], 'input' => $input];
            } elseif (($block['text'] ?? '') !== '') {
                $rawContentBlocks[] = ['type' => 'text', 'text' => $block['text']];
            }
        }

        $this->resetOverrides();

        return new AIResponse(
            content:             $fullContent,
            promptTokens:        $inputTokens,
            completionTokens:    $outputTokens ?: $this->estimateTokens($fullContent),
            model:               $this->currentModel,
            provider:            'anthropic',
            raw:                 $stopReason !== null ? ['stop_reason' => $stopReason] : [],
            toolCalls:           $toolCalls,
            rawAssistantMessage: $rawContentBlocks ?: null,
        );
    }

    /**
     * @param array{call: ToolCall, result: mixed}[] $results
     */
    protected function appendToolExchange(array $messages, AIResponseInterface $response, array $results): array
    {
        $messages[] = ['role' => 'assistant', 'content' => $response->getRawAssistantMessage() ?? []];

        $toolResultBlocks = [];
        foreach ($results as $r) {
            $toolResultBlocks[] = [
                'type'        => 'tool_result',
                'tool_use_id' => $r['call']->id,
                'content'     => is_string($r['result']) ? $r['result'] : json_encode($r['result']),
            ];
        }
        $messages[] = ['role' => 'user', 'content' => $toolResultBlocks];

        return $messages;
    }

    public function health(): bool
    {
        // GET /v1/models/{model} is free and checks both the key and that
        // the configured model still exists. (This used to send a real,
        // billed one-token message on every health check.)
        try {
            $headers = [
                'x-api-key'         => $this->config['api_key'],
                'anthropic-version' => $this->config['version'] ?? '2023-06-01',
            ];
            $base = rtrim($this->config['url'], '/');

            $response = Http::timeout(10)->withHeaders($headers)
                ->get($base . '/models/' . rawurlencode((string) $this->currentModel));

            if ($response->successful()) {
                return true;
            }

            // A proxy/gateway set via AI_ANTHROPIC_URL may not serve the
            // models endpoint at all: there, keep the old check (a one-token
            // message) rather than reporting a working setup as down.
            $isOfficialApi = str_contains($base, 'api.anthropic.com');
            if ($isOfficialApi || !in_array($response->status(), [404, 405], true)) {
                return false;
            }

            return Http::timeout(10)->withHeaders($headers + ['content-type' => 'application/json'])
                ->post($base . '/messages', [
                    'model'      => $this->currentModel,
                    'max_tokens' => 1,
                    'messages'   => [['role' => 'user', 'content' => 'Hi']],
                ])->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    public function models(): array
    {
        // Live list from GET /v1/models, so a retired model never shows up
        // and a new one does without a package release. Falls back to a
        // short static list when there is no key, no network, or a proxy
        // URL without that endpoint.
        try {
            $response = Http::timeout(10)
                ->withHeaders([
                    'x-api-key'         => $this->config['api_key'],
                    'anthropic-version' => $this->config['version'] ?? '2023-06-01',
                ])
                ->get(rtrim($this->config['url'], '/') . '/models', ['limit' => 100]);

            if ($response->successful()) {
                $ids = array_column($response->json('data', []), 'id');
                if ($ids) {
                    return $ids;
                }
            }
        } catch (\Throwable) {
            // fall through to the static list
        }

        return [
            'claude-opus-5-5',
            'claude-sonnet-5-5',
            'claude-haiku-5-5',
        ];
    }
}
