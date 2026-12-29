#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Physically vendors upstream ecosystem packages into extra/vendors/ with:
 * - Zero .git history, tests, docs, JS, Rust crates, or dev clutter
 * - Canonical package names (zero axiomasoft/* or axioma-studio/*)
 * - Deterministic SHA-256 tree digests recorded in extra/vendors/manifest.json
 * - Offline verification mode (--verify)
 *
 * Usage:
 *   php scripts/sync-vendors.php [--only=<repo>] [--ref=<repo>=<tag-or-sha>] [--source-dir=<dir>] [--verify]
 */
$root = dirname(__DIR__);
$manifestPath = $root.'/extra/vendors/manifest.json';

if (! is_file($manifestPath)) {
    fwrite(STDERR, "Missing manifest: {$manifestPath}\n");
    exit(1);
}

/** @var array<string, mixed> $manifest */
$manifest = json_decode((string) file_get_contents($manifestPath), true, flags: JSON_THROW_ON_ERROR);

$opts = getopt('', ['only:', 'ref:', 'source-dir:', 'verify']);
$verifyOnly = array_key_exists('verify', $opts);
$only = isset($opts['only']) && is_string($opts['only']) ? array_map('trim', explode(',', $opts['only'])) : null;
$sourceDir = isset($opts['source-dir']) && is_string($opts['source-dir']) ? rtrim($opts['source-dir'], '/') : null;

$refOverrides = [];

if (isset($opts['ref'])) {
    $rawRefs = is_array($opts['ref']) ? $opts['ref'] : [$opts['ref']];
    foreach ($rawRefs as $rawRef) {
        if (! is_string($rawRef) || ! str_contains($rawRef, '=')) {
            fwrite(STDERR, "Invalid --ref value (expected <repo>=<ref>): {$rawRef}\n");
            exit(1);
        }
        [$repoKey, $targetRef] = explode('=', $rawRef, 2);
        $refOverrides[trim($repoKey)] = trim($targetRef);
    }
}

/** @var array<string, string> $packageMap */
$packageMap = $manifest['rewrite']['packages'];
/** @var array<string, string> $pluginIdMap */
$pluginIdMap = $manifest['rewrite']['plugin_ids'];

// Sort longest keys first so prefix collisions never happen during replacement.
uksort($packageMap, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
uksort($pluginIdMap, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

/** @var array<string, array<string, mixed>> $vendors */
$vendors = $manifest['vendors'];

if ($verifyOnly) {
    exit(verifyVendors($root, $manifest, $packageMap, $pluginIdMap));
}

$tmpBase = sys_get_temp_dir().'/corex-vendor-sync-'.getmypid().'-'.bin2hex(random_bytes(4));
mkdir($tmpBase, 0700, true);

try {
    foreach ($manifest['vendors'] as $repo => &$spec) {
        if ($only !== null && ! in_array($repo, $only, true)) {
            continue;
        }

        $url = (string) $spec['url'];
        $targetRef = $refOverrides[$repo] ?? (string) $spec['commit'];
        $subdir = (string) $spec['subdir'];
        $expectedLicense = (string) $spec['license'];
        /** @var array<string, string> $packages */
        $packages = $spec['packages'];

        echo "==> Syncing {$repo} ({$targetRef}) from {$url}\n";

        $source = resolveSourceCheckout($repo, $url, $targetRef, $sourceDir, $tmpBase);
        $checkout = $source['path'];
        $resolvedSha = $source['sha'];
        $licenseFile = $checkout.'/LICENSE';

        if (! is_file($licenseFile)) {
            throw new RuntimeException("Missing LICENSE in {$repo} ({$resolvedSha})");
        }
        $licenseText = (string) file_get_contents($licenseFile);

        if ($expectedLicense === 'MIT' && ! str_contains($licenseText, 'MIT')) {
            throw new RuntimeException("Unexpected license in {$repo}: expected MIT");
        }

        $destBase = $root.'/extra/vendors/'.$repo;
        $staging = $tmpBase.'/stage-'.$repo;
        mkdir($staging, 0755, true);

        $digests = [];
        foreach ($packages as $dirName => $canonicalName) {
            $pkgSrc = $checkout.'/'.$subdir.'/'.$dirName;

            if (! is_dir($pkgSrc) || ! is_file($pkgSrc.'/composer.json')) {
                throw new RuntimeException("Missing package directory {$subdir}/{$dirName} in {$repo}");
            }

            $pkgDst = $staging.'/'.$subdir.'/'.$dirName;
            mkdir($pkgDst, 0755, true);

            copyPackageRuntime($pkgSrc, $pkgDst, $licenseFile);
            rewriteComposerManifest($pkgDst.'/composer.json', $canonicalName, (string) $spec['version'], $packageMap, $pluginIdMap);
            rewritePackageSourceFiles($pkgDst, $repo, $packageMap, $pluginIdMap);

            $digests[$canonicalName] = computeTreeDigest($pkgDst);
        }

        // Preserve root LICENSE for provenance.
        copy($licenseFile, $staging.'/LICENSE');

        if (is_dir($destBase)) {
            removeDir($destBase);
        }

        if (! is_dir(dirname($destBase))) {
            mkdir(dirname($destBase), 0755, true);
        }
        moveDir($staging, $destBase);

        ksort($digests);
        $spec['commit'] = $resolvedSha;
        $spec['digests'] = $digests;

        echo "    Synced {$repo}@".substr($resolvedSha, 0, 12).' ('.count($digests)." packages)\n";
    }
    unset($spec);

    file_put_contents(
        $manifestPath,
        json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n",
    );
    echo "==> Updated {$manifestPath}\n";
} finally {
    removeDir($tmpBase);
}

exit(verifyVendors($root, $manifest, $packageMap, $pluginIdMap));

/**
 * @param  array<string, mixed>  $manifest
 * @param  array<string, string>  $packageMap
 * @param  array<string, string>  $pluginIdMap
 */
function verifyVendors(string $root, array $manifest, array $packageMap, array $pluginIdMap): int
{
    $errors = [];
    /** @var array<string, array<string, mixed>> $vendors */
    $vendors = $manifest['vendors'];

    foreach ($vendors as $repo => $spec) {
        $subdir = (string) $spec['subdir'];
        /** @var array<string, string> $packages */
        $packages = $spec['packages'];
        /** @var array<string, string> $digests */
        $digests = $spec['digests'] ?? [];

        foreach ($packages as $dirName => $canonicalName) {
            $pkgDir = $root.'/extra/vendors/'.$repo.'/'.$subdir.'/'.$dirName;

            if (! is_dir($pkgDir)) {
                $errors[] = "Missing vendored package dir: {$pkgDir}";

                continue;
            }
            $manifestFile = $pkgDir.'/composer.json';

            if (! is_file($manifestFile)) {
                $errors[] = "Missing composer.json: {$manifestFile}";

                continue;
            }
            $rawComposer = (string) file_get_contents($manifestFile);

            if (preg_match('/axiomasoft\/|axioma-studio\//i', $rawComposer) === 1) {
                $errors[] = "Forbidden vendor prefix in {$manifestFile}";
            }
            $decoded = json_decode($rawComposer, true, flags: JSON_THROW_ON_ERROR);

            if (($decoded['name'] ?? null) !== $canonicalName) {
                $errors[] = "Package name mismatch in {$manifestFile}: expected {$canonicalName}, got ".json_encode($decoded['name'] ?? null);
            }

            // Check PHP files for remaining package ID or plugin ID literals (excluding https:// URLs).
            $srcDir = $pkgDir.'/src';

            if (is_dir($srcDir)) {
                $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcDir, FilesystemIterator::SKIP_DOTS));
                foreach ($it as $file) {
                    if (! $file instanceof SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
                        continue;
                    }
                    $lines = file($file->getPathname(), FILE_IGNORE_NEW_LINES) ?: [];
                    foreach ($lines as $idx => $line) {
                        $lineNo = $idx + 1;
                        $stripped = (string) preg_replace('#https?://[^\s\'"<>]+#', '', $line);

                        if (preg_match('/[\'"](?:axiomasoft|axioma-studio)[\/.][a-z0-9_.:-]+[\'"]/i', $stripped, $m) === 1) {
                            $errors[] = "Forbidden vendor ID literal {$m[0]} in {$file->getPathname()}:{$lineNo}";
                        }
                    }
                }
            }

            $expectedDigest = $digests[$canonicalName] ?? null;
            $actualDigest = computeTreeDigest($pkgDir);

            if ($expectedDigest !== $actualDigest) {
                $errors[] = "Digest mismatch for {$canonicalName} ({$repo}): expected {$expectedDigest}, got {$actualDigest}";
            }
        }
    }

    if ($errors !== []) {
        fwrite(STDERR, "Vendor verification FAILED:\n - ".implode("\n - ", $errors)."\n");

        return 1;
    }

    echo "OK: All vendored packages verified (SHA-256 match, zero axiomasoft/axioma-studio package names).\n";

    return 0;
}

/** @return array{path: string, sha: string} */
function resolveSourceCheckout(string $repo, string $url, string $ref, ?string $sourceDir, string $tmpBase): array
{
    if ($sourceDir !== null) {
        $local = $sourceDir.'/'.$repo;

        if (is_dir($local.'/.git')) {
            $check = runCmdOptional(['git', '-C', $local, 'rev-parse', '--verify', '--quiet', $ref.'^{commit}']);

            if ($check !== null && trim($check) !== '') {
                $sha = trim($check);
                $export = $tmpBase.'/src-'.$repo;
                mkdir($export, 0755, true);
                $tarPath = $tmpBase.'/'.$repo.'.tar';
                runCmd(['git', '-C', $local, 'archive', '--format=tar', '-o', $tarPath, $sha]);
                runCmd(['tar', '-xf', $tarPath, '-C', $export]);

                return ['path' => $export, 'sha' => $sha];
            }
        }
    }

    $clone = $tmpBase.'/clone-'.$repo;
    mkdir($clone, 0755, true);
    runCmd(['git', '-C', $clone, 'init', '-q']);
    runCmd(['git', '-C', $clone, 'remote', 'add', 'origin', $url]);
    runCmd(['git', '-C', $clone, 'fetch', '--depth=1', '--no-tags', 'origin', $ref]);
    runCmd(['git', '-C', $clone, 'checkout', '-q', 'FETCH_HEAD']);
    $sha = trim(runCmd(['git', '-C', $clone, 'rev-parse', 'HEAD']));

    return ['path' => $clone, 'sha' => $sha];
}

function copyPackageRuntime(string $src, string $dst, string $rootLicense): void
{
    $allowedFiles = ['composer.json', 'LICENSE', 'extension.neon'];
    $allowedDirs = ['src', 'config', 'database', 'resources', 'routes', 'stubs', 'bin', 'fixtures'];

    foreach ($allowedFiles as $file) {
        if (is_file($src.'/'.$file)) {
            copy($src.'/'.$file, $dst.'/'.$file);
        }
    }

    if (! is_file($dst.'/LICENSE')) {
        copy($rootLicense, $dst.'/LICENSE');
    }

    foreach ($allowedDirs as $dir) {
        $from = $src.'/'.$dir;

        if (! is_dir($from)) {
            continue;
        }
        $to = $dst.'/'.$dir;
        copyDir($from, $to);
    }
}

function copyDir(string $src, string $dst): void
{
    mkdir($dst, 0755, true);
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    );
    foreach ($it as $item) {
        if (! $item instanceof SplFileInfo) {
            continue;
        }
        $rel = substr($item->getPathname(), strlen($src) + 1);
        $target = $dst.'/'.$rel;

        if ($item->isLink()) {
            throw new RuntimeException("Refusing to copy symlink: {$item->getPathname()}");
        }

        if ($item->isDir()) {
            if (! is_dir($target)) {
                mkdir($target, 0755, true);
            }
        } else {
            copy($item->getPathname(), $target);
            // Preserve executable bit for scripts in bin/.
            $perms = $item->getPerms();

            if (($perms & 0111) !== 0) {
                chmod($target, 0755);
            } else {
                chmod($target, 0644);
            }
        }
    }
}

