<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Integration\Security;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use SightPress\Core\Auth\PasswordHasher;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Media\Contract\MediaKind;
use SightPress\Core\Media\Entity\Media;
use SightPress\Core\Media\MediaFormat;
use SightPress\Core\Media\MediaRepository;
use SightPress\Core\Page\Admin\Document\BlockDocument;
use SightPress\Core\Page\Admin\Document\DocumentView;
use SightPress\Core\Page\Admin\Document\PageEditors;
use SightPress\Core\Page\PageContent;
use SightPress\Core\Page\PageEditor;
use SightPress\Core\Page\PageRepository;
use SightPress\Core\Rbac\Contract\PageState;
use SightPress\Core\Rbac\RoleName;
use SightPress\Core\Rbac\RoleRepository;
use SightPress\Core\Tests\Support\Browser;
use SightPress\Core\Tests\Support\Canary;
use SightPress\Core\Tests\Support\KernelSite;
use SightPress\Core\User\Entity\User;
use SightPress\Core\User\UserRepository;

/**
 * H-1.5: hostile documents through the HTML, Markdown and text page editors (ADR-0095), saved the way an editor
 * saves them (with the confirmation when one is asked for): every payload in the text, a forged or repeated ref,
 * fields written into a locked block, a raw media address or another site's media id for a picture, deep nesting,
 * a document over the length cap, a huge table and input that is slow to parse for a careless parser. The answer is
 * a save or a plain refusal (never a 500) within a time bound; a locked block keeps its data; a picture only ever
 * uses a file of this site's library; and the page, its Markdown and every editor show the result escaped.
 */
#[CoversNothing]
final class HostileDocumentsTest extends TestCase
{
    private const string PASSWORD = 'Correct horse battery staple 7!';

    /** The most seconds one save may take, whatever was typed. */
    private const int SECONDS = 20;

    private const array LOCKED = ['type' => 'gone.type', 'version' => 3, 'data' => ['anything' => ['kept' => true]]];

    private static ?KernelSite $site = null;

    private static int $picture = 0;

    private static int $page = 0;

    private static int $sessions = 0;

    public static function setUpBeforeClass(): void
    {
        self::$site = new KernelSite('hostile_documents');
        $container = self::container();
        $now = new DateTimeImmutable();
        $picture = new Media(bin2hex(random_bytes(16)), hash('sha256', 'picture'), new MediaFormat('image/jpeg', MediaKind::Image, 'jpg', 'JPEG'), 'picture.jpg', 'picture.jpg', 100, 800, 600, [], null, $now);
        $picture->publish($now);
        Services::get($container, MediaRepository::class)->save($picture);
        self::$picture = (int) $picture->id();
        $user = new User('editor@example.org', 'Eda', 'Editor', 'Europe/London', $now);
        $user->setPasswordHash(new PasswordHasher(['memory_cost' => 8, 'time_cost' => 1, 'threads' => 1])->hash(self::PASSWORD), $now);
        Services::get($container, UserRepository::class)->save($user);
        $roles = Services::get($container, RoleRepository::class);
        $roles->assign((int) $user->id(), $roles->findRole(RoleName::ADMIN) ?? throw new \LogicException('admin'));
        $editor = Services::get($container, PageEditor::class);
        $editor->create('en-GB', new PageContent('Home', 'home'))->changeState(PageState::Published, $now);
        $page = $editor->create('en-GB', new PageContent('Document', 'document'));
        $page->changeState(PageState::Published, $now);
        Services::get($container, PageRepository::class)->flush();
        self::$page = (int) $page->id();
    }

    protected function setUp(): void
    {
        self::$site?->forgetRateLimits();
    }

