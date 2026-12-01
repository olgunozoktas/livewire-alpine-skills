#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * A static security scan of Livewire components.
 *
 * The scanner reads source text. It needs no bootstrap, no database and no
 * autoloader. It therefore runs in CI, in a hook, and in a checkout without
 * installed dependencies. A reflection tool cannot run in those places.
 *
 * This scanner is a first check. The boundary is the canary sweep in the skill.
 * This scanner finds the shapes that are visible in the source text.
 *
 * The exit code is the number of findings. The scanner can therefore gate a
 * build.
 */

const RULES = [
    'model-on-public-property' => 'A public property typed as an Eloquent model or collection publishes its class name and primary key into wire:snapshot.',
    'identity-named-public-property' => 'A public property named for a protected field is published into wire:snapshot and is writable by the browser.',
    'public-page-props' => 'A page-prop property must be private, or every page publishes its whole prop bag.',
    'unauthorized-mutator' => 'A public method that looks like it mutates a record, with no authorize/policy/gate/can call. Every public method is callable from the browser.',
    'url-writable-identifier' => 'A #[Url] property with an identifier name and no #[Locked]. Any link can then set the record that this component reads.',
    'untyped-public-property' => 'A public property with no type. The browser can send an array where the code expects a string.',
    'computed-cache-without-key' => 'A #[Computed(cache: true)] with no key. Livewire keys it on the component name only, so every user reads the first user\'s value.',
];

/** Field names that are somebody's identity, whatever the type says. */
const PROTECTED_NAMES = [
    'email', 'payerEmail', 'payerName', 'payerCompany', 'customerEmail',
    'firstName', 'lastName', 'surname', 'fullName', 'phone', 'phoneNumber',
    'ssn', 'taxId', 'apiKey', 'secret', 'token', 'password', 'accessToken',
];

/** Types that publish a class name and a primary key. */
const MODEL_HINTS = ['Model', 'Collection', 'EloquentCollection'];

/**
 * Property names that select a record.
 *
 * The rule is deliberately narrow. `#[Url]` is a correct feature for a tab, a
 * filter or a sort, and a rule that reports every `#[Url]` property reports
 * mostly correct code. A person switches off a check like that.
 *
 * An identifier is different. `#[Url] public $postId` lets any link choose the
 * record that the component reads, and the value returns in the snapshot.
 */
const IDENTIFIER_NAMES = ['id', 'uuid', 'key', 'recordId', 'modelId', 'postId', 'userId', 'accountId', 'teamId', 'orderId', 'paymentId'];

