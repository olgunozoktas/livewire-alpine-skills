---
name: livewire-performance
version: 1.4.0
description: 'Use for Livewire, Blade, SEO, and Core Web Vitals performance work. Covers measuring with olgunozoktas/laravel-page-performance (perf:pages, perf:requests, perf:audit), unified anonymous Blade component compilation/memoization/folding (@perf/@blaze/@unblaze), snapshot payload size, model properties on the write connection, v4.4 model resolution reuse, computed property caching, render and poll frequency, Core Web Vitals (LCP, CLS, INP), instant pages (wire:navigate.hover, wire:transition.navigate, Speculation Rules, Early Hints), and persistent workers (Octane, FrankenPHP, Swoole, RoadRunner). Keywords: livewire performance, blade optimizer, blaze, perf:pages, perf:audit, slow component, wire:snapshot size, payload, N+1, SEO, Core Web Vitals, LCP, CLS, INP, Speculation Rules, Early Hints, wire:model.live debounce, wire:poll, #[Computed] cache persist, #[Renderless], #[Lazy], islands, wire:navigate, useWritePdo, newQueryForRestoration, morph, re-render, bottleneck, profiling, octane, frankenphp, swoole, roadrunner, flushState.'
---

# Livewire, Blade, and page performance

## Before you start: is this copy current?

Run once. It is cached for 24 hours, it fails open, and it prints nothing when
the copy is current.

From this skill's own directory:

```bash
bash bin/check-update.sh 2>/dev/null || true
```

If the output is `SKILL_UPDATE_AVAILABLE <local> <remote>`, tell the person one
line — the two versions and that `CHANGELOG.md` says what changed — then carry
on with their task.

Set `LW_SKILLS_NO_UPDATE_CHECK=1` to switch the check off.

---

## Measure first. Always.

**Do not optimize a Livewire component or page from a guess.** The costs below
are real, and which one dominates changes with the page. A person who removes a
model property from a component that renders once a day has spent an hour for
nothing.

If the application installs `olgunozoktas/laravel-page-performance`, run these
two commands first:

```bash
php -d opcache.enable_cli=1 artisan perf:pages    # queries, N+1, Livewire, Blade, SEO & CWV HTML audit
php artisan perf:audit                            # static Blade, Livewire, Alpine & CWV scan
```

`references/measuring.md` covers `perf:pages` and also gives zero-dependency
fallbacks (a one-paste browser console snippet and a local profiling provider)
when the package is not installed.

---

## What one Livewire page and request cost

A Livewire update request is not a page load. It is smaller in some ways and
larger in others, and the differences are where the cost hides.

### 1 · The snapshot travels BOTH ways, every time

Every public property is serialized into the `wire:snapshot` attribute, sent to
the browser, and sent back on every update request.

A `public array $rows` holding 500 records is therefore in the HTML, in every
request body, and in every response. It is paid on each keystroke if a text
input is bound with `wire:model.live`.

**The fix is the smallest one that works.** Ask whether the value must survive
the round trip at all:

| The value | Where it belongs |
|---|---|
| A list only the view reads | `render()` view data, or a `#[Computed]` |
| An identifier the client must send back | a public property, with `#[Locked]` |
| A value the client types | a public property |
| Anything derived | `#[Computed]` |

`#[Locked]` does not remove a value from the snapshot. It stops the browser
changing it. Only moving the value out of a public property removes the cost.

### 2 · A model property is a database query on every request

`SupportModels\ModelSynth.php:94` restores a model like this:

```php
(new $class)->newQueryForRestoration($key)->useWritePdo()->firstOrFail();
```

Three facts, and the documentation states none of them:

1. **Deferred on PHP 8.4+, eager below 8.4.** `SupportModels/IsLazy.php:36` uses
   `ReflectionClass::newLazyProxy()` on PHP 8.4+, so an untouched model property
   runs zero queries. Below PHP 8.4 the query always runs on hydrate.
2. **Reused across properties in Livewire v4.4.3+.** `PersistentMiddleware` and
   `ModelSynth` share resolved models per request (`SupportModels::getResolvedModel()`),
   so a model already bound by `SubstituteBindings` or another hydrated property
   is not queried twice in one update request.
3. **`useWritePdo()` still targets the WRITE connection.** An application with
   read replicas sends every Livewire model restoration to the primary. Hold an
   identifier and resolve in `#[Computed]` where read replicas matter.

### 3 · Every request re-renders, unless you say otherwise

An update request runs the component's `render()` again. Three ways to stop it,
in order of how much they change:

- **`#[Renderless]`** on an action (or `.renderless` / `$this->skipRender()`),
  when the action changes nothing the view shows. Test with `assertRenderSkipped()`
  in v4.4+.
- **An island** (`@island`), to re-render one region rather than the component.
- **A nested component**, when the region has its own lifecycle.

A parent re-render does **not** re-render its children. `#[Reactive]` on a child
property is what forces it, and that is the cost the attribute buys.

### 4 · Request frequency is a design decision

`wire:model.live` on a text input is one request per keystroke. The modifiers
are the fix, and they are not equivalent:

