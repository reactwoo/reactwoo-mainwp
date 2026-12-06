# CI for the maintenance plugins

Every pull request runs:

| Workflow | What it checks | Fails when |
|---|---|---|
| Connector release check | `php tests/run.php` (the plugin test harness), connector release rules | any test fails |
| Connect contracts | JSON Schemas, examples and real payloads (`docs/contracts/README.md`) | a payload breaks its schema, or a stable schema changes in a breaking way |
| Static analysis and secret scan → PHPCS | WordPress security sniffs (escaping, nonces, sanitising, prepared SQL) and PHP 7.4 compatibility | an error not in `tools/static/phpcs-baseline.json` |
| … → PHPStan | level 5, with WordPress and WooCommerce stubs | an error not in `phpstan-baseline.neon`, or a baselined error that has been fixed (remove it from the baseline) |
| … → Secret scan | gitleaks over the whole git history, then a planted fake key to prove the scan works | any leak, or the planted key is missed |

## Baselines

The existing code had 151 PHPCS errors and 106 PHPStan errors. All were reviewed on 6 December 2026 and none was a real defect: the notes are in `tools/static/phpcs-baseline.json`. The PHPStan findings are mainly from `$wpdb` and third-party classes (MainWP, Wordfence, WP-CLI) the stubs cannot see. New code must not add to either baseline. If a new finding really is a false positive, use an inline `phpcs:ignore` or `@phpstan-ignore` with a reason, rather than raising the baseline.

When a CI job fails, its last step prints the baseline the current code would need, so you can see exactly what is new.

## Running locally

```sh
composer install
vendor/bin/phpcs --report-json=/tmp/phpcs.json; python3 scripts/phpcs_baseline.py /tmp/phpcs.json
composer analyse
```

## Decisions

- **Security rules, not full WordPress style.** Restyling about 20,000 lines would bury real findings and conflict with every open branch.
- **The existing test harness stays.** `tests/run.php` already has more than 600 tests with WordPress stubs. Moving them to PHPUnit would add risk and gain nothing. New tests use the same harness.
- **Tool versions float within their major version** (no composer.lock, which these tools cannot generate offline). If a minor release adds findings, pin it in composer.json.