function findings(string $file, string $source): array
{
    $out = [];

    if (! preg_match('/\bextends\s+(?:\\\\?Livewire\\\\)?Component\b/', $source)
        && ! str_contains($source, 'new class extends Component')) {
        return $out;
    }

    $lines = explode("\n", $source);

    foreach ($lines as $i => $line) {
        $number = $i + 1;

        // A public, non-static property declaration.
        if (preg_match('/^\s*public\s+(?:readonly\s+)?(\??[\w\\\\|]+)?\s*\$(\w+)/', $line, $m) === 1) {
            $type = trim((string) ($m[1] ?? ''), '?');
            $name = $m[2];
            $locked = $i > 0 && str_contains($lines[$i - 1], '#[Locked]');

            $short = $type === '' ? '' : substr((string) strrchr('\\'.$type, '\\'), 1);

            if ($short !== '' && in_array($short, MODEL_HINTS, true)) {
                $out[] = [$file, $number, 'model-on-public-property', trim($line)];
            }

            if (in_array($name, PROTECTED_NAMES, true)) {
                $out[] = [$file, $number, 'identity-named-public-property', trim($line)];
            }

            if (! $locked && preg_match('/^(pageProps|props|payload|data)$/', $name) === 1
                && preg_match('/\barray\b/i', $type) === 1) {
                $out[] = [$file, $number, 'public-page-props', trim($line)];
            }

            // A `#[Url]` attribute can sit on the line above, or two lines above
            // when `#[Validate]` sits between them.
            $above = ($i > 0 ? $lines[$i - 1] : '').($i > 1 ? $lines[$i - 2] : '');

            if (! $locked && str_contains($above, '#[Url]')
                && in_array($name, IDENTIFIER_NAMES, true)) {
                $out[] = [$file, $number, 'url-writable-identifier', trim($line)];
            }

            // `public $foo;` with no type. The client decides what arrives.
            if ($type === '' && preg_match('/^\s*public\s+\$/', $line) === 1) {
                $out[] = [$file, $number, 'untyped-public-property', trim($line)];
            }
        }

        // A LIFECYCLE HOOK IS NOT A MUTATOR.
        //
        // `updatedFoo()` must stay public, because Livewire calls it. The
        // `update` prefix matched every hook. A browser can call a hook
        // directly, so a person must review them. This rule is not the place.
        // The incorrect reports hid the one real finding. A person switches off
        // a check that reports incorrect findings.
        $isLifecycle = preg_match('/^\s*public\s+function\s+(updated|updating|mount|boot|booted|hydrate|dehydrate|rendering|rendered)/i', $line) === 1;

        // `#[Computed(cache: true)]` with no `key:`.
        //
        // Livewire keys that cache on the component name and the method name
        // only. See `generateCachedKey()` in BaseComputed. The key holds no
        // user, no tenant and no parameter, so the first request writes a value
        // that every later request reads, for one hour by default.
        if (str_contains($line, '#[Computed(') && str_contains($line, 'cache:')
            && preg_match('/cache:\s*true/', $line) === 1
            && ! str_contains($line, 'key:')) {
            $out[] = [$file, $number, 'computed-cache-without-key', trim($line)];
        }

        // A public method whose name says it changes a record.
        if (! $isLifecycle && preg_match('/^\s*public\s+function\s+(delete|destroy|remove|update|save|store|approve|reject|refund|publish|unpublish|archive|restore|assign|revoke|impersonate)\w*\s*\(/i', $line, $m) === 1) {
            $body = implode("\n", array_slice($lines, $i, 40));

            // AN APPLICATION GUARD IS ALSO AUTHORIZATION.
            //
            // Applications wrap the check. Examples are
            // `$this->ensureAccess()` and `$this->guard()`. A scanner that
            // knows the Laravel functions only reports each wrapped guard as a
            // finding. On one real application this produced 1 of 3 findings,
            // and that method was correctly guarded.
            if (! guarded($body, methodBodies($lines), 2)) {
                $out[] = [$file, $number, 'unauthorized-mutator', trim($line)];
            }
        }
    }

    return $out;
}

/** The calls that authorize: Laravel's, and a project's own guard named `ensure*` or `guard*`. */
const GUARD_PATTERN = '/\$this->authorize|Gate::|->can\(|->cannot\(|abort_unless|abort_if|::assert\(|policy\(|\$this->ensure\w*\(|\$this->guard\w*\(|::authorize\(/';

/**
 * Each method of the class, by name, with up to 40 lines of its body.
 *
 * @param  list<string>  $lines
 * @return array<string, string>
 */
function methodBodies(array $lines): array
{
    $bodies = [];
    foreach ($lines as $i => $line) {
        if (preg_match('/^\s*(?:public|protected|private)\s+(?:static\s+)?function\s+(\w+)\s*\(/', $line, $m) === 1) {
            $bodies[strtolower($m[1])] = implode("\n", array_slice($lines, $i, 40));
        }
    }

    return $bodies;
}

/**
 * Is this body authorized, itself or through a helper of the same class that it calls?
 *
 * A HELPER THAT AUTHORIZES IS AUTHORIZATION (2026-11-01). Components resolve and check in one private method, then
 * every public action calls it: `[$team, $user, $check] = $this->check();`, where `check()` holds `Gate::...->authorize`.
 * Reading only the action's own lines reported all 11 such actions on one real application as unguarded (11 of 11
 * findings were false). The scanner now follows `$this->name(` into the class's own methods, `$depth` levels deep.
 *
 * @param  array<string, string>  $bodies
 */