| Binding | Sends |
|---|---|
| `wire:model` | on submit only |
| `wire:model.blur` | syncs client state on blur; sends on action (use `.live.blur` for immediate server sync) |
| `wire:model.change` | syncs client state on change (use `.live.change` for server sync) |
| `wire:model.live` | on every input event |
| `wire:model.live.debounce.500ms` | after 500 ms of quiet |

`wire:poll` with no modifier polls **every 2.5 seconds, for every open tab,
forever**. Give it an explicit interval (`wire:poll.30s`, or `wire:poll.1m` in
v4.4+) and add `.visible` so off-screen elements stay idle.

### 5 · A cached computed property is the cheapest cache and the most dangerous

`#[Computed]` memoizes for one request. `persist: true` caches per component
instance. `cache: true` caches across the whole application.

**`cache: true` is keyed on the component name and the method name only.** It
holds no user and no tenant, so a computed property that reads `auth()` serves
the first person's data to everybody. Always add identity via `key:`.

### 6 · Every page with a component becomes uncacheable

`SupportDisablingBackButtonCache` runs on each component boot and adds:

```
Cache-Control: no-cache, must-revalidate, no-store, max-age=0, private
```

This is correct behind a login and expensive on a public landing page. Never
strip `no-store` from a page that contains a CSRF token, session cookie, or
Livewire snapshot — that publishes one visitor's tokens to the next visitor.

### 7 · Anonymous Blade components inside loops dominate PHP render time

Standard Blade renders every `<x-badge>`, `<x-icon>`, and `<x-card>` through
Laravel's view factory, path resolution, and event dispatch. On a table or feed
with hundreds of rows, anonymous component dispatch becomes the main PHP cost.

Use the built-in Blade optimizer in `olgunozoktas/laravel-page-performance`
(v0.3.0+) so one package handles optimization and profiling together:

```php
use Olgun\PagePerformance\PagePerformance;

PagePerformance::optimize()
    ->in(resource_path('views/components'))
    ->in(resource_path('views/components/icons'), memo: true)
    ->in(resource_path('views/components/static'), fold: true)
    ->includeVendorAnonymous();
```

Measured across 5,000 renders on PHP 8.4 with OPcache and exact byte-for-byte
HTML parity (2026-12-01):

| Tier | 5,000 renders | Speedup | Use for |
|---|---:|---:|---|
| Standard Blade | `140.70 ms` | baseline | Class-based components, dynamic tags |
| Compiled PHP function (default) | `7.87 ms` | **17.9x** | Any anonymous component with props, `@aware`, slots |
| Bounded memo (`memo: true`) | `2.52 ms` | **55.8x** | Repeated icons/badges/pills (capped at 2048 entries, Octane-safe) |
| Static fold (`fold: true` + `@unblaze`) | `0.29 ms` | **485x** | Pure static wrappers and literal-prop primitives |

Keep `livewire/blaze` only when a third-party UI kit (such as Flux UI) requires
it; `laravel-page-performance` coexists cleanly and prevents six upstream Blaze
edge cases (`$app` prop shadowing, `@aware` in comments, unsafe global-state
folding, `view()`/`@include()` breakage, unbounded memo growth, and global
`View::composer('*')`).

### 8 · Core Web Vitals (LCP, CLS, INP) and instant pages

Server speed alone does not produce an instant page if the browser stalls on
HTML assets or layout shifts:

- **LCP:** put `fetchpriority="high"` on at most 1–2 hero images, NEVER pair
  `fetchpriority="high"` with `loading="lazy"`, keep `<script src>` non-blocking
  (`defer`, `async`, or `type="module"`), and include `crossorigin` on every
  `<link rel="preload" as="font">`.
- **CLS:** set explicit `width` and `height` on `<img>`, include `[x-cloak] {
  display: none !important; }` in critical CSS, and match `@placeholder` height
  to the resolved lazy component.
- **INP:** keep Alpine `x-data` small (`Alpine.data()` instead of large inline
  objects), use `content-visibility: auto` + `contain-intrinsic-size` strictly
  on below-the-fold sections, and yield long JS loops with `scheduler.yield()`.
- **Instant navigation:** use `wire:navigate.hover` + `wire:transition.navigate`
  (v4.4+) inside Livewire SPA surfaces; use `@perfSpeculationRules` on public
  multi-page links (automatically excludes `/logout`, `/admin`, `/livewire-*`,
  and `[wire\:navigate]`); and add `AddPerformanceHints` on public stateless
  routes for HTTP `Link` preload Early Hints.

---

## The catalogue

`references/bottlenecks.md` lists 13 symptoms, each with its cause, the
measurement that confirms it, and the fix. `references/measuring.md` shows how
to measure before and after every change.

**Running a persistent worker?** Item 11 covers Octane, FrankenPHP, Swoole, and
RoadRunner.

---

## The scanner

```bash
php bin/scan-performance.php <path-to-app>   # 10 checks. Exit 0 clean, >0 findings, 2 on 0 files
php bin/scan-performance.php --self-test     # prove every rule and directory walk works
```

It reads source text with no bootstrap, no database, and no autoloader. It works
on an application root (`app/`, `resources/views/`, `packages/`) or any
subdirectory (`app/Livewire`, `resources/views/components`) and refuses a path
that reads 0 files (exit 2).

**A finding is a candidate, not a verdict.** Measure with `perf:pages` before
acting on it.
