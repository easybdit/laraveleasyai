<?php

namespace EasyAI\LaravelAI\Text;

use EasyAI\LaravelAI\AIManager;

/**
 * Summaries of text of any length (meeting transcripts, ticket threads, logs, documents) with any provider — also a
 * small local Ollama model. Text that does not fit one request is cut at line / sentence boundaries, each part is
 * turned into short notes first, and the notes are summarized ("map-reduce"), so the model's context is never the
 * limit. Opt-in: nothing else in the package calls it.
 *
 *     AI::summarize($transcript);                                         // a short paragraph
 *     AI::summarize($transcript, ['style' => 'meeting', 'language' => 'Bangla']);
 *     AI::summarize($ticket, ['style' => 'bullets', 'provider' => 'ollama', 'model' => 'qwen2.5:7b']);
 */
class Summarizer
{
    public const STYLES = ['short', 'bullets', 'meeting'];

    public function __construct(protected AIManager $ai) {}

    /**
     * @param array{
     *     style?: 'short'|'bullets'|'meeting',
     *     language?: string,
     *     provider?: string,
     *     model?: string,
     *     max_chunk_chars?: int,
     *     focus?: string,
     *     instructions?: string,
     *     max_tokens?: int,
     * } $options
     */
    public function summarize(string $text, array $options = []): string
    {
        $text = trim($text);
        if ($text === '') {
            return '';
        }

        $style = in_array($options['style'] ?? 'short', self::STYLES, true) ? ($options['style'] ?? 'short') : 'short';
        $chunks = self::chunk($text, max(1000, (int) ($options['max_chunk_chars'] ?? 8000)));

        if (count($chunks) === 1) {
            return $this->ask($this->finalPrompt($style, $options, 'TEXT', $chunks[0]), $options);
        }

        // long text: notes per part, then (if the notes are long too) notes of notes, then the summary
        $max = max(1000, (int) ($options['max_chunk_chars'] ?? 8000));
        $notes = $chunks;
        $rounds = 0;
        do {   // at most 3 rounds, in case a model's notes do not get shorter
            $count = count($notes);
            $notes = array_map(
                fn (string $part, int $i) => $this->ask($this->notesPrompt($options, $i + 1, $count, $part), $options),
                $notes, array_keys($notes),
            );
            $notes = self::chunk(implode("\n\n", $notes), $max);
        } while (count($notes) > 1 && ++$rounds < 3);

        return $this->ask($this->finalPrompt($style, $options, 'NOTES', mb_substr(implode("\n\n", $notes), 0, $max * 2)), $options);
    }

    /**
     * Cuts $text into parts of at most $max characters, at paragraph, then line, then sentence, then word boundaries.
     *
     * @return string[]
     */
    public static function chunk(string $text, int $max): array
    {
        if (mb_strlen($text) <= $max) {
            return [$text];
        }
        $parts = [];
        $current = '';
        foreach (preg_split('/(?<=\n)/u', $text) as $piece) {
            foreach (self::split($piece, $max) as $p) {
                if ($current !== '' && mb_strlen($current) + mb_strlen($p) > $max) {
                    $parts[] = trim($current);
                    $current = '';
                }
                $current .= $p;
            }
        }
        if (trim($current) !== '') {
            $parts[] = trim($current);
        }

        return array_values(array_filter($parts, fn ($p) => $p !== ''));
    }

    /** A single piece longer than $max: by sentence (. ! ? । and line ends), then by words, then hard. */
    private static function split(string $piece, int $max): array
    {
        if (mb_strlen($piece) <= $max) {
            return [$piece];
        }
        $out = [];
        foreach (preg_split('/(?<=[.!?।])\s+/u', $piece) as $sentence) {
            while (mb_strlen($sentence) > $max) {
                $cut = mb_strrpos(mb_substr($sentence, 0, $max), ' ');
                $cut = $cut === false || $cut < $max / 2 ? $max : $cut;
                $out[] = mb_substr($sentence, 0, $cut) . ' ';
                $sentence = ltrim(mb_substr($sentence, $cut));
            }
            $out[] = $sentence . ' ';
        }

        return $out;
    }

    private function rules(array $o): string
    {
        $lang = trim((string) ($o['language'] ?? ''));

        return implode(' ', array_filter([
            'Use only what the text says: do not add names, dates, numbers or facts that are not in it.',
            'Say the same thing once. Plain words, short sentences. No markdown headings.',
            $lang !== '' ? "Write in {$lang} only, never mixing in words or letters of another language." : 'Write in the language of the text.',
            !empty($o['focus']) ? 'Pay most attention to: ' . $o['focus'] . '.' : null,
            !empty($o['instructions']) ? $o['instructions'] : null,
        ]));
    }

    private function notesPrompt(array $o, int $n, int $of, string $part): string
    {
        return "This is part {$n} of {$of} of a longer text. Write its main points as short notes "
            . "(who said or did what, what was decided, what is still to do). " . $this->rules($o)
            . "\n\nTEXT:\n" . $part;
    }

    private function finalPrompt(string $style, array $o, string $label, string $body): string
    {
        $what = match ($style) {
            'bullets' => 'Summarize it as 3 to 8 short bullet points ("- ").',
            'meeting' => "Summarize it in exactly these three parts:\nSummary: 2 to 4 lines on what it was about.\n"
                . "Decisions: one bullet point (\"- \") per decision; if there is none, write only \"Decisions: None\".\n"
                . "Action items: one bullet point per task (\"- who: what\", and by when if the text says it); if there is none, write only \"Action items: None\".",
            default => 'Summarize it in one short paragraph (2 to 5 sentences).',
        };
        $intro = $label === 'NOTES' ? 'Below are notes made from the parts of a longer text.' : 'Below is a text.';

        return "{$intro} {$what} " . $this->rules($o) . "\n\n{$label}:\n{$body}";
    }

    private function ask(string $prompt, array $o): string
    {
        // a copy, so the model / settings chosen here never stick to the shared driver other code uses
        $driver = clone $this->ai->provider($o['provider'] ?? null);
        if (!empty($o['model'])) {
            $driver = $driver->model($o['model']);
        }
        $driver = $driver->temperature(0.2);
        if (!empty($o['max_tokens'])) {
            $driver = $driver->maxTokens((int) $o['max_tokens']);
        }

        return self::clean($driver->chat([['role' => 'user', 'content' => $prompt]])->getContent());
    }

    /** No markdown in the result: drop "#" headings and "**", turn "* " bullets into "- ". */
    public static function clean(string $text): string
    {
        $lines = array_map(function (string $l) {
            $l = preg_replace('/^\s*#+\s*/u', '', $l);
            $l = str_replace('**', '', $l);

            return rtrim(preg_replace('/^(\s*)[*•]\s+/u', '$1- ', $l));
        }, preg_split('/\R/u', trim($text)));

        return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));
    }
}
