<?php

namespace EasyAI\LaravelAI\Text;

use EasyAI\LaravelAI\AIManager;
use EasyAI\LaravelAI\Exceptions\ProviderException;
use EasyAI\LaravelAI\Exceptions\StructuredOutputException;

/**
 * Answers that must have a shape: the reply is asked for in the provider's own JSON mode (->format($schema)),
 * then checked against the schema here, and when it does not fit, the model is told what was wrong and asked
 * again (2 more tries by default). On top of it: classify(), extract() and translate(). Opt-in.
 *
 *     AI::structured('Read this invoice: ...', [
 *         'type' => 'object',
 *         'properties' => ['total' => ['type' => 'number'], 'due' => ['type' => 'string']],
 *         'required' => ['total'],
 *     ]);                                                   // ['total' => 1500, 'due' => '2027-01-10']
 *     AI::classify('My internet is down since morning', ['billing', 'outage', 'sales']);   // 'outage'
 *     AI::extract($email, ['name' => 'string', 'phone' => 'string', 'amount' => 'number']);
 *     AI::translate('Your bill is paid.', 'Bangla');
 */
class Structured
{
    public function __construct(protected AIManager $ai) {}

    /**
     * $options['mode']: 'schema' (default) sends the schema to the provider's own structured-output mode;
     * 'json' asks only for "valid JSON" and checks the shape here — for a schema a provider will not take
     * (when the provider answers 400/422 to the schema, this switches to 'json' by itself, once).
     *
     * @param array{provider?: string, model?: string, retries?: int, system?: string, max_tokens?: int, mode?: 'schema'|'json'} $options
     *
     * @throws StructuredOutputException when no try gave a reply that fits the schema
     */
    public function structured(string|array $prompt, array $schema, array $options = []): array
    {
        $messages = is_string($prompt) ? [['role' => 'user', 'content' => $prompt]] : $prompt;
        $instruction = 'Reply with JSON only (no text around it) that matches this JSON Schema: '
            . json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $tries = 1 + max(0, (int) ($options['retries'] ?? 2));
        $errors = [];
        $content = '';

        $mode = ($options['mode'] ?? 'schema') === 'json' ? 'json' : 'schema';

        for ($i = 0; $i < $tries; $i++) {
            $driver = $this->driver($options)->format($mode === 'json' ? 'json' : $schema)
                ->systemPrompt(trim(($options['system'] ?? '') . "\n\n" . $instruction));
            try {
                $response = $driver->chat($messages);
            } catch (ProviderException $e) {
                if ($mode === 'schema' && in_array($e->getCode(), [400, 422], true)) {
                    $mode = 'json';   // the provider did not take this schema: plain JSON mode, checked here
                    $i--;
                    continue;
                }
                throw $e;
            }
            $content = $response->getContent();
            $data = $response->getStructuredData() ?? self::decode($content);

            $errors = $data === null ? ['the reply is not a JSON object'] : SchemaValidator::validate($data, $schema);
            if ($errors === []) {
                return $data;
            }

            $messages[] = ['role' => 'assistant', 'content' => $content];
            $messages[] = ['role' => 'user', 'content' => 'That reply does not match the schema: '
                . implode('; ', array_slice($errors, 0, 10)) . '. Send the corrected JSON only.'];
        }

        throw new StructuredOutputException(
            'The AI reply did not match the schema after ' . $tries . ' tries: ' . implode('; ', array_slice($errors, 0, 5)),
            $errors, $content,
        );
    }

    /**
     * Picks one of $labels for $text. $labels is a list (['billing', 'outage']) or label => meaning
     * (['billing' => 'payments, invoices', ...]). Returns the label, or $options['default'] (null) if none fits.
     */
    public function classify(string $text, array $labels, array $options = []): ?string
    {
        $names = array_is_list($labels) ? array_map('strval', $labels) : array_map('strval', array_keys($labels));
        $list = array_is_list($labels)
            ? implode(', ', $names)
            : implode("\n", array_map(fn ($k, $v) => "- {$k}: {$v}", array_keys($labels), $labels));
        $none = '__none__';

        $data = $this->structured(
            "Which ONE of these labels fits the text best? If none fits, answer \"{$none}\".\n\nLABELS:\n{$list}\n\nTEXT:\n{$text}",
            ['type' => 'object', 'properties' => ['label' => ['type' => 'string', 'enum' => [...$names, $none]]],
                'required' => ['label'], 'additionalProperties' => false],
            $options,
        );

        return $data['label'] === $none ? ($options['default'] ?? null) : $data['label'];
    }

    /**
     * Pulls fields out of free text. $fields: name => type ('string', 'number', 'integer', 'boolean', 'array')
     * or name => a full JSON-Schema array. A field the text does not have comes back as null.
     */
    public function extract(string $text, array $fields, array $options = []): array
    {
        $properties = [];
        foreach ($fields as $name => $type) {
            $properties[$name] = is_array($type) ? $type : ['type' => [$type, 'null']];
        }
        // not 'required': a field the model leaves out is simply null below, no need to ask again
        $schema = ['type' => 'object', 'properties' => $properties];

        $data = $this->structured(
            "Take these fields from the text. Use null for a field the text does not give; never guess.\n\nTEXT:\n{$text}",
            $schema, $options + ['mode' => 'json'],   // nullable types are not taken by every provider's schema mode
        );

        $out = [];
        foreach (array_keys($properties) as $name) {   // the asked fields, in the asked order
            $out[$name] = $data[$name] ?? null;
        }

        return $out;
    }

    /** Translates $text into $language, keeping names, numbers, links and line breaks as they are. */
    public function translate(string $text, string $language, array $options = []): string
    {
        if (trim($text) === '') {
            return $text;
        }
        $from = !empty($options['from']) ? " from {$options['from']}" : '';
        $driver = $this->driver($options)->temperature(0.2)->systemPrompt(
            "You translate{$from} into {$language}. Reply with the translation only. Keep names, numbers, codes, links "
            . 'and line breaks as they are. Plain everyday words. Write only in ' . $language . ', never mixing in words or letters of another language.' . (!empty($options['instructions']) ? ' ' . $options['instructions'] : ''),
        );

        // the target language also in the message itself: small models follow it far better than the system prompt alone
        return trim($driver->chat([['role' => 'user', 'content' => "Translate into {$language}:\n\n{$text}"]])->getContent());
    }

    /** A copy of the provider, so the model / settings chosen here never stick to the shared driver. */
    protected function driver(array $o)
    {
        $driver = clone $this->ai->provider($o['provider'] ?? null);
        if (!empty($o['model'])) {
            $driver->model($o['model']);
        }
        if (!empty($o['max_tokens'])) {
            $driver->maxTokens((int) $o['max_tokens']);
        }

        return $driver->temperature((float) ($o['temperature'] ?? 0));
    }

    /** JSON out of a reply that may wrap it in ```json fences or a sentence. */
    public static function decode(string $content): ?array
    {
        $content = trim($content);
        if (preg_match('/```(?:json)?\s*(.+?)```/is', $content, $m)) {
            $content = trim($m[1]);
        }
        $data = json_decode($content, true);
        if (!is_array($data) && preg_match('/[\[{].*[\]}]/s', $content, $m)) {
            $data = json_decode($m[0], true);
        }

        return is_array($data) ? $data : null;
    }
}