    public static function tearDownAfterClass(): void
    {
        self::$site?->remove();
        self::$site = null;
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function documents(): iterable
    {
        foreach (['html', 'markdown', 'text'] as $editor) {
            foreach (['payloads in the text', 'malformed text', 'forged ref', 'repeated ref', 'fields in a locked block', 'raw media address', 'media path traversal', 'another site\'s media id', 'deep nesting of blocks', 'deep nesting in text', 'over the length cap', 'huge table', 'slow to parse'] as $case) {
                yield $editor . ': ' . $case => [$editor, $case];
            }
        }
    }

    #[DataProvider('documents')]
    public function testAHostileDocumentIsSavedSafelyOrRefused(string $editor, string $case): void
    {
        $this->reset();
        $browser = $this->signedIn();
        $path = '/admin/pages/' . self::$page . '/as/' . $editor;
        $opened = $browser->request('GET', $path);
        self::assertSame(200, $opened->getStatusCode());
        $written = self::textarea((string) $opened->getBody());
        self::assertStringContainsString('Hello world', $written);

        $text = self::hostile($editor, $case, $written);
        $start = hrtime(true);
        $response = $this->save($browser, $path, $text);
        $seconds = (hrtime(true) - $start) / 1e9;

        self::assertLessThan(self::SECONDS, $seconds, 'seconds to read and save the document');
        self::assertContains($response->getStatusCode(), [303, 409, 422], (string) $response->getStatusCode());
        Canary::assertSafeHeaders($response);
        Canary::assertSafeHtml((string) $response->getBody(), 'the answer to the save');
        if ($case === 'over the length cap') {
            self::assertSame(422, $response->getStatusCode(), 'nothing over the cap is read');
        }

        $blocks = $this->stored();
        self::assertLessThanOrEqual(PageContent::MAX_BLOCKS, count($blocks));
        // Compared by value: a JSON column (MySQL) may give the keys back in another order.
        self::assertContainsEquals(self::LOCKED, $blocks, 'the locked block keeps its data');
        foreach (self::media($blocks) as $id) {
            self::assertSame(self::$picture, $id, 'only a file of this site\'s library');
        }
        $visitor = new Browser(self::site()->kernel, 'https://example.org', '198.51.100.' . self::$sessions);
        $public = $visitor->request('GET', '/document');
        self::assertSame(200, $public->getStatusCode());
        Canary::assertSafeHtml((string) $public->getBody(), '/document');
        Canary::assertSafeMarkdown((string) $visitor->request('GET', '/document.md')->getBody(), '/document.md');
        // The block editor last: the page editor opens the editor last used, unless asked for the block editor.
        foreach (['/admin/pages/' . self::$page . '/as/html', '/admin/pages/' . self::$page . '/as/markdown', '/admin/pages/' . self::$page . '/as/text', '/admin/pages/' . self::$page . '?editor=' . PageEditors::BLOCKS] as $screen) {
            $answer = $browser->request('GET', $screen);
            self::assertSame(200, $answer->getStatusCode(), $screen);
            Canary::assertSafeHtml((string) $answer->getBody(), $screen);
        }
    }

    private static function hostile(string $editor, string $case, string $written): string
    {
        $media = ['html' => '~(<sp-field name="media">)\d+(</sp-field>)~', 'markdown' => '~^(media: )\d+()$~m', 'text' => '~^(Image: )\d+()$~m'][$editor];
        $lockedStart = ['html' => '<sp-block ref="b3" type="gone.type">', 'markdown' => '::: block gone.type b3', 'text' => '[Block 3: gone.type]'][$editor];
        $lockedField = ['html' => '<sp-field name="anything">spcanary</sp-field><sp-field name="media">999</sp-field>', 'markdown' => "anything: spcanary\nmedia: 999", 'text' => "Anything: spcanary\nMedia: 999"][$editor];
        $deepText = [
            'html' => str_repeat('<div><blockquote><ul><li>', 3_000) . 'deep' . str_repeat('</li></ul></blockquote></div>', 3_000),
            'markdown' => str_repeat('> ', 5_000) . 'deep' . "\n\n" . implode("\n", array_map(static fn (int $level): string => str_repeat('  ', $level) . '- level', range(0, 2_000))),
            'text' => implode("\n", array_map(static fn (int $level): string => str_repeat('  ', $level) . '- level', range(0, 2_000))),
        ][$editor];

        return match ($case) {
            'payloads in the text' => str_replace('Hello world', implode("\n\n", Canary::payloads()), $written),
            'malformed text' => str_replace('Hello world', implode("\n\n", Canary::malformed()), $written),
            'forged ref' => (string) preg_replace('/\bb1\b/', 'b999', $written),
            'repeated ref' => (string) preg_replace('/\bb2\b/', 'b1', $written),
            'fields in a locked block' => str_replace($lockedStart, $lockedStart . "\n" . $lockedField, $written),
            'raw media address' => (string) preg_replace($media, '${1}https://evil.example/spcanary.jpg${2}', $written),
            'media path traversal' => (string) preg_replace($media, '${1}../../../etc/passwd${2}', $written),
            'another site\'s media id' => (string) preg_replace($media, '${1}999${2}', $written),
            'deep nesting of blocks' => $written . "\n\n" . self::nestedColumns($editor, 200),
            'deep nesting in text' => str_replace('Hello world', $deepText, $written),
            'over the length cap' => str_replace('Hello world', str_repeat('spcanary ', intdiv(BlockDocument::MAX_LENGTH, 9) + 10), $written),
            'huge table' => $written . "\n\n" . self::table($editor, 2_000, 300),
            'slow to parse' => str_replace('Hello world', implode("\n\n", [
                str_repeat('[', 50_000), str_repeat('*a', 50_000), str_repeat('<a', 30_000), str_repeat('`', 50_000),
                str_repeat('![[', 20_000), str_repeat('_*', 50_000), str_repeat('&#', 50_000), str_repeat('<!--', 20_000),
                str_repeat('| a ', 20_000), str_repeat('{{ ', 20_000),
            ]), $written),
            default => throw new \LogicException('No such case: ' . $case),
        };
    }

    private static function nestedColumns(string $editor, int $depth): string
    {
        return match ($editor) {
            'html' => str_repeat('<sp-block type="columns"><sp-place name="columns.1">', $depth) . '<sp-block type="rich_text"><p>spcanary</p></sp-block>' . str_repeat('</sp-place></sp-block>', $depth),
            'markdown' => implode("\n", [
                ...array_map(static fn (int $level): string => str_repeat(':', 3 + $depth - $level) . " block columns\n@ columns.1", range(0, $depth - 1)),
                "::: block rich_text\nspcanary\n:::",
                ...array_map(static fn (int $level): string => str_repeat(':', 4 + $level), range(0, $depth - 1)),
            ]),
            default => str_repeat("[Block: Columns]\n[Column 1]\n", $depth) . "spcanary\n" . str_repeat("[End of block]\n", $depth),
        };
    }

    private static function table(string $editor, int $rows, int $columns): string
    {
        $cells = static fn (string $cell, string $separator): string => implode($separator, array_fill(0, $columns, $cell));

        return match ($editor) {
            'html' => '<sp-block type="table"><table><thead><tr>' . $cells('<th>h</th>', '') . '</tr></thead><tbody>' . str_repeat('<tr>' . $cells('<td>c</td>', '') . '</tr>', $rows) . '</tbody></table></sp-block>',
            'markdown' => "::: block table\ncaption: Big\n\n| " . $cells('h', ' | ') . " |\n|" . $cells(' --- ', '|') . "|\n" . str_repeat('| ' . $cells('c', ' | ') . " |\n", $rows) . ':::',
            default => "[Block: Table]\nCaption: Big\nColumns: " . $cells('h', ' | ') . "\n" . str_repeat('Row: ' . $cells('c', ' | ') . "\n", $rows) . '[End of block]',
        };
    }

    /**
     * Saves the document as an editor would: the fields about the page as they are, and the confirmation when the
     * editor is asked for one.
     */
    private function save(Browser $browser, string $path, string $text): ResponseInterface
    {
        $fields = [DocumentView::FIELD => $text, 'op' => 'save', 'title' => 'Document', 'slug' => 'document', 'layout' => 'default', 'visibility' => 'public', 'summary' => '', 'description' => ''];
        $page = (string) $browser->request('GET', $path)->getBody();
        preg_match('/name="' . DocumentView::BASIS . '" value="([^"]*)"/', $page, $basis);
        $fields[DocumentView::BASIS] = html_entity_decode($basis[1] ?? '');
        $response = $browser->submit($path, $fields);
        if ($response->getStatusCode() === 200 && preg_match('/name="' . DocumentView::CONFIRM . '" value="([^"]*)"/', (string) $response->getBody(), $confirm) === 1) {
            $response = $browser->submit($path, $fields + [DocumentView::CONFIRM => html_entity_decode($confirm[1])]);
        }

        return $response;
    }

    private static function textarea(string $html): string
    {
        self::assertSame(1, preg_match('~<textarea[^>]*name="' . DocumentView::FIELD . '"[^>]*>(.*?)</textarea>~s', $html, $match), 'the document box');

        return html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5);
    }

