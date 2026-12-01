# alpinejs-reference

An [Agent Skill](https://agentskills.io/what-are-skills) for **Alpine.js v3** —
written from all 55 files of the official documentation.

Alpine is not only a Laravel tool. It runs with Blade, Rails, Django, Hotwire and
any HTML-over-the-wire stack, so the language reference lives here rather than
inside a Laravel skill.

**In a Laravel project, invoke `livewire-reference` instead** — it is the entry
point for the whole stack and pulls this skill in via `bin/stack.sh`. Use this
one directly for Alpine outside Laravel.

---

## Why it exists

Alpine's traps are quiet ones. `x-if` on a non-`<template>` element silently does
nothing. `x-cloak` without its CSS does nothing. A `$watch` callback that writes
to the object it watches loops forever. `x-modelable` clones through JSON, so a
`File` arrives without its name, size or type. None of these produce a useful
error message.

And v2 idioms still circulate — one of them, `$el`, is *silently wrong* rather
than broken: it meant the component **root** in v2 and means the **current
element** in v3.

---

## Layout

```
SKILL.md                  always loaded — mental model, the three rules, Livewire pairing
references/               6 files (directives, magics/globals, plugins, performance, extending, v2-to-v3)
bin/review.py             14 rules, 30 self-test cases
```

| File | Covers |
|---|---|
| `references/directives.md` | All 18 directives — every `x-on` and `x-model` modifier, every input type, the transition helper *and* class APIs, the `x-bind` object syntax |
| `references/magics-globals.md` | All 9 magics, globals (`Alpine.data`, `Alpine.store`, `Alpine.bind`, `Alpine.deferInit`, `Alpine.raw`), `init()`/`destroy()`, lifecycle events, installing |
| `references/plugins.md` | All 9 official plugins — mask, intersect (`x-intersect.dwell`), persist, collapse, focus/trap, anchor, sort, resize (`x-resize.viewport`), morph |
| `references/performance.md` | INP, CLS, FOUC prevention (`[x-cloak]`, `Alpine.deferInit`), `Alpine.raw()` for large read-only datasets, `x-for :key`, `x-show` vs `x-if`, CSP builds |
| `references/extending.md` | `Alpine.directive()` and `Alpine.magic()`, `evaluateLater`/`effect`/`cleanup`, authoring plugins, the reactivity engine, async, the CSP build |
| `references/v2-to-v3.md` | The v2 → v3 upgrade guide — every breaking change and both deprecations |

---

## The tool

```bash
python3 bin/review.py <file>...      # v2-isms and documented traps
python3 bin/review.py --self-test    # 30 cases prove all 14 rules still fire
python3 bin/review.py --json <file>  # machine-readable
```

Exit code is the error count, so it gates.

**14 rules** — 12 pattern rules plus two that read the whole file: `x-spread`, `x-show.transition`, `x-if.transition`, `.away`,
`deferLoadingAlpine`, bound `x-ref`, `x-if`/`x-for` not on a `<template>`,
`x-for` without `:key`, `x-html` on untrusted content, `$persist` with an arrow
function inside `Alpine.data()`, a `$watch` callback that writes to the object it
watches, `x-cloak` with no `[x-cloak]` CSS, and Alpine directives in a file with
no `x-data`.

**Calibrated in both directions** — 7 errors on v2-era markup, **0 findings on
correct Livewire+Alpine**. The no-`x-data` check knows two things a naive version
gets wrong: `x-data` may sit on an **ancestor**, and inside a Livewire component
it is not needed at all, because every component root is already an Alpine
component.

---

## Using it with Livewire

Livewire v4.4 bundles **Alpine v3** (verified through **v3.17.5**) and every Alpine plugin except
`@alpinejs/ui`. Do not add a second copy — that gives you
"Detected multiple instances of Alpine running" and `$wire is not defined`.

Three plugins have a Livewire counterpart. Inside a Livewire component prefer the
Livewire one, because it calls a component action directly:

| Task | Alpine | Prefer in Livewire |
|---|---|---|
| Viewport intersection | `x-intersect` | `wire:intersect` |
| Drag-and-drop sorting | `x-sort` | `wire:sort` |
| Teleporting markup | `x-teleport` | `@teleport` |

**`wire:transition` is not `x-transition`.** In Livewire v4 it uses the View
Transitions API (including `wire:transition.navigate` in v4.4); Alpine's keeps its full modifier and
class API.

---

## Provenance

Verified against `packages/docs/src/en` and source in
[`alpinejs/alpine`](https://github.com/alpinejs/alpine) through **v3.17.5**
(`Alpine.deferInit`, `Alpine.raw`, `x-intersect.dwell`, `x-resize.viewport`,
and CSP build hardening).

Coverage is verified by extracting the API surface — every directive, magic,
global and plugin — and diffing it against the skill.
**Last audit 2026-12-01: clean.**

The Livewire skill's `bin/refresh.sh` re-audits this one too.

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

Companion package: [**olgunozoktas/laravel-page-performance**](https://github.com/olgunozoktas/laravel-page-performance).

---

## License

MIT. Content derived from the Alpine.js documentation, MIT licensed,
© Caleb Porzio and contributors.
