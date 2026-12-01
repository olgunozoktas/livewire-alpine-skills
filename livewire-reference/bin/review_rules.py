"""The rule tables of review.py: split on 2026-11-02 (a code file holds at most 400 lines)."""
import re

ERROR, WARN, INFO = "ERROR", "WARN", "INFO"

RESERVED = [
    "reset", "validate", "dispatch", "redirect", "redirectRoute", "redirectIntended",
    "redirectAction", "skipRender", "fill", "pull", "only", "all", "js", "stream",
    "authorize", "resetPage", "setPage", "nextPage", "previousPage", "getId",
    "resetValidation", "addError", "getErrorBag", "skipTransition", "transition",
]

RULES = [
    # id, severity, pattern, message, fix, a hit sample, a miss sample
    ("v3-route-get", ERROR,
     r"Route::get\(\s*['\"][^'\"]*['\"]\s*,\s*[A-Z]\w*::class\s*\)",
     "v3 routing for a page component.",
     "Use Route::livewire('/path', 'pages::name') — required for SFC/MFC.",
     "Route::get('/posts', ShowPosts::class);",
     "Route::livewire('/posts', 'pages::posts');"),

    ("v3-wire-model-defer", ERROR,
     r"wire:model\.defer\b",
     "wire:model.defer was removed in v4.",
     "Deferred is the DEFAULT in v4 — just use wire:model.",
     '<input wire:model.defer="title">',
     '<input wire:model="title">'),

    ("v3-wire-scroll", ERROR,
     r"\bwire:scroll\b",
     "wire:scroll was renamed in v4.",
     "Use wire:navigate:scroll.",
     '<div wire:scroll>',
     '<div wire:navigate:scroll>'),

    ("v3-transition-modifiers", ERROR,
     r"wire:transition\.(opacity|scale|duration|delay|origin)\b",
     "v3 wire:transition modifiers were removed in v4.",
     "v4 uses the View Transitions API (only wire:transition.navigate exists in v4.4+). "
     "Use #[Transition(type:)] plus CSS, wire:transition.navigate, or Alpine's x-transition.",
     '<div wire:transition.opacity>',
     '<main wire:transition.navigate>'),

    ("v3-js-action", WARN,
     r"\$wire\.\$js\(\s*['\"]",
     "Deprecated JS action syntax.",
     "Assign instead: this.$js.name = () => {}",
     "$wire.$js('save', () => {})",
     "this.$js.save = () => {}"),

    ("v3-hooks", ERROR,
     r"Livewire\.hook\(\s*['\"](commit|request)['\"]",
     "The commit/request hooks are deprecated.",
     "Use Livewire.interceptMessage() / Livewire.interceptRequest().",
     "Livewire.hook('commit', cb)",
     "Livewire.interceptMessage(cb)"),

    ("v3-stream-to", ERROR,
     r"\$this->stream\([^)]*\bto\s*:",
     "stream(to:) is the legacy v3 parameter.",
     "Use name: (matches wire:stream), el: (a selector) or ref: (a wire:ref).",
     "$this->stream(to: '#out', content: 'x');",
     "$this->stream(content: 'x', name: 'out');"),

    ("v3-entangle-directive", ERROR,
     r"@entangle\(",
     "The @entangle Blade directive is deprecated and breaks on element removal.",
     "Read and write $wire.property directly.",
     'x-data="{ o: @entangle(\'open\') }"',
     'x-data="{ o: false }"'),

    ("entangle-discouraged", WARN,
     r"\$wire\.entangle\(",
     "$wire.entangle() duplicates state and is discouraged.",
     "Use $wire.property directly.",
     "$wire.entangle('open')",
     "$wire.open"),

    ("unclosed-component-tag", ERROR,
     r"<livewire:[a-z0-9:.-]+(?:\s+[^>]*?)?(?<![/\"'])>(?![\s\S]*?</livewire:)",
     "Component tag is not closed.",
     "v4 needs <livewire:name /> or an explicit closing tag, or later markup "
     "is read as slot content and the component does not render.",
     '<livewire:counter>',
     '<livewire:counter />'),

    # foreach-missing-key is a nesting-aware code check in foreach_keys.py (handles bodies of any length).

    ("script-wrapper-in-sfc", WARN,
     r"@script\b",
     "@script is only for CLASS-BASED components.",
     "Single-file and multi-file components use a bare <script> tag.",
     "@script\n<script></script>\n@endscript",
     "<script>this.$js.x = () => {}</script>"),

    ("alpine-double-include", ERROR,
     r"(cdn\.jsdelivr\.net/npm/alpinejs|from\s+['\"]alpinejs['\"]|Alpine\.start\(\))",
     "Alpine looks separately included.",
     'Livewire bundles Alpine. Two copies give "Detected multiple instances of '
     'Alpine running" and "$wire is not defined".',
     "<script src='https://cdn.jsdelivr.net/npm/alpinejs@3.x.x/dist/cdn.min.js'></script>",
     "<div x-data='{ open: false }'></div>"),

    ("unquoted-blade-in-js", ERROR,
     r"\$wire\.[A-Za-z_]\w*\(\s*\{\{\s*\$[A-Za-z_][\w>\-]*(?:->\w+)*\s*\}\}\s*\)",
     "Unquoted Blade value inside a JavaScript expression.",
     "Quote it: $wire.method('{{ $model->uuid }}'). Integer ids happen to work, "
     "so this only breaks the day you switch to UUIDs.",
     'x-on:click="$wire.del({{ $p->uuid }})"',
     'x-on:click="$wire.del(\'{{ $p->uuid }}\')"'),

    ("async-mutates-state", ERROR,
     r"#\[Async\][\s\S]{0,240}?\$this->\w+\s*(?:\+\+|--|=[^=])",
     "An #[Async] action mutating component state.",
     "Async actions run in PARALLEL from the same snapshot, so updates are "
     "lost. Use async only for pure side effects.",
     "#[Async]\npublic function inc() { $this->count++; }",
     "#[Async]\npublic function log() { Activity::log('x'); }"),

    ("public-model-id", WARN,
     r"public\s+\$(\w*[Ii]d)\s*(?:=|;)",
     "A public id property is client-mutable.",
     "Add #[Locked], or store the whole model — a model property has its key "
     "locked automatically.",
     "public $postId;",
     "#[Locked]\npublic $postId;"),

    ("find-without-authorize", ERROR,
     r"function\s+\w+\s*\([^)]*\)\s*(?::\s*\w+\s*)?\{(?:(?!\bfunction\b)[\s\S]){0,400}?::(?:find|findOrFail)\s*\((?:(?!\bfunction\b)[\s\S]){0,400}?->(?:delete|update|save)\s*\(",
     "A model is fetched and written without an authorization check.",
     "Action parameters are untrusted input. Call $this->authorize(...) or use "
     "#[Authorize] before writing.",
     "public function del($id) { $p = Post::find($id); $p->delete(); }",
     "public function del($id) { $p = Post::find($id); $this->authorize('delete', $p); $p->delete(); }"),

    ("eloquent-public-property", WARN,
     r"public\s+\$\w+\s*=\s*\[\s*\];?\s*\n[\s\S]{0,200}?\$this->\w+\s*=\s*\w+::(?:all|where|query)\(",
     "A query result stored in a public property.",
     "Query constraints are lost between requests and the query re-runs on "
     "every hydrate. Use a #[Computed] property.",
     "public $posts = [];\npublic function mount() { $this->posts = Post::all(); }",
     "#[Computed]\npublic function posts() { return Post::all(); }"),

    ("upload-reserved", ERROR,
     r"use\s+WithFileUploads;[\s\S]{0,600}?public\s+function\s+upload\s*\(",
     '"upload" is reserved on a WithFileUploads component.',
     "Rename the method — save() is the convention.",
     "use WithFileUploads;\npublic function upload() {}",
     "use WithFileUploads;\npublic function save() {}"),

]

# Some rules need context a single regex cannot express.
# If this pattern appears INSIDE the match, the finding is suppressed.
SUPPRESS_IF_IN_MATCH = {
    "find-without-authorize": r"\bauthorize\s*\(|#\[Authorize",
}
# If this pattern appears in the N characters BEFORE the match, suppress it.
SUPPRESS_IF_BEFORE = {
    "public-model-id": (r"#\[Locked\]", 40),
}

VOID_TAGS = {
    "area", "base", "br", "col", "embed", "hr", "img", "input", "link", "meta",
    "param", "source", "track", "wbr",
}

# Blade control directives that open a block, and the ones that close it.
