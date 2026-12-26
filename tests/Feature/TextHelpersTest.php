<?php

namespace EasyAI\LaravelAI\Tests\Feature;

use EasyAI\LaravelAI\Exceptions\StructuredOutputException;
use EasyAI\LaravelAI\Facades\AI;
use EasyAI\LaravelAI\Tests\TestCase;
use EasyAI\LaravelAI\Text\SchemaValidator;
use EasyAI\LaravelAI\Text\Summarizer;
use Illuminate\Support\Facades\Http;

/** v2.24.0: summarize(), structured() + classify/extract/translate, all run through AI::fake(). */
class TextHelpersTest extends TestCase
{
    public function test_short_text_is_summarized_in_one_call_without_markdown(): void
    {
        AI::fake(["## Summary\n**The router** was replaced.\n* Customer is online"]);

        $out = AI::summarize('The technician replaced the router. The customer is online again.', ['language' => 'Bangla']);

        $this->assertSame("Summary\nThe router was replaced.\n- Customer is online", $out);
        AI::assertSentCount(1);
        AI::assertSent(fn ($r) => str_contains($r['prompt'], 'Write in Bangla only') && str_contains($r['prompt'], 'replaced the router'));
    }

    public function test_long_text_is_cut_into_parts_and_the_notes_are_summarized(): void
    {
        $fake = AI::fake()->fallback(fn (array $messages) => str_contains(end($messages)['content'], 'NOTES:') ? 'final' : 'note');
        $text = implode("\n", array_fill(0, 60, str_repeat('word ', 40)));   // ~12,000 chars

        $out = AI::summarize($text, ['style' => 'meeting', 'max_chunk_chars' => 4000]);

        $this->assertSame('final', $out);
        $sent = $fake->recorded();
        $this->assertCount(5, $sent);                                         // 4 parts + 1 summary
        $this->assertStringContainsString('part 1 of 4', $sent[0]['prompt']);
        $this->assertStringContainsString('Action items:', $sent[4]['prompt']);
    }

    public function test_chunks_respect_the_size_and_keep_all_words(): void
    {
        $text = "First line.\n" . str_repeat('এটা একটা বাক্য। ', 400) . "\nLast line.";
        $parts = Summarizer::chunk($text, 1000);

        $this->assertGreaterThan(1, count($parts));
        foreach ($parts as $p) {
            $this->assertLessThanOrEqual(1000, mb_strlen($p));
        }
        $this->assertSame(preg_replace('/\s+/u', '', $text), preg_replace('/\s+/u', '', implode('', $parts)));
    }

    public function test_the_model_chosen_for_a_summary_does_not_stick_to_the_shared_driver(): void
    {
        Http::fake(['127.0.0.1:11434/api/chat' => Http::response(['message' => ['content' => 'ok'], 'model' => 'x'])]);

        AI::summarize('Some text.', ['model' => 'qwen2.5:7b']);
        AI::provider('ollama')->chat([['role' => 'user', 'content' => 'hi']]);

        $models = collect(Http::recorded())->map(fn ($pair) => $pair[0]->data()['model'])->all();
        $this->assertSame(['qwen2.5:7b', 'llama3.1:8b'], $models);
    }

    public function test_structured_retries_with_the_errors_until_the_reply_fits(): void
    {
        $fake = AI::fake(['{"total": "a lot"}', 'Here: ```json' . "\n" . '{"total": 1500, "due": "2027-01-10"}```']);
        $schema = ['type' => 'object', 'properties' => ['total' => ['type' => 'number'], 'due' => ['type' => 'string']], 'required' => ['total']];

        $data = AI::structured('Read the invoice', $schema);

        $this->assertSame(['total' => 1500, 'due' => '2027-01-10'], $data);
        $second = $fake->recorded()[1];
        $this->assertStringContainsString('reply.total must be number', $second['prompt']);
        $this->assertSame($schema, $second['format']);
    }

    public function test_structured_gives_up_with_the_errors(): void
    {
        AI::fake(['no', 'still no', 'nope']);

        try {
            AI::structured('x', ['type' => 'object', 'required' => ['a']]);
            $this->fail('expected an exception');
        } catch (StructuredOutputException $e) {
            $this->assertSame(['the reply is not a JSON object'], $e->getErrors());
            $this->assertSame('nope', $e->getLastReply());
        }
        AI::assertSentCount(3);
    }

    public function test_a_schema_the_provider_refuses_switches_to_plain_json_mode(): void
    {
        Http::fake(['api.openai.com/*' => Http::sequence()
            ->push(['error' => ['message' => 'Invalid schema']], 400)
            ->push(['choices' => [['message' => ['content' => '{"a": 1}']]], 'usage' => [], 'model' => 'gpt-4o-mini'])]);

        $data = AI::structured('x', ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']]], ['provider' => 'openai']);

        $this->assertSame(['a' => 1], $data);
        $this->assertSame(['type' => 'json_object'], Http::recorded()[1][0]->data()['response_format']);
    }

    public function test_classify_picks_a_label_or_the_default(): void
    {
        $fake = AI::fake([['label' => 'outage'], ['label' => '__none__']]);

        $this->assertSame('outage', AI::classify('Internet down since morning', ['billing' => 'payments', 'outage' => 'no internet']));
        $this->assertSame('other', AI::classify('hello', ['billing', 'outage'], ['default' => 'other']));
        $this->assertStringContainsString('- outage: no internet', $fake->recorded()[0]['prompt']);
        $this->assertSame(['billing', 'outage', '__none__'], $fake->recorded()[1]['format']['properties']['label']['enum']);
    }

    public function test_extract_uses_json_mode_and_fills_missing_fields_with_null(): void
    {
        $fake = AI::fake([['name' => 'Rahim', 'amount' => 500, 'extra' => 'x']]);

        $this->assertSame(
            ['name' => 'Rahim', 'phone' => null, 'amount' => 500],
            AI::extract('Rahim paid 500', ['name' => 'string', 'phone' => 'string', 'amount' => 'number']),
        );
        $this->assertSame('json', $fake->recorded()[0]['format']);
    }

    public function test_translate(): void
    {
        $fake = AI::fake(['  আপনার বিল পরিশোধ হয়েছে।  ']);

        $this->assertSame('আপনার বিল পরিশোধ হয়েছে।', AI::translate('Your bill is paid.', 'Bangla'));
        $this->assertStringContainsString('into Bangla', $fake->recorded()[0]['system']);
        $this->assertSame('', AI::translate('', 'Bangla'));
        AI::assertSentCount(1);
    }

    public function test_schema_validator(): void
    {
        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['tags'], 'properties' => [
            'tags' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['a', 'b']], 'maxItems' => 2],
            'n'    => ['type' => ['integer', 'null'], 'minimum' => 1],
        ]];

        $this->assertSame([], SchemaValidator::validate(['tags' => ['a'], 'n' => null], $schema));
        $this->assertSame(
            ['reply.tags must have at most 2 items', 'reply.tags[2] must be one of: "a", "b"', 'reply.n must be at least 1', 'reply.x is not allowed'],
            SchemaValidator::validate(['tags' => ['a', 'b', 'c'], 'n' => 0, 'x' => 1], $schema),
        );
        $this->assertSame(['reply.tags is missing'], SchemaValidator::validate([], $schema));
    }
}
