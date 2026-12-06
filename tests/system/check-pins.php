<?php

declare(strict_types=1);

/**
 * Verify installed cluster packages match fixed Training-Datasmith index SHAs.
 *
 * Usage: php tests/system/check-pins.php
 * Exit 0 when every package is present at the expected reference; non-zero otherwise.
 */

$root = dirname(__DIR__, 2);
$installedFile = $root . '/vendor/composer/installed.php';

if (!is_file($installedFile)) {
    fwrite(STDERR, "Missing {$installedFile}; run composer install/update first.\n");
    exit(1);
}

/** @var array{versions?: array<string, array<string, mixed>>} $installed */
$installed = require $installedFile;
$versions = $installed['versions'] ?? [];

$expected = [
    'codeception/module-asserts' => 'f5a860690a3066d4bb38eca991b3540f68e88e68',
    'codeception/module-db' => '3e8721f402c6c02e1ffa3e6426a94094ecb887c3',
    'codeception/module-filesystem' => 'f6e35a7f434f9fa95e731da3deb73b59ec2bf2d9',
    'codeception/module-phpbrowser' => '4d15cc1b991194af971915c96995acd2ce3168ee',
    'codeception/module-webdriver' => '45b22929877d04998d18c3b82e4be79a477c30cb',
    'psr/http-client' => 'd251c92d20c7a883c2cc9c7f0e467d15c3c2a795',
    'psr/http-factory' => 'f9a0862677e7b1b9bd8dc2ed459f48c7e06ff277',
    'psr/http-message' => 'c941fca6736161fe07e79fa83d85217b39411cef',
    'symfony/polyfill-ctype' => '178d8180c34087830dbcdb5e67fa8b61d28016ac',
    'symfony/polyfill-mbstring' => '2cecae254e4ffc2c20ac379c5cd23d91c82109df',
];

$normalize = static function (string $sha): string {
    return strtolower($sha);
};

$failures = 0;
foreach ($expected as $package => $wantSha) {
    $wantSha = $normalize($wantSha);
    if (!isset($versions[$package])) {
        fwrite(STDERR, "Package not installed: {$package}\n");
        $failures++;
        continue;
    }
    $meta = $versions[$package];
    $reference = $meta['reference'] ?? '';
    if (!is_string($reference) || $reference === '') {
        fwrite(STDERR, "Package {$package} has no source reference in installed.php\n");
        $failures++;
        continue;
    }
    if ($normalize($reference) !== $wantSha) {
        fwrite(STDERR, "SHA mismatch for {$package}: expected {$wantSha}, got {$normalize($reference)}\n");
        $failures++;
        continue;
    }
    if ($package === 'codeception/module-webdriver') {
        $pretty = $meta['pretty_version'] ?? '';
        $aliases = $meta['aliases'] ?? [];
        $aliasOk = is_string($pretty) && str_contains($pretty, '4.0.5');
        if (!$aliasOk && is_array($aliases)) {
            foreach ($aliases as $alias) {
                if (is_string($alias) && str_contains($alias, '4.0.5')) {
                    $aliasOk = true;
                    break;
                }
            }
        }
        if (!$aliasOk) {
            fwrite(STDERR, "Package {$package} missing expected 4.0.5 alias (pretty_version={$pretty})\n");
            $failures++;
            continue;
        }
    }
    fwrite(STDOUT, "OK pin {$package} @ {$wantSha}\n");
}

$installedJsonFile = $root . '/vendor/composer/installed.json';
if (is_file($installedJsonFile)) {
    /** @var array<string, mixed> $installedJson */
    $installedJson = json_decode((string) file_get_contents($installedJsonFile), true, 512, JSON_THROW_ON_ERROR);
    $packages = $installedJson['packages'] ?? [];
    if (is_array($packages)) {
        foreach ($packages as $pkg) {
            if (!is_array($pkg) || ($pkg['name'] ?? '') !== 'codeception/module-webdriver') {
                continue;
            }
            $ref = $pkg['source']['reference'] ?? '';
            if (!is_string($ref) || $normalize($ref) !== $normalize($expected['codeception/module-webdriver'])) {
                fwrite(STDERR, "installed.json SHA mismatch for codeception/module-webdriver\n");
                $failures++;
            }
            break;
        }
    }
}

if ($failures > 0) {
    fwrite(STDERR, "Pin check failed ({$failures} problem(s)).\n");
    exit(1);
}

fwrite(STDOUT, "All cluster package pins match the index.\n");
exit(0);