/**
 * @param  array<string, string>  $packageMap
 * @param  array<string, string>  $pluginIdMap
 */
function rewriteComposerManifest(
    string $path,
    string $canonicalName,
    string $version,
    array $packageMap,
    array $pluginIdMap,
): void {
    /** @var array<string, mixed> $data */
    $data = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    $data['name'] = $canonicalName;
    unset($data['repositories'], $data['scripts'], $data['require-dev']);

    // Strip any axioma-studio/axiomasoft legacy replace aliases.
    if (isset($data['replace']) && is_array($data['replace'])) {
        $newReplace = [];
        foreach ($data['replace'] as $k => $v) {
            $kStr = (string) $k;

            if (preg_match('/^(?:axiomasoft|axioma-studio)\//i', $kStr) === 1) {
                continue;
            }
            $newReplace[$kStr] = $v;
        }

        if ($newReplace === []) {
            unset($data['replace']);
        } else {
            $data['replace'] = $newReplace;
        }
    }

    foreach (['require', 'suggest', 'conflict', 'provide'] as $section) {
        if (! isset($data[$section]) || ! is_array($data[$section])) {
            continue;
        }
        $updated = [];
        foreach ($data[$section] as $pkg => $constraint) {
            $pkgStr = (string) $pkg;
            $newPkg = $packageMap[$pkgStr] ?? $pkgStr;

            if (is_string($constraint)) {
                $constraint = strtr($constraint, $packageMap);
            }
            $updated[$newPkg] = $constraint;
        }
        $data[$section] = $updated;
    }

    // Rewrite references inside composer description and extra metadata.
    if (isset($data['description']) && is_string($data['description'])) {
        $data['description'] = strtr($data['description'], $packageMap);
        $data['description'] = trim((string) preg_replace('/\s*Install axiomasoft\/\S+ for the full product\./i', '', $data['description']));
    }

    if (isset($data['extra']) && is_array($data['extra'])) {
        array_walk_recursive($data['extra'], static function (mixed &$value) use ($packageMap, $pluginIdMap): void {
            if (is_string($value)) {
                $value = strtr($value, $packageMap);
                $value = strtr($value, $pluginIdMap);
            }
        });
    }

    // Ensure canonical `<vendor>/core` packages declare their Packman error-prefix explicitly
    // so ProblemDefinitions does not infer `core` instead of e.g. `chatom`.
    if (str_ends_with($canonicalName, '/core') && ! isset($data['extra']['packman']['error-prefix'])) {
        $vendorPrefix = explode('/', $canonicalName, 2)[0];
        if (! isset($data['extra']) || ! is_array($data['extra'])) {
            $data['extra'] = [];
        }
        if (! isset($data['extra']['packman']) || ! is_array($data['extra']['packman'])) {
            $data['extra']['packman'] = [];
        }
        $data['extra']['packman']['error-prefix'] = $vendorPrefix;
    }

    // Keep version clean and consistent for self.version sibling resolution.
    $data['license'] = 'MIT';

    if (isset($data['extra']['branch-alias']['dev-main'])) {
        unset($data['extra']['branch-alias']);
    }

    // Strip optional suggestions pointing at non-vendored paid/companion packages.
    if (isset($data['suggest']) && is_array($data['suggest'])) {
        $cleanSuggest = [];
        foreach ($data['suggest'] as $sPkg => $sDesc) {
            if (preg_match('/^(?:axiomasoft|axioma-studio)\//i', (string) $sPkg) === 1) {
                continue;
            }
            $cleanSuggest[(string) $sPkg] = $sDesc;
        }

        if ($cleanSuggest === []) {
            unset($data['suggest']);
        } else {
            $data['suggest'] = $cleanSuggest;
        }
    }

    // Keep metadata clean without private upstream URLs or legacy org prefixes.
    unset($data['homepage'], $data['support']);
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    file_put_contents($path, $json."\n");
}

