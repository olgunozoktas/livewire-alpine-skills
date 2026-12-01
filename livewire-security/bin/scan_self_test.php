<?php

// scan.php --self-test: split on 2026-11-02 (a code file holds at most 400 lines).

function selfTest(): int
{
    // EVERY RULE MUST FIRE, AND MUST NOT OVER-FIRE. A checker calibrated in one
    // direction only is the thing this skill warns about.
    // THESE FIXTURES USE SEVERAL LINES ON PURPOSE.
    //
    // The first fixtures used one line each. Every rule then reported
    // "expected to fire". The property and method patterns match the start of a
    // line. A single-line fixture puts the declaration in the middle of a line
    // that starts with `<?php class`.
    //
    // The self-test found this before any person trusted the scanner. This is
    // the reason to write a self-test.
    $component = static fn (string $body): string => "<?php\n\nclass A extends Component\n{\n".$body."\n}\n";
    $plain = static fn (string $body): string => "<?php\n\nclass A\n{\n".$body."\n}\n";

    $cases = [
        ['model-on-public-property', true, $component('    public Model $user;')],
        ['model-on-public-property', true, $component('    public Collection $rows;')],
        ['model-on-public-property', false, $component('    public string $name = \'\';')],
        ['identity-named-public-property', true, $component('    public string $payerEmail = \'\';')],
        ['identity-named-public-property', false, $component('    public string $title = \'\';')],
        ['public-page-props', true, $component('    public array $pageProps = [];')],
        ['public-page-props', false, $component('    private array $pageProps = [];')],
        ['unauthorized-mutator', true, $component("    public function deletePost(\$id)\n    {\n        Post::find(\$id)->delete();\n    }")],
        ['unauthorized-mutator', false, $component("    public function deletePost(\$id)\n    {\n        \$p = Post::findOrFail(\$id);\n        \$this->authorize('delete', \$p);\n        \$p->delete();\n    }")],
        // A lifecycle hook is not a mutator by name, however it is spelled.
        ['unauthorized-mutator', false, $component("    public function updatedTarget(): void\n    {\n        \$this->quote();\n    }")],
        // A project's own guard helper counts as authorization.
        ['unauthorized-mutator', false, $component("    public function deleteMessage(int \$id): void\n    {\n        \$this->ensureAccess();\n        Message::findOrFail(\$id)->delete();\n    }")],
        // A private helper that authorizes counts, one and two calls deep (2026-11-01).
        ['unauthorized-mutator', false, $component("    public function revoke(): void\n    {\n        [\$team, \$check] = \$this->check();\n        \$check->revoke();\n    }\n\n    private function check(): array\n    {\n        Gate::forUser(auth()->user())->authorize('send', \$this->team);\n        return [];\n    }")],
        ['unauthorized-mutator', false, $component("    public function saveStyle(): void\n    {\n        \$this->persist();\n    }\n\n    private function persist(): void\n    {\n        \$project = \$this->resolveProject();\n        \$project->save();\n    }\n\n    private function resolveProject(): Project\n    {\n        abort_unless(\$this->team->owns(\$this->projectId), 404);\n        return Project::find(\$this->projectId);\n    }")],
        // A helper that does NOT authorize still leaves the action reported.
        ['unauthorized-mutator', true, $component("    public function deletePost(\$id)\n    {\n        \$post = \$this->find(\$id);\n        \$post->delete();\n    }\n\n    private function find(\$id): Post\n    {\n        return Post::findOrFail(\$id);\n    }")],
        // A cached computed property with no key is shared by every user.
        ['computed-cache-without-key', true, $component("    #[Computed(cache: true)]\n    public function invoices() { return auth()->user()->invoices; }")],
        // An explicit key is the fix, so it must stay silent.
        ['computed-cache-without-key', false, $component("    #[Computed(cache: true, key: 'invoices.'.auth()->id())]\n    public function invoices() { return auth()->user()->invoices; }")],
        // A plain computed property is not cached across requests.
        ['computed-cache-without-key', false, $component("    #[Computed]\n    public function invoices() { return auth()->user()->invoices; }")],
        // `persist` is keyed on the component instance, so it must stay silent.
        ['computed-cache-without-key', false, $component("    #[Computed(persist: true)]\n    public function invoices() { return auth()->user()->invoices; }")],
        // A #[Url] identifier lets any link choose the record.
        ['url-writable-identifier', true, $component("    #[Url]\n    public string \$postId = '';")],
        // A #[Url] filter is a correct feature and must stay silent.
        ['url-writable-identifier', false, $component("    #[Url]\n    public string \$tab = 'overview';")],
        // A locked identifier is the fix, so it must stay silent.
        ['url-writable-identifier', false, $component("    #[Url]\n    #[Locked]\n    public string \$postId = '';")],
        // An untyped public property accepts whatever the client sends.
        ['untyped-public-property', true, $component('    public $filters;')],
        ['untyped-public-property', false, $component('    public array $filters = [];')],
        // Not a Livewire component at all: silent.
        ['model-on-public-property', false, $plain('    public Model $user;')],
        ['unauthorized-mutator', false, $plain("    public function deletePost(\$id)\n    {\n        Post::find(\$id)->delete();\n    }")],
    ];

    $failed = 0;

    foreach ($cases as [$rule, $shouldFire, $source]) {
        $fired = false;

        foreach (findings('test.php', $source) as $f) {
            if ($f[2] === $rule) {
                $fired = true;
            }
        }

        if ($fired !== $shouldFire) {
            $failed++;
            printf("  FAIL  %-32s expected %s\n", $rule, $shouldFire ? 'to fire' : 'to stay silent');
        }
    }

    // The WALK, not the rules. A scanner that reads no files must not report
    // the same thing as a scanner that read everything and found nothing.
    //
    // This regression is why the check exists: scanPath() resolved its
    // conventional directories UNDER the given root, so `scan.php app` looked
    // for `app/app` and `app/resources/views`, found neither, read zero files,
    // and printed "0 finding(s)". It reported a clean bill of health for a tree
    // it never opened, and it did so with exit code 0.
    $walkCases = 0;
    $emptyDir = sys_get_temp_dir().'/lw-scan-selftest-'.getmypid();
    @mkdir($emptyDir, 0755, true);

    scanPath($emptyDir);
    $walkCases++;

    if ($GLOBALS['scannedFileCount'] !== 0) {
        $failed++;
        printf("  FAIL  %-32s expected to read 0 files\n", 'walk/empty-dir');
    }

    // And it must READ a plain directory of PHP that is not an app root.
    file_put_contents($emptyDir.'/Thing.php', "<?php class Thing { public \$email = ''; }");
    scanPath($emptyDir);
    $walkCases++;

    if ($GLOBALS['scannedFileCount'] !== 1) {
        $failed++;
        printf("  FAIL  %-32s expected to read 1 file, read %d\n",
            'walk/plain-dir', $GLOBALS['scannedFileCount']);
    }

    @unlink($emptyDir.'/Thing.php');
    @rmdir($emptyDir);

    $total = count($cases) + $walkCases;

    printf("livewire-security scan.php self-test — %d/%d checks passed\n", $total - $failed, $total);

    return $failed === 0 ? 0 : 1;
}
