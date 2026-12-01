# livewire-performance

An [Agent Skill](https://agentskills.io/what-are-skills) for making Livewire
applications fast. It covers what one Livewire request actually costs, how to
measure it, and which fix matches which measurement.

It completes the family. `livewire-reference` is how Livewire works.
`livewire-security` is what a component publishes. This skill is what a component
costs.

---

## Measure first

The skill refuses to give a list of tips. Which cost dominates changes with the
component, and a person who optimises the wrong one has spent an hour for
nothing.

`references/measuring.md` gives three numbers — snapshot bytes, queries per
update request, render milliseconds — and the code that produces them. One of
them is a browser console paste that needs no package and no environment:

```js
[...document.querySelectorAll('[wire\\:snapshot]')]
  .map(el => ({
      name: JSON.parse(el.getAttribute('wire:snapshot')).memo.name,
      bytes: el.getAttribute('wire:snapshot').length,
  }))
  .sort((a, b) => b.bytes - a.bytes)
```

That answers "which component on this page is heavy" immediately, and it is
usually the right first step.

---

## What the skill establishes, from the source

Two costs are undocumented, and both were verified in `livewire/livewire` **v4.4.10** (alongside v4.4's model resolution reuse and `laravel-page-performance` **v0.3.0**'s unified anonymous Blade component optimizer, SEO/CWV HTML auditor, and `perf:audit`).

**A model property is a database query on every request, through the WRITE
connection.** `ModelSynth.php:84` restores with
`newQueryForRestoration($key)->useWritePdo()->firstOrFail()`. An application with
read replicas therefore sends every Livewire model restoration to the primary.

**On PHP 8.4 the query is deferred; below it, the query always runs.**
`SupportModels/IsLazy.php:36`:

```php
if (PHP_VERSION_ID < 80400) {
    return $callback();                        // query now, every hydrate
}
$lazyModel = $reflector->newLazyProxy($callback);   // deferred until touched
```

That is a measurable performance gain from a PHP upgrade, with no code change.

**Any page mounting a component becomes uncacheable.**
`SupportDisablingBackButtonCache` runs on each component boot and sends
`Cache-Control: no-store, private`. Correct behind a login, surprising on a
marketing page a CDN was meant to hold.

---

## Layout

```
livewire-performance/
├── SKILL.md                          the cost model, Blade optimization, SEO/CWV, and order to work in
├── references/measuring.md           the three numbers, perf:pages, perf:requests, perf:audit, and Blade profiling
├── references/bottlenecks.md         symptoms, causes, fixes, Blade @perf/@blaze/@unblaze, SEO/CWV, instant pages
└── bin/scan-performance.php          10 static checks, with 27/27 self-test cases
```

---

## The scanner

```bash
php bin/scan-performance.php <path-to-app>   # exit code is the finding count
php bin/scan-performance.php --self-test     # 27/27 cases prove every rule fires and stays quiet
```

It reads source text — no bootstrap, no database, no autoloader — and finds
ten high-cost shapes: a model or collection on a public property, an unlocked
public array, `wire:model.live` on a text input, `wire:poll` with no interval,
a computed property read in a loop, `#[Reactive]`, unsafe `fold: true` Blade
directives, render-blocking `<script src>` tags in `<head>`, `fetchpriority="high"`
paired with `loading="lazy"`, and `<link rel="preload" as="font">` missing
`crossorigin`.

**A finding is a candidate, not a verdict.** The scanner cannot see how often a
component renders. That is why the skill puts measurement first — and pairs with
[**olgunozoktas/laravel-page-performance**](https://github.com/olgunozoktas/laravel-page-performance)
(`perf:pages`, `perf:requests`, `perf:audit`, and unified `@perf`/`@blaze`/`@unblaze`
Blade compilation/memoization/folding).

Calibrated in both directions: a debounced live binding, a `.blur` binding, a
select, an interval on the poll, a `#[Locked]` array, `defer`/`async` scripts,
and `crossorigin` font preloads all stay silent.

---

## Provenance

Verified against `livewire/livewire` **v4.4.10** and
`olgunozoktas/laravel-page-performance` **v0.3.0** on **2026-12-01**. Where the
documentation states a behaviour, the skill says so. Where it does not, the
skill says that too.

---

## Products and references

Maintained alongside these production products:

| Logo | Product | What it is |
|---|---|---|
| <img src="../assets/logos/seeranks.svg" width="24" height="24" alt="SeeRanks" /> | [**SeeRanks**](https://seeranks.com) | Transparent product discovery and ranking board for developer products (Laravel + Livewire 4). |
| <img src="../assets/logos/main-app.svg" width="24" height="24" alt="Main App" /> | [**Main App**](https://main.app) | Curated multi-platform application directory (macOS, web, iOS, Windows) on Laravel + Livewire. |
| <img src="../assets/logos/datavisitors.svg" width="24" height="24" alt="DataVisitors" /> | [**DataVisitors**](https://datavisitors.com) | Privacy-first software analytics for websites, apps, and servers. |
| <img src="../assets/logos/findutils.svg" width="24" height="24" alt="FindUtils" /> | [**FindUtils**](https://findutils.com) | 460+ free browser tools with local-first processing and no signup. |
| <img src="../assets/logos/emojifavicons.svg" width="24" height="24" alt="Emoji Favicons" /> | [**Emoji Favicons**](https://emojifavicons.com) | Edge-hosted SVG, PNG, and ICO emoji favicons in one `<link>` tag. |

---

## License

MIT. This matches the rest of this repository.