function guarded(string $body, array $bodies, int $depth): bool
{
    if (preg_match(GUARD_PATTERN, $body) === 1) {
        return true;
    }

    if ($depth <= 0 || preg_match_all('/\$this->(\w+)\s*\(/', $body, $calls) === 0) {
        return false;
    }

    foreach (array_unique(array_map('strtolower', $calls[1])) as $name) {
        if (isset($bodies[$name]) && guarded($bodies[$name], $bodies, $depth - 1)) {
            return true;
        }
    }

    return false;
}

/**
 * How many PHP files the last scanPath() call actually read.
 *
 * A scanner that finds nothing because it READ nothing must never print the
 * same thing as a scanner that found nothing because the code is clean. That
 * failure is silent, it looks like a clean bill of health, and it is how a
 * check stops being a check. MEASURED: `scan.php app` reported "0 finding(s)"
 * while reading zero files, because the conventional directories were resolved
 * under the given root as `app/app` and did not exist.
 */
$GLOBALS['scannedFileCount'] = 0;

function scanPath(string $root): array
{
    $all = [];
    $GLOBALS['scannedFileCount'] = 0;

    $conventional = [$root.'/app', $root.'/resources/views', $root.'/packages'];
    $dirs = array_values(array_filter($conventional, 'is_dir'));

    // Given a directory that is not an application root — `app`,
    // `app/Livewire`, a single package — scan it directly rather than
    // reporting a clean result for a tree nobody looked at.
    if ($dirs === [] && is_dir($root)) {
        $dirs = [$root];
    }

    foreach ($dirs as $dir) {
        if (! is_dir($dir)) {
            continue;
        }

        // SKIP `vendor` AND `node_modules` AT ANY DEPTH.
        //
        // `packages/*/vendor/livewire/livewire` holds Livewire's own test
        // fixtures, and those fixtures contain the exact shapes this scanner
        // looks for — on purpose, because they test them. MEASURED: the
        // untyped-property rule reported 49 findings on a real application and
        // most of them came from that directory. A person reads a report like
        // that one time.
        $filter = new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            static function (SplFileInfo $entry): bool {
                $name = $entry->getFilename();

                return ! $entry->isDir() || ! in_array($name, ['vendor', 'node_modules', '.git'], true);
            },
        );

        $it = new RecursiveIteratorIterator($filter);

        foreach ($it as $f) {
            if (! $f instanceof SplFileInfo || ! in_array($f->getExtension(), ['php'], true)) {
                continue;
            }

            $GLOBALS['scannedFileCount']++;
            $source = (string) file_get_contents($f->getPathname());
            $all = array_merge($all, findings(str_replace($root.'/', '', $f->getPathname()), $source));
        }
    }

    return $all;
}


$args = array_slice($argv, 1);

if (in_array('--self-test', $args, true)) {
    exit((function () { require_once __DIR__.'/scan_self_test.php'; return selfTest(); })());
}

$root = rtrim($args[0] ?? getcwd(), '/');

if (! is_dir($root)) {
    fwrite(STDERR, "Not a directory: {$root}\n");
    exit(2);
}

$found = scanPath($root);

foreach ($found as [$file, $line, $rule, $code]) {
    printf("%s:%d  [%s]\n      %s\n      %s\n\n", $file, $line, $rule, RULES[$rule], $code);
}

$scanned = $GLOBALS['scannedFileCount'];

// Read nothing? Say so, and fail. "0 findings" over an empty read is a clean
// bill of health nobody earned.
if ($scanned === 0) {
    fwrite(STDERR, "scan.php read NO php files under \"{$root}\".\n"
        ."This is not a clean result. Check the path.\n");

    exit(2);
}

printf("%d finding(s) in %d file(s)\n", count($found), $scanned);

exit(count($found) === 0 ? 0 : 1);
