<?php

namespace EasyAI\LaravelAI\Support;

/**
 * Known shutdown dates of provider models, taken from each provider's own
 * deprecation page (checked 2026-12-24). Used by `laravelai:doctor` to warn
 * before a configured model stops working, and to explain a failure after.
 *
 * Only dates a provider has published are listed — a model missing here is
 * not "safe forever", just not announced. Update this list in each release.
 */
class ModelLifecycle
{
    /**
     * provider => [model => [shutdown date (Y-m-d), suggested replacement or null]]
     *
     * @var array<string, array<string, array{0: string, 1: ?string}>>
     */
    public const SHUTDOWNS = [
        'anthropic' => [
            'claude-opus-4-5'            => ['2027-01-22', 'claude-opus-5-5'],
            'claude-opus-4-5-20251101'   => ['2027-01-22', 'claude-opus-5-5'],
            'claude-sonnet-4-5-20250929' => ['2026-11-30', 'claude-sonnet-5-5'],
            'claude-opus-4-1-20250805'   => ['2026-08-05', 'claude-opus-5-5'],
            'claude-sonnet-4-20250514'   => ['2026-06-15', 'claude-sonnet-5-5'],
            'claude-opus-4-20250514'     => ['2026-06-15', 'claude-opus-5-5'],
            'claude-3-haiku-20240307'    => ['2026-04-20', 'claude-haiku-5-5'],
            'claude-3-7-sonnet-20250219' => ['2026-02-19', 'claude-sonnet-5-5'],
            'claude-3-5-haiku-20241022'  => ['2026-02-19', 'claude-haiku-5-5'],
            'claude-3-opus-20240229'     => ['2026-01-05', 'claude-opus-5-5'],
            'claude-3-5-sonnet-20241022' => ['2025-10-28', 'claude-sonnet-5-5'],
            'claude-3-5-sonnet-20240620' => ['2025-10-28', 'claude-sonnet-5-5'],
            'claude-3-sonnet-20240229'   => ['2025-07-21', 'claude-sonnet-5-5'],
            'claude-2.1'                 => ['2025-07-21', 'claude-sonnet-5-5'],
            'claude-2.0'                 => ['2025-07-21', 'claude-sonnet-5-5'],
        ],
        'openai' => [
            'gpt-4o-mini'      => ['2027-01-14', 'gpt-6-luna'],
            'gpt-4o'           => ['2027-01-14', 'gpt-6-luna'],
            'gpt-4.1'          => ['2027-01-14', 'gpt-6-luna'],
            'gpt-4.1-mini'     => ['2027-01-14', 'gpt-6-luna'],
            'tts-1'            => ['2027-01-06', null],
            'tts-1-hd'         => ['2027-01-06', null],
            'gpt-4o-mini-tts'  => ['2027-01-06', null],
            'whisper-1'        => ['2027-02-26', 'gpt-transcribe'],
            'gpt-image-2'      => ['2027-02-10', 'gpt-image-2.6-flare'],
            'gpt-image-1.5'    => ['2026-12-01', 'gpt-image-2'],
            'gpt-image-1-mini' => ['2026-12-01', 'gpt-image-2'],
            'dall-e-3'         => ['2026-05-12', 'gpt-image-2'],
        ],
        'gemini' => [
            'gemini-2.0-flash' => ['2026-06-01', 'gemini-3.6-flash'],
        ],
        'groq' => [
            'llama-3.3-70b-versatile' => ['2026-08-16', 'openai/gpt-oss-120b'],
        ],
        'together' => [
            'meta-llama/Llama-3.3-70B-Instruct-Turbo' => ['2026-10-22', 'Qwen/Qwen3.5-9B'],
            'black-forest-labs/FLUX.1-schnell'        => ['2026-08-19', null],
        ],
    ];

    /**
     * @return array{status: 'retired'|'retiring', date: string, replacement: ?string}|null
     */
    public static function check(string $provider, ?string $model, ?\DateTimeInterface $today = null): ?array
    {
        if ($model === null || $model === '') {
            return null;
        }

        $entry = self::SHUTDOWNS[$provider][$model] ?? null;
        if ($entry === null) {
            return null;
        }

        $todayStr = ($today ?? new \DateTimeImmutable('now'))->format('Y-m-d');

        return [
            'status'      => $entry[0] <= $todayStr ? 'retired' : 'retiring',
            'date'        => $entry[0],
            'replacement' => $entry[1],
        ];
    }
}
