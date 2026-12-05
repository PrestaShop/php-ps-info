<?php

// Load only the class, not the diagnostic page, network probes or authentication.
if (PHP_SAPI !== 'cli' || $argc < 2) {
    exit(2);
}
$source = file_get_contents($argv[1]);
$boundary = strpos($source, '$info = new PhpPsInfo');
if ($boundary === false || substr($source, 0, 5) !== '<?php') {
    throw new RuntimeException('Unexpected source boundary');
}
eval(substr($source, 5, $boundary - 5));
set_error_handler(function ($severity, $message, $file, $line) {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

class DirectoryProbe extends PhpPsInfo
{
    public function requirementsSnapshot()
    {
        return $this->requirements;
    }
}

function check($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function cleanFixture($path)
{
    foreach (scandir($path) as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }
        $child = $path . DIRECTORY_SEPARATOR . $name;
        if (is_dir($child)) {
            cleanFixture($child);
        } else {
            unlink($child);
        }
    }
    rmdir($path);
}

function versionClass($version)
{
    return '<?php namespace PrestaShop\\PrestaShop\\Core; final class Version { public const VERSION = '
        . var_export($version, true) . '; } exit("MUST_NOT_EXECUTE");';
}

function kernelClass($version)
{
    return '<?php class AppKernel extends MissingSymfonyKernel { const VERSION = '
        . var_export($version, true) . '; } exit("MUST_NOT_EXECUTE");';
}

$legacy = 'app/Resources/translations';
$modern = 'src/Core/Version.php';
$kernel = 'app/AppKernel.php';
$cases = [
    ['1.7 healthy', [$kernel => kernelClass('1.7.8.11')], true, true, false],
    ['1.7 missing legacy translations', [$kernel => kernelClass('1.7.8.11')], false, true, false],
    ['8.0 kernel literal', [$kernel => kernelClass('8.0.0')], false, true, true],
    ['8.0 prerelease', [$kernel => kernelClass('8.0.0-rc.1')], false, true, true],
    ['8.1 version class', [$modern => versionClass('8.1.0')], false, true, true],
    ['8.2 version class', [$modern => versionClass('8.2.9')], false, true, true],
    ['9.0 version class', [$modern => versionClass('9.0.0')], false, true, true],
    ['9.2 version class', [$modern => versionClass('9.2.1')], false, true, true],
    ['9.2 release candidate', [$modern => versionClass('9.2.0-rc.1')], false, true, true],
    ['9 root translations missing', [$modern => versionClass('9.2.1')], false, false, true],
    ['8 leftover legacy directory', [$kernel => kernelClass('8.0.5')], true, true, true],
    ['unknown before installation', [], false, true, false],
    ['empty directory before installation', [], false, false, false],
    ['invalid version', [$modern => versionClass('not-a-version')], false, true, false],
    ['future layout not assumed', [$modern => versionClass('10.0.0')], false, true, false],
    ['comment is not a declaration', [$modern => '<?php /* const VERSION = "9.2.1"; */'], false, true, false],
    ['string is not a declaration', [$modern => '<?php $x = \'const VERSION = "9.2.1";\';'], false, true, false],
    ['expression is not evaluated', [$modern => '<?php namespace PrestaShop\\PrestaShop\\Core; class Version { const VERSION = "9." . "2.1"; }'], false, true, false],
    ['referenced constant falls back', [$modern => '<?php namespace PrestaShop\\PrestaShop\\Core; class Version { const VERSION = Unknown::VERSION; }', $kernel => kernelClass('8.0.0')], false, true, true],
    ['modern authoritative over kernel', [$modern => versionClass('9.2.1'), $kernel => kernelClass('1.7.8.11')], false, true, true],
    ['comment and whitespace in declaration', [$modern => '<?php namespace PrestaShop\\PrestaShop\\Core; class Version { public const /* note */ VERSION /* note */ = "9.2.1" /* note */ ; }'], false, true, true],
    ['corrupt modern file falls back', [$modern => '<?php class Version {', $kernel => kernelClass('1.7.8.11')], false, true, false],
    ['directory is not version file', [$modern => null], false, true, false],
    ['unrelated class before AppKernel', [$kernel => '<?php class Dependency { const VERSION = "9.2.1"; } class AppKernel { const VERSION = "1.7.8.11"; }'], false, true, false],
    ['global constant before AppKernel', [$kernel => '<?php const VERSION = "9.2.1"; class AppKernel { const VERSION = "1.7.8.11"; }'], false, true, false],
    ['wrong namespace is not core Version', [$modern => '<?php namespace Other; class Version { const VERSION = "9.2.1"; }'], false, true, false],
    ['unterminated expected class', [$modern => '<?php namespace PrestaShop\\PrestaShop\\Core; class Version { const VERSION = "9.2.1";'], false, true, false],
    ['bracketed namespace falls back', [$modern => '<?php namespace PrestaShop\\PrestaShop\\Core { class Version { const VERSION = "9.2.1"; } }'], false, true, false],
    ['interpolated string in kernel method', [$kernel => '<?php class AppKernel { const VERSION = "8.0.0"; function f($x) { return "{$x}"; } }'], false, true, true],
];
if (isset($argv[3])) {
    foreach ([
        ['ps178-AppKernel.php', $kernel, false],
        ['ps800-AppKernel.php', $kernel, true],
        ['ps810-Version.php', $modern, true],
        ['ps820-Version.php', $modern, true],
        ['ps900-Version.php', $modern, true],
    ] as $official) {
        $path = $argv[3] . '/' . $official[0];
        check(is_file($path), 'Missing official source fixture');
        $cases[] = ['official source ' . $official[0], [$official[1] => file_get_contents($path)], false, true, $official[2]];
    }
}
$before = getcwd();
$root = tempnam(sys_get_temp_dir(), 'phppsinfo-');
check($root !== false, 'Cannot reserve fixture directory');
unlink($root);
mkdir($root, 0700);
$results = [];
$baseline = isset($argv[2]) && $argv[2] === '--baseline';
$mismatches = 0;
try {
    foreach ($cases as $index => $case) {
        list($name, $files, $legacyPresent, $rootPresent, $skipLegacy) = $case;
        $skipLegacy = $skipLegacy && function_exists('token_get_all');
        $fixture = $root . DIRECTORY_SEPARATOR . $index;
        mkdir($fixture, 0700);
        $probe = new DirectoryProbe();
        $requirements = $probe->requirementsSnapshot();
        foreach ($requirements['directories'] as $directory) {
            if (($directory === $legacy && !$legacyPresent) || ($directory === 'translations' && !$rootPresent)) {
                continue;
            }
            mkdir($fixture . '/' . $directory, 0700, true);
        }
        foreach ($files as $path => $content) {
            $parent = dirname($fixture . '/' . $path);
            if (!is_dir($parent)) {
                mkdir($parent, 0700, true);
            }
            if ($content === null) {
                mkdir($fixture . '/' . $path, 0700);
            } else {
                file_put_contents($fixture . '/' . $path, $content);
            }
        }
        chdir($fixture);
        $expected = [];
        foreach ($requirements['directories'] as $key => $directory) {
            if ($key === 'translations_sf2' && $skipLegacy) {
                continue;
            }
            $path = $fixture . '/' . $directory;
            $expected[$directory] = file_exists($path) ? [is_writable($path)] : [null];
        }
        $actual = $probe->getDirectories();
        $matches = $actual === $expected;
        $mismatches += $matches ? 0 : 1;
        if (!$baseline) {
            check($matches, 'Wrong directory checks: ' . $name);
            check($probe->requirementsSnapshot() === $requirements, 'Mutated shared requirements: ' . $name);
            check($probe->getDirectories() === $actual, 'Non-idempotent inspection: ' . $name);
            check(array_key_exists('translations', $actual), 'Lost root translations check: ' . $name);
        }
        $results[] = ['name' => $name, 'matches_expected' => $matches, 'legacy_check' => array_key_exists($legacy, $actual)];
        chdir($before);
    }
} finally {
    chdir($before);
    cleanFixture($root);
}
if ($baseline) {
    check($mismatches > 0, 'Baseline did not reproduce the bug');
}
echo json_encode(['php' => PHP_VERSION, 'mode' => $baseline ? 'baseline-reproduction' : 'candidate',
    'fixtures' => count($cases), 'mismatches' => $mismatches, 'results' => $results], JSON_PRETTY_PRINT) . PHP_EOL;
