<?php

namespace EasyAI\LaravelAI\Console;

use EasyAI\LaravelAI\Facades\AI;
use EasyAI\LaravelAI\Support\ModelLifecycle;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * `php artisan laravelai:doctor` — checks the setup and says, in plain
 * words, what to fix: missing keys, providers that can't be reached,
 * models that were shut down or soon will be, missing Guzzle, missing
 * tables. Changes nothing. Exit code 1 when something is broken, so it
 * also works as a deploy/CI check.
 */
class DoctorCommand extends Command
{
    protected $signature = 'laravelai:doctor
        {--offline : Skip the live provider checks (no network calls)}';

    protected $description = 'Check the AI setup and explain how to fix any problem';

    private int $errors = 0;

    private int $warnings = 0;

    public function handle(): int
    {
        $this->line('');
        $this->line('<options=bold>Laravel Easy AI — setup check</>');
        $this->line('');

        $this->checkEnvironment();
        $this->checkDatabase();
        $this->checkProviders();
        $this->checkBudget();

        $this->line('');
        if ($this->errors === 0 && $this->warnings === 0) {
            $this->info('All good. 🎉');
        } else {
            $this->line(sprintf('<options=bold>%d problem(s), %d warning(s).</>', $this->errors, $this->warnings));
        }

        return $this->errors > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function checkEnvironment(): void
    {
        $this->section('Environment');

        version_compare(PHP_VERSION, '8.1.0', '>=')
            ? $this->good('PHP ' . PHP_VERSION)
            : $this->problem('PHP ' . PHP_VERSION . ' is too old', 'Laravel Easy AI needs PHP 8.1 or newer.');

        class_exists(\GuzzleHttp\Client::class)
            ? $this->good('Guzzle HTTP client installed')
            : $this->problem('Guzzle is not installed — every AI call will fail', 'Run: composer require guzzlehttp/guzzle');
    }

    private function checkDatabase(): void
    {
        $this->section('Database');

        try {
            $missing = array_values(array_filter(
                ['ai_chat_sessions', 'ai_chat_messages', 'ai_settings'],
                fn (string $table) => !Schema::hasTable($table)
            ));
        } catch (\Throwable $e) {
            $this->caution('Could not reach the database', 'Only the chat page, projects and usage logs need it: ' . $e->getMessage());
            return;
        }

        $missing === []
            ? $this->good('Chat tables are migrated')
            : $this->caution('Missing tables: ' . implode(', ', $missing), 'Run: php artisan migrate (needed for the /ai-chat page, not for AI::chat())');
    }

    private function checkProviders(): void
    {
        $default   = config('ai.default');
        $providers = (array) config('ai.providers', []);

        $this->section('Providers');

        if (!isset($providers[$default])) {
            $this->problem("Default provider [{$default}] is not configured", 'Set AI_PROVIDER to one of: ' . implode(', ', array_keys($providers)));
        } else {
            $this->good("Default provider: {$default}");
        }

        foreach ($providers as $name => $config) {
            $driver  = $config['driver'] ?? $name;
            $hasKey  = !empty($config['api_key']);
            $isLocal = in_array($driver, ['ollama', 'custom'], true);

            // Check the default provider, and any other provider set up with a key.
            if ($name !== $default && !$hasKey) {
                continue;
            }

            $label = "{$name} (" . ($config['model'] ?? 'no model') . ")";
            $envName = 'AI_' . strtoupper($name);

            if (!$hasKey && !$isLocal) {
                $this->problem("{$name}: no API key", "Set {$envName}_KEY in .env (or on the /ai-chat/settings page).");
                continue;
            }

            $this->checkModel($driver, $config['model'] ?? null, "{$envName}_MODEL", $name);

            foreach ([
                'image_model'      => "{$envName}_IMAGE_MODEL",
                'tts_model'        => "{$envName}_TTS_MODEL",
                'transcribe_model' => "{$envName}_TRANSCRIBE_MODEL",
            ] as $key => $env) {
                if (!empty($config[$key])) {
                    $this->checkModel($driver, $config[$key], $env, $name);
                }
            }

            if ($this->option('offline')) {
                continue;
            }

            try {
                AI::provider($name)->health()
                    ? $this->good("{$label}: reachable, key accepted")
                    : $this->problem("{$label}: the provider refused or did not answer", $isLocal
                        ? 'Check the URL (' . ($config['url'] ?? '') . ') and that the server and model are running.'
                        : "Check {$envName}_KEY, your credit with {$name}, and that the model name is right.");
            } catch (\Throwable $e) {
                $this->problem("{$label}: " . $e->getMessage(), 'Check the provider settings in config/ai.php or .env.');
            }
        }
    }

    private function checkModel(string $driver, ?string $model, string $envName, string $name): void
    {
        $life = ModelLifecycle::check($driver, $model);
        if ($life === null) {
            return;
        }

        $fix = $life['replacement']
            ? "Set {$envName}={$life['replacement']}"
            : "Set {$envName} to a current model from {$name}'s model list.";

        $life['status'] === 'retired'
            ? $this->problem("{$name}: model {$model} was shut down on {$life['date']}", $fix)
            : $this->caution("{$name}: model {$model} will be shut down on {$life['date']}", $fix);
    }

    /** Only shown when config('ai.budget.enabled') is on, so the check is unchanged for everyone else. */
    private function checkBudget(): void
    {
        if (!config('ai.budget.enabled', false)) {
            return;
        }
        $this->line('');
        $this->section('Budget');
        if (!config('ai.usage_logging.enabled', false)) {
            $this->problem('Budget is on but usage logging is off, so no spend is counted', 'Set AI_USAGE_LOGGING_ENABLED=true');
        } elseif (empty(config('ai.pricing'))) {
            $this->caution('Budget is on but config(\'ai.pricing\') is empty, so every cost is 0', 'Add your providers\' rates under ai.pricing');
        } else {
            $this->good(sprintf('Spent today $%.2f, this month $%.2f', \EasyAI\LaravelAI\Support\Budget::spent('today'), \EasyAI\LaravelAI\Support\Budget::spent('month')));
        }
        $fallback = config('ai.budget.fallback');
        if ($fallback && !config("ai.providers.{$fallback}") && !str_starts_with((string) $fallback, 'custom:')) {
            $this->problem("Budget fallback provider [{$fallback}] is not configured", 'Set AI_BUDGET_FALLBACK to a configured provider, e.g. ollama');
        }
    }

    private function section(string $title): void
    {
        $this->line("<fg=cyan>{$title}</>");
    }

    private function good(string $message): void
    {
        $this->line("  <fg=green>✓</> {$message}");
    }

    private function caution(string $message, string $fix): void
    {
        $this->warnings++;
        $this->line("  <fg=yellow>!</> {$message}");
        $this->line("    <fg=gray>→ {$fix}</>");
    }

    private function problem(string $message, string $fix): void
    {
        $this->errors++;
        $this->line("  <fg=red>✗</> {$message}");
        $this->line("    <fg=gray>→ {$fix}</>");
    }
}
