#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * A static scan for Livewire, Blade, and Core Web Vitals performance costs.
 *
 * It reads source text. It needs no bootstrap, no database and no autoloader,
 * so it runs in CI and in a checkout without installed dependencies.
 *
 * It finds SHAPES that cost. It does not measure. Measurement needs a running
 * application (`php artisan perf:pages` or `references/measuring.md`).
 *
 * Exit codes:
 *   0 — clean (scanned >= 1 file, 0 findings)
 *   1 — findings reported
 *   2 — bad path or 0 files scanned (never mistaken for clean)
 */

const RULES = [
    'model-on-public-property' => 'A model or Eloquent collection on a public property. Livewire re-queries it through the WRITE connection.',
    'unbounded-public-array' => 'A public array with no #[Locked]. Every element travels to the browser and back on every request.',
    'live-binding-on-text' => 'wire:model.live on a text input sends one request per keystroke. Use .blur, .change, or .live.debounce.',
    'poll-without-interval' => 'wire:poll with no interval polls every 2.5 seconds, for every visitor, forever. Add an interval and .visible.',
    'computed-in-loop' => 'A $this->method() call inside a Blade loop runs on every iteration instead of memoizing like a #[Computed] property.',
    'reactive-prop' => '#[Reactive] re-renders this child every time the parent renders. That is the cost it buys.',
    'cached-computed-no-key' => '#[Computed(cache: true)] without key: shares one cached value across all users and tenants.',
    'lcp-lazy-conflict' => '<img> combines fetchpriority="high" with loading="lazy", which delays LCP.',
    'render-blocking-script' => '<script src> inside <head> without defer, async, or type="module" blocks first render.',
    'unsafe-fold-component' => 'fold: true Blade component references dynamic runtime state outside @unblaze.',
];

/** @return list<array{0:string,1:int,2:string,3:string}> */
function findings(string $file, string $source): array
{
    $out = [];
    $isComponent = str_contains($source, 'extends Component')
        || str_contains($source, 'new class extends Component');
    $lines = explode("\n", $source);

    // Collect `use App\Models\Foo;` imports for accurate model-property detection.
    $modelImports = [];
    if (preg_match_all('/^\s*use\s+[\w\\\\]*\\\\Models\\\\(\w+)(?:\s+as\s+(\w+))?\s*;/m', $source, $im, PREG_SET_ORDER) > 0) {
        foreach ($im as $match) {
            $modelImports[] = $match[2] ?? $match[1];
        }
    }

    // Check unsafe compile-time folding on @blaze/@perf components.
    if (preg_match('/@(?:blaze|perf)\([^)]*\bfold\s*:\s*true\b/i', $source) === 1) {
        $stripped = (string) preg_replace('/@unblaze\b.*?@endunblaze/s', '', $source);
        $stripped = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $stripped);
        if (preg_match('/@auth\b|@guest\b|@can\b|@csrf\b|@error\b|\bauth\s*\(|\bAuth::|\bsession\s*\(|\bSession::|\brequest\s*\(|\bRequest::|\$errors\b|\bold\s*\(|\bnow\s*\(|\btoday\s*\(|\bDB::|<livewire:|@livewire\b/', $stripped) === 1) {
            $lineNo = 1;
            foreach ($lines as $idx => $l) {
                if (str_contains($l, '@blaze') || str_contains($l, '@perf')) {
                    $lineNo = $idx + 1;

                    break;
                }
            }
            $out[] = [$file, $lineNo, 'unsafe-fold-component', trim($lines[$lineNo - 1] ?? '')];
        }
    }

    $loopDepth = 0;
    $inHead = false;

    foreach ($lines as $i => $line) {
        $n = $i + 1;
        $above = ($i > 0 ? $lines[$i - 1] : '')."\n".($i > 1 ? $lines[$i - 2] : '');
        $lower = strtolower($line);

        if (str_contains($lower, '<head')) {
            $inHead = true;
        }
        if (str_contains($lower, '</head>')) {
            $inHead = false;
        }

        if (preg_match('/@(?:foreach|forelse)\s*\(/', $line) === 1) {
            $loopDepth++;
        }

        if ($isComponent && preg_match('/^\s*public\s+(\??[\w\\\\|]+)?\s*\$(\w+)/', $line, $m) === 1) {
            $type = trim((string) ($m[1] ?? ''), '?');
            $short = $type === '' ? '' : substr((string) strrchr('\\'.$type, '\\'), 1);
            $locked = str_contains($above, '#[Locked]');

            if (in_array($short, ['Model', 'Collection', 'EloquentCollection'], true)
                || ($short !== '' && in_array($short, $modelImports, true))) {
                $out[] = [$file, $n, 'model-on-public-property', trim($line)];
            }

            if (! $locked && preg_match('/\barray\b/i', $type) === 1) {
                $out[] = [$file, $n, 'unbounded-public-array', trim($line)];
            }

            if (str_contains($above, '#[Reactive]')) {
                $out[] = [$file, $n, 'reactive-prop', trim($line)];
            }
        }

        if ($isComponent && preg_match('/#\[Computed\([^)]*\bcache\s*:\s*true\b(?![^)]*\bkey\s*:)/i', $line) === 1) {
            $out[] = [$file, $n, 'cached-computed-no-key', trim($line)];
        }

        if ($loopDepth > 0 && preg_match('/\$this->([a-zA-Z_]\w*)\s*\(/', $line, $callMatch) === 1) {
            $method = $callMatch[1];
            if (! in_array($method, ['getId', 'getName'], true)) {
                $out[] = [$file, $n, 'computed-in-loop', trim($line)];
            }
        }

        if (preg_match('/@(?:endforeach|endforelse)\b/', $line) === 1) {
            $loopDepth = max(0, $loopDepth - 1);
        }

        // Blade-side Livewire costs.
        if (preg_match('/wire:model\.live(?!\.debounce)(?![\w.])/', $line) === 1
            && preg_match('/<(input|textarea)\b/i', $line.$above) === 1) {
            $out[] = [$file, $n, 'live-binding-on-text', trim($line)];
        }

        if (preg_match('/wire:poll(?![.\w])/', $line) === 1) {
            $out[] = [$file, $n, 'poll-without-interval', trim($line)];
        }

        // Core Web Vitals HTML costs.
        if (str_contains($lower, '<img')
            && str_contains($lower, 'fetchpriority="high"')
            && str_contains($lower, 'loading="lazy"')) {
            $out[] = [$file, $n, 'lcp-lazy-conflict', trim($line)];
        }

        if ($inHead
            && str_contains($lower, '<script')
            && str_contains($lower, 'src=')
            && ! str_contains($lower, 'defer')
            && ! str_contains($lower, 'async')
            && ! str_contains($lower, 'type="module"')
            && ! str_contains($lower, "type='module'")) {
            $out[] = [$file, $n, 'render-blocking-script', trim($line)];
        }
    }

    return $out;
}

