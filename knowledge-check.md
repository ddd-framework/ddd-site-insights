# Knowledge check 0.1.2

Version: 0.1.2
Since: v0.1.1

## Changelog entries

- **Core 4.0 and Argus 2.0 accepted** — the module runs on `mgamadeus/ddd` 3.40 or 4.x and `mgamadeus/ddd-argus` 1.7
  or 2.x; it reads no env variable of its own (the env variable of a credentials entry is named by the application,
  `credentials.php` › `entries.<name>.envName`); the CLI account is Core's setting
  `Common.Cli.defaultAccountIdForCliOperations` from Core 4.0 on. — CHANGELOG.md; README.md (requirements); SKILL.md
  ("Install" requirements, "Console for agents" default account); the docblock of
  `SiteInsightsAccessPolicyService::findAccountForCliOperations()`.

## New symbols

- None. No public class, command or member is new since v0.1.1.

## Knowledge pass (a session that did not build the change)

- **Reviewed:** `git diff v0.1.1..HEAD` (composer.json constraints, README, SKILL.md, CHANGELOG, one docblock). No
  behaviour change: `findAccountForCliOperations()` still delegates to Core's
  `DDDService::getDefaultAccountForCliOperations()`, which on Core 4.0 reads the setting instead of the env variable.
- **Env names:** the only env read in `src/` is `Config::getEnv()` of the name a credentials entry declares
  (`GoogleServiceAccountTokensService::readServiceAccountKey()`): one name, no chain, no fallback to an old name. No
  old Core or Argus env name (`CLI_DEFAULT_ACCOUNT_ID_FOR_CLI_OPERATIONS`, `ARGUS_*`) appears outside the CHANGELOG.
  The package renames nothing, so it ships no `renames.json`.
- **Skill:** `ddd-module-site-insights-specialist` — description unchanged (1,012 characters, double-quoted, no `#`);
  the body names the new requirements and the CLI account setting. No new trigger needed.
- **Stale knowledge:** none; `CLI_DEFAULT_ACCOUNT_ID_FOR_CLI_OPERATIONS` is gone from README, skill and code.
- **Standards (`ddd-standards`):** no own token or link format, no new env variable; the setting is Core's.
- **Trigger questions:** "which account do the site insights console commands run as" → `ddd-module-site-insights-specialist`
  (Console for agents) → `Common.Cli.defaultAccountIdForCliOperations`; "does ddd-site-insights work with Core 4" →
  same skill, Install.
- **Tests:** `vendor/bin/phpunit` green against `mgamadeus/ddd` dev-env-cut (4.0) and `ddd-argus` dev-env-cut.
- **Non-blocking:** `composer.json` requires `dev-env-cut as 4.0.0` / `as 2.0.0` while the chain is unreleased; the
  release restores real ranges (`^3.40.0 || ^4.0`, `^1.7.0 || ^2.0`) so the documented "3.40 or 4.x" holds.
