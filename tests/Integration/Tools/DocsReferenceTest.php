<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Tools;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Tests\Support\TemporaryDirectory;
use SightPress\Core\Tools\DocsReference\Html;
use SightPress\Core\Tools\DocsReference\ReferenceException;

/**
 * The docs reference generator (H-5.1, `tools/docs-reference.php`): it writes every table from the code, its checks
 * pass on core as it is (so a new environment variable or tenant setting that isn't listed fails here first), every
 * table is accessible, and --check fails when a table drifts from the code.
 */
#[CoversNothing]
final class DocsReferenceTest extends TestCase
{
    private const array TABLES = [
        'commands.md', 'tenant-config.md', 'environment.md', 'permissions.md', 'blocks.md', 'block-looks.md',
        'theme-tokens.md', 'events.md', 'audit-actions.md',
    ];

    private static TemporaryDirectory $directory;

    /** @var array{int, string} */
    private static array $written;

    public static function setUpBeforeClass(): void
    {
        self::$directory = new TemporaryDirectory();
        self::$written = self::generate(self::$directory->path);
    }

    public static function tearDownAfterClass(): void
    {
        self::$directory->remove();
    }

    public function testWritesEveryTableFromTheCode(): void
    {
        self::assertSame(0, self::$written[0], self::$written[1]);
        foreach (self::TABLES as $table) {
            self::assertFileExists(self::$directory->path . '/' . $table);
        }
        self::assertStringContainsString('<code>site:create</code>', self::table('commands.md'));
        self::assertStringContainsString('<code>cache.ttl</code>', self::table('tenant-config.md'));
        self::assertStringContainsString('<code>APP_SECRET</code>', self::table('environment.md'));
        self::assertStringContainsString('<code>privacy.manage</code>', self::table('permissions.md'));
        self::assertStringContainsString('<code>sign_language_video</code>', self::table('blocks.md'));
        self::assertStringContainsString('<code>--color-chart-grid</code>', self::table('theme-tokens.md'));
        self::assertStringContainsString('<code>PageTransitioned</code>', self::table('events.md'));
        self::assertStringContainsString('<code>page.publish</code>', self::table('audit-actions.md'));
    }

    public function testEveryTableHasACaptionHeadersAndNoEmptyCell(): void
    {
        foreach (self::TABLES as $file) {
            $html = self::table($file);
            $tables = substr_count($html, '<table>');
            self::assertGreaterThan(0, $tables, $file);
            self::assertSame($tables, substr_count($html, '<caption>'), $file);
            self::assertSame($tables, substr_count($html, '<thead>'), $file);
            self::assertDoesNotMatchRegularExpression('#<t[dh][^>]*></t[dh]>#', $html, $file);
        }
    }

    public function testCheckFailsWhenATableIsOutOfDate(): void
    {
        $copy = new TemporaryDirectory();
        try {
            foreach (self::TABLES as $table) {
                $copy->write($table, self::table($table));
            }
            [$status, $output] = self::generate($copy->path, '--check');
            self::assertSame(0, $status, $output);
            self::assertStringContainsString('up to date', $output);

            $copy->write('commands.md', str_replace('<code>site:create</code>', '<code>site:make</code>', self::table('commands.md')));
            $copy->write('old.md', 'A table that is no longer generated.');
            [$status, $output] = self::generate($copy->path, '--check');
            self::assertSame(1, $status);
            self::assertStringContainsString('commands.md, old.md (no longer generated)', $output);
            self::assertStringContainsString('site:make', (string) file_get_contents($copy->path . '/commands.md'), '--check changes nothing');
        } finally {
            $copy->remove();
        }
    }

    public function testATableRowMustFillEveryCell(): void
    {
        $this->expectException(ReferenceException::class);
        $this->expectExceptionMessage('The table "Things" has an empty cell in the column "What".');

        Html::table('Things', ['Name', 'What'], [['<code>a</code>', ' ']]);
    }

    public function testCodeSpansBecomeCodeAndTheRestIsEscaped(): void
    {
        self::assertSame('Use <code>&lt;slug&gt;</code> &amp; more', Html::text('Use `<slug>` & more'));
        self::assertSame('<code>a</code>', Html::items(['<code>a</code>']));
        self::assertSame('<ul><li>a</li><li>b</li></ul>', Html::items(['a', 'b']));
    }

    public function testUsageErrors(): void
    {
        self::assertSame(2, self::generate()[0]);
        self::assertSame(2, self::generate(self::$directory->path, '--skeleton=/does/not/exist')[0]);
    }

    private static function table(string $file): string
    {
        return (string) file_get_contents(self::$directory->path . '/' . $file);
    }

    /**
     * @return array{int, string} exit code and everything printed
     */
    private static function generate(string ...$arguments): array
    {
        $command = [PHP_BINARY, dirname(__DIR__, 3) . '/tools/docs-reference.php', ...array_values($arguments)];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);

        return [proc_close($process), $output];
    }
}