/**
 * @param  array<string, string>  $packageMap
 * @param  array<string, string>  $pluginIdMap
 */
function rewritePackageSourceFiles(string $pkgDir, string $repo, array $packageMap, array $pluginIdMap): void
{
    $scanDirs = ['src', 'config', 'resources', 'database', 'bin', 'stubs', 'fixtures'];
    foreach ($scanDirs as $sub) {
        $dir = $pkgDir.'/'.$sub;

        if (! is_dir($dir)) {
            continue;
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isFile()) {
                continue;
            }
            $ext = strtolower($file->getExtension());

            if (! in_array($ext, ['php', 'json', 'neon', 'yaml', 'yml', 'stub'], true) && $sub !== 'bin') {
                continue;
            }
            $content = (string) file_get_contents($file->getPathname());
            $original = $content;

            // Specific prefix-matching fixes so runtime discovery still works with canonical names.
            if ($repo === 'packman') {
                $content = str_replace(
                    "['axiomasoft/packman']",
                    "['packman/']",
                    $content,
                );
                $content = str_replace(
                    "\$contribution->owner === 'packman' ? 'axiomasoft/packman' : 'axiomasoft/'.\$contribution->owner",
                    "\$contribution->owner === 'packman' ? 'packman/core' : 'packman/'.\$contribution->owner",
                    $content,
                );
                $content = str_replace(
                    "self::kebab(\$vendorOverride ?? 'axiomasoft')",
                    "self::kebab(\$vendorOverride ?? 'packman')",
                    $content,
                );
                $content = str_replace(
                    "\$vendor === 'axiomasoft' ? 'Packman'",
                    "\$vendor === 'packman' ? 'Packman'",
                    $content,
                );
            } elseif ($repo === 'chatom') {
                $content = str_replace(
                    "\$package === 'axiomasoft/chatom' || str_starts_with(\$package, 'axiomasoft/chatom-')",
                    "str_starts_with(\$package, 'chatom/')",
                    $content,
                );
                $content = str_replace(
                    "\$name === 'axiomasoft/chatom' || str_starts_with(\$name, 'axiomasoft/chatom-')",
                    "str_starts_with(\$name, 'chatom/')",
                    $content,
                );
                $content = str_replace(
                    'composer require axiomasoft/chatom-<name>',
                    'composer require chatom/<name>',
                    $content,
                );
            }

            // Replace exact package IDs (including ':tenant' schema set suffixes) and plugin IDs.
            $content = strtr($content, $packageMap);
            $content = strtr($content, $pluginIdMap);

            // Replace any remaining generic axiomasoft/<name> token in non-URL contexts.
            $content = (string) preg_replace(
                '#(?<!github\.com/)axiomasoft/(?=[a-z0-9-]+)#i',
                '',
                $content,
            );
            $content = (string) preg_replace(
                '#(?<!github\.com/)axioma-studio/(?=[a-z0-9-]+)#i',
                '',
                $content,
            );

            if ($content !== $original) {
                file_put_contents($file->getPathname(), $content);
            }
        }
    }
}