    /**
     * The page as each case starts it: text, a picture, a block of a module that isn't installed, more text.
     */
    private function reset(): void
    {
        $blocks = [
            ['type' => 'rich_text', 'version' => 1, 'data' => ['html' => '<p>Hello world</p>']],
            ['type' => 'image', 'version' => 1, 'data' => ['media' => self::$picture, 'alt' => 'A picture']],
            self::LOCKED,
            ['type' => 'heading', 'version' => 1, 'data' => ['text' => 'After', 'level' => 2]],
        ];
        $this->connection()->update('page_translations', ['blocks' => json_encode($blocks, JSON_THROW_ON_ERROR)], ['page_id' => self::$page]);
        Services::get(self::container(), \Doctrine\ORM\EntityManagerInterface::class)->clear();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function stored(): array
    {
        $json = $this->connection()->createQueryBuilder()->select('blocks')->from('page_translations')->where('page_id = :id')->setParameter('id', self::$page)->executeQuery()->fetchOne();
        $blocks = json_decode(is_string($json) ? $json : '[]', true);
        self::assertIsArray($blocks);

        /** @var list<array<string, mixed>> $blocks */
        return $blocks;
    }

    /**
     * Every media id in the blocks.
     *
     * @param array<array-key, mixed> $data
     *
     * @return list<mixed>
     */
    private static function media(array $data): array
    {
        $ids = [];
        foreach ($data as $key => $value) {
            if (in_array($key, ['media', 'captions', 'poster'], true)) {
                $ids[] = $value;
            } elseif (is_array($value)) {
                $ids = [...$ids, ...self::media($value)];
            }
        }

        return $ids;
    }

    private function signedIn(): Browser
    {
        $browser = new Browser(self::site()->kernel, 'https://example.org', '192.0.2.' . (++self::$sessions % 250 + 1));
        self::assertSame(303, $browser->submit('/login', ['email' => 'editor@example.org', 'password' => self::PASSWORD])->getStatusCode());

        return $browser;
    }

    private function connection(): Connection
    {
        return Services::get(self::container(), Connection::class);
    }

    private static function site(): KernelSite
    {
        return self::$site ?? throw new \LogicException('No site');
    }

    private static function container(): ContainerInterface
    {
        return self::site()->container();
    }
}
