<?php

/**
 * Writes the reference tables of the documentation from the code (H-5.1), so the docs can't drift from it: the
 * commands, `config/tenant.php` keys, environment variables, permissions, block types and looks, theme tokens,
 * events and audit actions. A dev-only tool, not a command: its output is not a promise.
 *
 * Usage: php tools/docs-reference.php <output folder> [--skeleton=<skeleton checkout>] [--check]
 *
 * The docs repository keeps the tables in `includes/reference/` and its CI runs this against core with --check,
 * which changes nothing and fails (exit code 1) when a table is out of date. With --skeleton the Docker variables of
 * the skeleton's `.env.example` are listed too. Exit code 2 is a usage error.
 */

declare(strict_types=1);

use Composer\InstalledVersions;
use SightPress\Core\Tools\DocsReference\AuditActions;
use SightPress\Core\Tools\DocsReference\Blocks;
use SightPress\Core\Tools\DocsReference\Commands;
use SightPress\Core\Tools\DocsReference\EnvironmentVariables;
use SightPress\Core\Tools\DocsReference\Events;
use SightPress\Core\Tools\DocsReference\Permissions;
use SightPress\Core\Tools\DocsReference\ReferenceException;
use SightPress\Core\Tools\DocsReference\TenantSettings;
use SightPress\Core\Tools\DocsReference\ThemeTokens;
use SightPress\Core\Tools\DocsReference\Workspace;

require dirname(__DIR__) . '/vendor/autoload.php';

$given = is_array($_SERVER['argv'] ?? null) ? array_values(array_filter($_SERVER['argv'], is_string(...))) : [];
$check = in_array('--check', $given, true);
$skeleton = null;
$arguments = [];
foreach (array_slice($given, 1) as $argument) {
    if (str_starts_with($argument, '--skeleton=')) {
        $skeleton = rtrim(substr($argument, strlen('--skeleton=')), '/');
    } elseif ($argument !== '--check') {
        $arguments[] = $argument;
    }
}
$output = $arguments[0] ?? null;
if ($output === null || count($arguments) > 1 || ($skeleton !== null && !is_dir($skeleton))) {
    fwrite(STDERR, "Usage: php tools/docs-reference.php <output folder> [--skeleton=<skeleton checkout>] [--check]\n");
    exit(2);
}

$root = dirname(__DIR__);
$installed = static fn (string $package): string => (string) realpath(InstalledVersions::getInstallPath($package) ?? '');
$moduleInterface = $installed('sightpress/module-interface');
$defaultTheme = $installed('sightpress/theme-default');
$header = "<!-- Generated from the code by core's tools/docs-reference.php: don't edit by hand. -->\n\n";

$workspace = Workspace::create();
try {
    $blocks = new Blocks($workspace);
    $tables = [
        'commands.md' => new Commands($workspace)->markdown(),
        'tenant-config.md' => new TenantSettings($root)->markdown(),
        'environment.md' => new EnvironmentVariables($root, $skeleton)->markdown(),
        'permissions.md' => new Permissions($workspace)->markdown(),
        'blocks.md' => $blocks->types(),
        'block-looks.md' => $blocks->looks(),
        'theme-tokens.md' => new ThemeTokens($defaultTheme)->markdown(),
        'events.md' => new Events($moduleInterface)->markdown(),
        'audit-actions.md' => new AuditActions($root)->markdown(),
    ];
} catch (ReferenceException $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(1);
} finally {
    $workspace->remove();
}

$stale = [];
foreach ($tables as $file => $markdown) {
    $path = $output . '/' . $file;
    $markdown = $header . rtrim($markdown) . "\n";
    if (!is_file($path) || file_get_contents($path) !== $markdown) {
        $stale[] = $file;
        if (!$check) {
            @mkdir($output, 0o777, true);
            file_put_contents($path, $markdown);
        }
    }
}
$existing = glob($output . '/*.md');
foreach ($existing === false ? [] : $existing as $path) {
    if (!isset($tables[basename($path)])) {
        $stale[] = basename($path) . ' (no longer generated)';
    }
}

if ($check) {
    if ($stale === []) {
        echo "The reference tables are up to date.\n";
        exit(0);
    }
    fwrite(STDERR, sprintf(
        "The reference tables are out of date: %s. Run php tools/docs-reference.php <docs>/includes/reference in core and commit the result.\n",
        implode(', ', $stale),
    ));
    exit(1);
}

echo $stale === [] ? "The reference tables are up to date.\n" : sprintf("Wrote %s.\n", implode(', ', $stale));