function computeTreeDigest(string $dir): string
{
    $files = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if (! $file instanceof SplFileInfo || ! $file->isFile()) {
            continue;
        }
        $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1));
        $files[$rel] = hash_file('sha256', $file->getPathname());
    }
    ksort($files, SORT_STRING);

    return hash('sha256', json_encode($files, JSON_THROW_ON_ERROR));
}

function moveDir(string $src, string $dst): void
{
    if (@rename($src, $dst)) {
        return;
    }
    copyDir($src, $dst);
    removeDir($src);
}

function removeDir(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($it as $item) {
        if (! $item instanceof SplFileInfo) {
            continue;
        }

        if ($item->isDir() && ! $item->isLink()) {
            rmdir($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }
    rmdir($dir);
}

/** @param list<string> $cmd */
function runCmd(array $cmd): string
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = proc_open($cmd, $descriptors, $pipes);

    if (! is_resource($proc)) {
        throw new RuntimeException('Failed to execute: '.implode(' ', $cmd));
    }
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);

    if ($code !== 0) {
        throw new RuntimeException('Command failed ('.$code.'): '.implode(' ', $cmd)."\n{$err}");
    }

    return $out;
}

/** @param list<string> $cmd */
function runCmdOptional(array $cmd): ?string
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = proc_open($cmd, $descriptors, $pipes);

    if (! is_resource($proc)) {
        return null;
    }
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);

    return $code === 0 ? $out : null;
}