/**
 * Walk a Laravel app root OR a direct subdirectory (such as app/Livewire).
 *
 * @return array{0: list<array{0:string,1:int,2:string,3:string}>, 1: int}
 */
function scanPath(string $root): array
{
    $conventional = array_values(array_filter(
        [$root.'/app', $root.'/resources/views', $root.'/packages'],
        static fn (string $dir): bool => is_dir($dir),
    ));

    $dirs = $conventional !== [] ? $conventional : [$root];
    $all = [];
    $filesScanned = 0;

    foreach ($dirs as $dir) {
        $filter = new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            static fn (SplFileInfo $e): bool => ! $e->isDir()
                || ! in_array($e->getFilename(), ['vendor', 'node_modules', '.git', 'storage'], true),
        );

        foreach (new RecursiveIteratorIterator($filter) as $f) {
            if (! $f instanceof SplFileInfo || $f->getExtension() !== 'php') {
                continue;
            }

            $filesScanned++;
            $all = array_merge($all, findings(
                ltrim(str_replace($root, '', $f->getPathname()), '/'),
                (string) file_get_contents($f->getPathname()),
            ));
        }
    }

    return [$all, $filesScanned];
}

function selfTest(): int
{
    $component = static fn (string $body, string $imports = ''): string => "<?php\n\n{$imports}class A extends Component\n{\n{$body}\n}\n";

    $cases = [
        ['model-on-public-property', true,  $component('    public Model $post;')],
        ['model-on-public-property', true,  $component('    public Post $post;', "use App\\Models\\Post;\n\n")],
        ['model-on-public-property', false, $component("    public string \$title = '';")],
        ['unbounded-public-array',   true,  $component('    public array $rows = [];')],
        ['unbounded-public-array',   false, $component("    #[Locked]\n    public array \$rows = [];")],
        ['reactive-prop',            true,  $component("    #[Reactive]\n    public string \$filter = '';")],
        ['reactive-prop',            false, $component("    public string \$filter = '';")],
        ['cached-computed-no-key',   true,  $component("    #[Computed(cache: true)]\n    public function data() {}")],
        ['cached-computed-no-key',   false, $component("    #[Computed(cache: true, key: 'user-1')]\n    public function data() {}")],
        ['computed-in-loop',         true,  "@foreach (\$items as \$item)\n    {{ \$this->expensiveLookup(\$item->id) }}\n@endforeach"],
        ['computed-in-loop',         false, "@foreach (\$items as \$item)\n    {{ \$this->memoizedList[\$item->id] }}\n@endforeach"],
        ['live-binding-on-text',     true,  '<input type="text" wire:model.live="q">'],
        ['live-binding-on-text',     false, '<input type="text" wire:model.live.debounce.500ms="q">'],
        ['live-binding-on-text',     false, '<input type="text" wire:model.blur="q">'],
        ['live-binding-on-text',     false, '<select wire:model.live="sort"></select>'],
        ['poll-without-interval',    true,  '<div wire:poll>'],
        ['poll-without-interval',    false, '<div wire:poll.30s.visible>'],
        ['poll-without-interval',    false, '<div wire:poll.1m.visible>'],
        ['lcp-lazy-conflict',        true,  '<img src="/hero.webp" fetchpriority="high" loading="lazy">'],
        ['lcp-lazy-conflict',        false, '<img src="/hero.webp" fetchpriority="high" width="1200" height="600">'],
        ['render-blocking-script',   true,  "<head>\n<script src=\"/app.js\"></script>\n</head>"],
        ['render-blocking-script',   false, "<head>\n<script src=\"/app.js\" defer></script>\n</head>"],
        ['unsafe-fold-component',    true,  "@perf(fold: true)\n<div>{{ auth()->user()->name }}</div>"],
        ['unsafe-fold-component',    false, "@perf(fold: true)\n<div>@unblaze{{ auth()->user()->name }}@endunblaze</div>"],
        ['model-on-public-property', false, "<?php\n\nclass A\n{\n    public Model \$post;\n}\n"],
    ];

    $failed = 0;

    foreach ($cases as [$rule, $shouldFire, $source]) {
        $fired = false;

        foreach (findings('t.php', $source) as $f) {
            if ($f[2] === $rule) {
                $fired = true;
            }
        }

        if ($fired !== $shouldFire) {
            $failed++;
            printf("  FAIL  %-30s expected %s\n", $rule, $shouldFire ? 'to fire' : 'to stay silent');
        }
    }

    // Prove the directory walk works on both an empty dir and a non-app-root subdirectory.
    $totalChecks = count($cases) + 2;
    $tmp = sys_get_temp_dir().'/lw-perf-selftest-'.bin2hex(random_bytes(4));
    mkdir($tmp.'/empty', 0755, true);
    mkdir($tmp.'/sub', 0755, true);
    file_put_contents($tmp.'/sub/Bad.php', $component('    public array $rows = [];'));

    [, $emptyCount] = scanPath($tmp.'/empty');
    if ($emptyCount !== 0) {
        $failed++;
        printf("  FAIL  %-30s expected 0 files in empty dir, got %d\n", 'walk-empty-dir', $emptyCount);
    }

    [$subFindings, $subCount] = scanPath($tmp.'/sub');
    if ($subCount !== 1 || count($subFindings) !== 1) {
        $failed++;
        printf("  FAIL  %-30s expected 1 file and 1 finding in subdir, got %d/%d\n", 'walk-subdir', $subCount, count($subFindings));
    }

    unlink($tmp.'/sub/Bad.php');
    rmdir($tmp.'/sub');
    rmdir($tmp.'/empty');
    rmdir($tmp);

    printf("scan-performance.php self-test — %d/%d checks passed\n", $totalChecks - $failed, $totalChecks);

    return $failed === 0 ? 0 : 1;
}

$args = array_slice($argv, 1);

if (in_array('--self-test', $args, true)) {
    exit(selfTest());
}

$root = rtrim($args[0] ?? getcwd(), '/');

if (! is_dir($root)) {
    fwrite(STDERR, "Not a directory: {$root}\n");
    exit(2);
}

[$all, $filesScanned] = scanPath($root);

if ($filesScanned === 0) {
    fwrite(STDERR, "0 PHP files scanned under {$root} — check the path (not a clean result).\n");
    exit(2);
}

foreach ($all as [$file, $line, $rule, $code]) {
    printf("%s:%d  [%s]\n      %s\n      %s\n\n", $file, $line, $rule, RULES[$rule], $code);
}

printf("%d finding(s) in %d file(s)\n", count($all), $filesScanned);

exit(count($all) === 0 ? 0 : 1);
