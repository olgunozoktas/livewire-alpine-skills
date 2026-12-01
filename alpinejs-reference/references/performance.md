# Alpine.js performance and Core Web Vitals

Alpine is small (~15 KB gzipped) and has no virtual DOM, so most slow Alpine
pages come from DOM size, excessive reactive proxies, layout shifts, or long
event handlers — not from Alpine itself.

---

## 1 · Keep `x-data` small with `Alpine.data()`

Inlining a 40-line object literal inside `x-data="{ ... }"` inside a loop
duplicates the string in every row of server HTML and forces Alpine to compile a
separate `Function` per row.

Register the behavior once and reference it by name:

```js
document.addEventListener('alpine:init', () => {
    Alpine.data('rowMenu', (id) => ({
        id,
        open: false,
        toggle() { this.open = ! this.open },
    }))
})
```

```html
<div x-data="rowMenu(42)">...</div>
```

Benefits: smaller HTML payload, faster parse, CSP-safe compatibility, and
shared compiled logic.

---

## 2 · Skip deep reactivity on large read-only lists with `Alpine.raw()`

Every object or array placed directly in `x-data` is wrapped in a deep ES Proxy.
For a read-only catalog of 1,000+ rows that only gets replaced wholesale (for
example, from a search response), wrap it with `Alpine.raw()` or store it as a
non-reactive field outside the proxy:

```js
Alpine.data('catalog', () => ({
    items: [],
    setItems(rows) {
        // Avoid wrapping every row's nested keys in reactive Proxies
        this.items = Alpine.raw(rows)
    },
}))
```

Always key `<template x-for="row in items" :key="row.id">` so reorders move
existing DOM nodes instead of tearing them down.

---

## 3 · Prevent Cumulative Layout Shift (CLS)

- **Always include `[x-cloak]` in your critical stylesheet:**
  ```css
  [x-cloak] { display: none !important; }
  ```
  Without it, dropdowns, modals, and tabs flash open before Alpine boots, then
  collapse and shift the page. In Alpine v3.17+, `Alpine.morph()` no longer
  re-applies `x-cloak` to already-live elements during DOM morphs.
- **Choose `x-show` vs `x-if` deliberately:**
  - `x-show` keeps the DOM mounted and toggles `display` (instant reopen, supports
    `x-transition`, counts toward initial DOM node count).
  - `x-if` omits heavy hidden panels (modals, drawers, secondary tabs) from the
    initial DOM so first render stays light.
- **Reserve space for async regions and scrollbars:** give containers initialized by `x-init`
  or `x-intersect` an explicit `min-height` or CSS `aspect-ratio`, and add
  `html { scrollbar-gutter: stable; }` when using `x-trap.noscroll` so locking
  body scroll does not shift the page horizontally.

---

## 4 · Protect Interaction to Next Paint (INP < 200 ms)

- **Debounce or throttle high-frequency listeners:**
  ```html
  <input x-model.debounce.250ms="query">
  <div @scroll.passive.throttle.100ms="onScroll()">...</div>
  ```
  Add `.passive` to `scroll`, `wheel`, `touchstart`, and `touchmove` handlers
  that do not call `preventDefault()`, so the browser compositor never waits for
  JavaScript before scrolling.
- **Yield long client loops (> 50 ms):** when filtering or formatting large
  datasets client-side, yield back to the browser between chunks so clicks and
  typing stay responsive:
  ```js
  const yieldToMain = () =>
      globalThis.scheduler?.yield
          ? scheduler.yield()
          : new Promise((resolve) => setTimeout(resolve, 0))
  ```
- **Avoid layout thrashing:** never read geometric properties (`offsetHeight`,
  `getBoundingClientRect()`) inside a loop that mutates styles or classes; read
  all measurements first, then apply all DOM writes.

---

## 5 · Defer off-screen work and skip static subtrees

- **Lazy-initialize below-the-fold widgets with `x-intersect.once`:**
  ```html
  <div x-data="chartWidget" x-intersect.once.margin.200px="mountChart()"></div>
  ```
- **Skip Alpine tree walking on large static HTML blocks with `x-ignore`:**
  for long Markdown articles, syntax-highlighted code blocks, or static SVG maps
  that contain zero Alpine directives, put `x-ignore` on the wrapper so Alpine
  and its `MutationObserver` do not walk thousands of static child nodes.
- **Use CSS `content-visibility: auto` strictly below the fold:**
  ```css
  .below-fold-section {
      content-visibility: auto;
      contain-intrinsic-size: auto 500px;
  }
  ```
  Never apply `content-visibility: auto` to above-the-fold hero or LCP content.
- **Virtualize lists over ~500 rows:** progressive "load more" appends still grow
  DOM size indefinitely on deep scroll. For 1,000+ rows, combine a fixed-height
  virtual scroll window (`ROW_HEIGHT` + `OVERSCAN` + `@scroll.passive` rAF) with
  `Alpine.raw()` and chunked `scheduler.yield()` filtering so live DOM nodes stay
  constant (~25–40 elements) and INP stays under 50 ms.

---

## 6 · Verify Alpine performance and strict CSP

Run deterministic static checks before shipping:

```bash
python3 <alpinejs-reference>/bin/review.py resources/views/**/*.blade.php
python3 <alpinejs-security>/bin/review-security.py resources/views/**/*.blade.php
php artisan perf:audit --category=alpine
```

In browser/Playwright checks under strict CSP (no `'unsafe-eval'`), assert:
- Zero `securitypolicyviolation` events and zero console errors on mount and interaction.
- `CLS === 0` across initial load, drawer open (`x-cloak` + `scrollbar-gutter: stable`), and row selection.
- `INP < 200 ms` while typing filters across the full dataset, plus dwell timers firing at the exact duration and cancelling on scroll-out or tab hide.
