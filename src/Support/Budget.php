<?php

namespace EasyAI\LaravelAI\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Spend limits from config('ai.budget') (off by default). Spend is the sum of estimated_cost in the usage log
 * (config('ai.usage_logging') must be on and config('ai.pricing') must have your rates, or the spend stays 0).
 * The sum is cached for config('ai.budget.cache_seconds') (60), so a limit can be passed by the calls of that
 * last minute. A database problem never stops an AI call: the check then lets it through and logs a warning.
 */
class Budget
{
    /** null when the call may go ahead, else why not (e.g. "daily limit $5.00 reached ($5.12 spent)"). */
    public static function exceeded(string $provider): ?string
    {
        $cfg = (array) config('ai.budget', []);
        if (empty($cfg['enabled']) || in_array($provider, (array) ($cfg['exempt'] ?? ['ollama']), true)) {
            return null;
        }

        $limits = [
            ['today', null, $cfg['daily'] ?? null, 'daily'],
            ['month', null, $cfg['monthly'] ?? null, 'monthly'],
        ];
        $own = (array) ($cfg['providers'][$provider] ?? []);
        $limits[] = ['today', $provider, $own['daily'] ?? null, "{$provider} daily"];
        $limits[] = ['month', $provider, $own['monthly'] ?? null, "{$provider} monthly"];

        foreach ($limits as [$period, $only, $limit, $label]) {
            if ($limit === null || $limit === '') {
                continue;
            }
            $spent = self::spent($period, $only);
            if ($spent >= (float) $limit) {
                return sprintf('%s limit $%.2f reached ($%.2f spent)', $label, (float) $limit, $spent);
            }
        }

        return null;
    }

    /** Estimated USD spent 'today' or this 'month' (app timezone), all providers or one. */
    public static function spent(string $period = 'today', ?string $provider = null): float
    {
        $from = $period === 'month' ? now()->startOfMonth() : now()->startOfDay();
        $key = 'laraveleasyai:spend:' . $period . ':' . ($provider ?? '*') . ':' . $from->format('Ymd');

        try {
            $sum = fn () => Schema::hasTable('ai_usage_logs')
                ? (float) DB::table('ai_usage_logs')
                    ->where('created_at', '>=', $from)
                    ->when($provider !== null, fn ($q) => $q->where('provider', $provider))
                    ->sum('estimated_cost')
                : 0.0;
            $seconds = (int) config('ai.budget.cache_seconds', 60);

            return $seconds > 0
                ? (float) Cache::store(config('ai.budget.cache_store'))->remember($key, $seconds, $sum)
                : $sum();
        } catch (\Throwable $e) {
            Log::warning("laraveleasyai: budget check could not read the spend: {$e->getMessage()}");

            return 0.0;
        }
    }
}
