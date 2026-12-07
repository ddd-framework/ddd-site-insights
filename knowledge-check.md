# Knowledge check 0.1.1

Version: 0.1.1
Since: v0.1.0

## Changelog entries

- **Fixed: budget counters choose a shared cache group** — the new setting `budgets.counterCacheGroup` (default null),
  then `redisSentinel`, then `redis` when configured (Core's `Cache::getCacheConfig()` not empty), else APCu; a named
  group without configuration is logged and skipped. — CHANGELOG.md; `config/app/SiteInsights/budgets.php` (key
  documented); SKILL.md ("Configuration" budgets list, "Call counters: shared or per pod", "Token cache and APCu on the
  console", Troubleshooting row); README.md (configuration list).
- **Fixed: no silent miscount where no cache can count** — calls allowed uncounted, one warning per process in the
  issues log, counters of the failed step given back, `check-access` `notCounted` also for a backend that refuses
  counters; the choice "allow, not refuse" with its reasons. — CHANGELOG.md; SKILL.md ("Call counters: shared or per
  pod"); the class docblock of `SiteInsightsProviderBudgetsService`.
- **Hosts: adoption** — configure `redisSentinel` / `redis` or set `counterCacheGroup`; nothing to do otherwise. —
  CHANGELOG.md; SKILL.md Troubleshooting.

## New symbols

- `SiteInsightsConfigService::getCounterCacheGroupSetting()`, `SiteInsightsConfigService::SETTING_COUNTER_CACHE_GROUP`
  — SKILL.md "Call counters: shared or per pod".
- `SiteInsightsProviderBudgetsService::AUTOMATIC_COUNTER_CACHE_GROUPS` — named by its values (`redisSentinel`, `redis`)
  in SKILL.md "Call counters: shared or per pod".
- Protected seams (not public surface): `findCounterCacheGroup()`, `readCounterCacheGroupSetting()`,
  `isCacheGroupConfigured()`, `logCounterWarning()`, `decrementCountersQuietly()`.

## Knowledge pass (a session that did not build the change)

- TODO (pending): the knowledge pass by a session that did not build the change — skills new or updated and their
  `description` triggers, references and READMEs, stale knowledge (the former "Redis Sentinel group, else APCu" wording
  anywhere outside the CHANGELOG history), trigger questions (e.g. "budgets are not counted in our workers", "which
  cache do the site insights counters use").
- Note for the pass: the setting is read with `Config::getSetting()` where the installed Core has it (3.60.0, not yet
  released); with an older Core from the `budgets.php` that won. The skill names the method only in prose, because the
  consistency check runs against the installed Core 3.40.0.
