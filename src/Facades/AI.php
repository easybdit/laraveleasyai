<?php

namespace EasyAI\LaravelAI\Facades;

use EasyAI\LaravelAI\AIManager;
use Illuminate\Support\Facades\Facade;

/**
 * @method static \EasyAI\LaravelAI\Contracts\AIProviderInterface provider(string $name = null)
 * @method static \EasyAI\LaravelAI\Drivers\CustomDriver custom(string $key)
 * @method static \EasyAI\LaravelAI\Contracts\AIResponseInterface chat(array $messages)
 * @method static \EasyAI\LaravelAI\Contracts\AIProviderInterface model(string $model)
 * @method static \EasyAI\LaravelAI\Contracts\AIProviderInterface temperature(float $temp)
 * @method static \EasyAI\LaravelAI\Contracts\AIProviderInterface maxTokens(int $tokens)
 * @method static \EasyAI\LaravelAI\Contracts\AIProviderInterface systemPrompt(string $prompt)
 * @method static \EasyAI\LaravelAI\Contracts\AIProviderInterface keepAlive(string|int $duration)
 * @method static \EasyAI\LaravelAI\Contracts\AIProviderInterface format(string|array $format)
 * @method static \EasyAI\LaravelAI\Contracts\AIProviderInterface options(array $options)
 * @method static array embed(string|array $input)
 * @method static bool health()
 * @method static array models()
 * @method static int estimateTokens(string|array $input)
 * @method static string summarize(string $text, array $options = [])
 * @method static array structured(string|array $prompt, array $schema, array $options = [])
 * @method static string|null classify(string $text, array $labels, array $options = [])
 * @method static array extract(string $text, array $fields, array $options = [])
 * @method static string translate(string $text, string $language, array $options = [])
 * @method static float spend(string $period = 'today', ?string $provider = null)
 * @method static \EasyAI\LaravelAI\Testing\FakeDriver fake(array $responses = [])
 * @method static bool isFaking()
 * @method static void stopFaking()
 * @method static void assertSent(?callable $check = null)
 * @method static void assertNotSent(callable $check)
 * @method static void assertSentCount(int $count)
 * @method static void assertNothingSent()
 *
 * @see AIManager
 */
class AI extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'laravel-ai';
    }
}
