# Contributing

Thanks for helping make Laravel Easy AI better! Bug reports, fixes, docs and new providers are all welcome.

## Before you start

- **Bug?** Open an [issue](https://github.com/easybdit/laraveleasyai/issues/new/choose) with the steps to reproduce.
  Running `php artisan laravelai:doctor` and pasting its output helps a lot.
- **Bigger change or new feature?** Open an issue first so we can agree on the approach before you write code.
- **Security problem?** Don't open an issue — see [SECURITY.md](SECURITY.md).

## Development setup

```bash
git clone https://github.com/easybdit/laraveleasyai.git
cd laraveleasyai
composer install
vendor/bin/phpunit
```

The tests never call a real AI provider: every HTTP call is faked with `Http::fake()`, so no API keys are needed.
They use an in-memory SQLite database (the `pdo_sqlite` PHP extension).

## Pull requests

1. Branch from `main`.
2. **Don't break existing users.** A change in behavior must be limited to cases that were already failing, or be
   opt-in through a config value. If you change a request sent to a provider, add a test that shows the old request
   is unchanged for the models that accepted it.
3. Add or update tests. CI runs PHP 8.1–8.4 with Laravel 10–13, MySQL and PostgreSQL, plus static analysis.
4. Update the README for anything user-visible, and add a line under **Unreleased** in [CHANGELOG.md](CHANGELOG.md).
5. Keep code style consistent with the files around it (4 spaces, PSR-12).

## Model names

Providers retire models often. When you add or change a default model, check the provider's own deprecation page,
and add known shutdown dates to `src/Support/ModelLifecycle.php` — `laravelai:doctor` uses that list.

## Code of Conduct

By taking part you agree to follow our [Code of Conduct](CODE_OF_CONDUCT.md).
