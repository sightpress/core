<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Support\Document;

use SightPress\Core\Page\Provisioning\DemoPages;

/**
 * The pages the page editors' round-trip tests run through every codec (page-editors.md, *The hard parts* 1): the
 * demo page with every kind of block, the other demo pages, a starter page, a module's block, locked blocks (a type
 * that isn't installed, one that can't be written as fields), nested columns and the table cases.
 */
final class DocumentFixtures
{
    /**
     * @return array<string, list<array<string, mixed>>>
     */
    public static function pages(): array
    {
        $media = static fn (string $name): int => ['picture' => 11, 'video' => 12, 'captions' => 13, 'audio' => 14, 'document' => 15][$name];
        $text = static fn (string $html): array => ['type' => 'rich_text', 'version' => 1, 'data' => ['html' => $html]];
        $heading = static fn (string $title, int $level = 2): array => ['type' => 'heading', 'version' => 1, 'data' => ['text' => $title, 'level' => $level]];
        $table = static fn (array $columns, array $rows, array $more = []): array => ['type' => 'table', 'version' => 1, 'data' => ['caption' => 'Prices'] + $more + ['columns' => $columns, 'rows' => $rows]];
        $cells = static fn (string ...$cells): array => ['cells' => array_map(static fn (string $cell): array => $cell === '' ? [] : ['html' => $cell], $cells)];
        $big = [];
        for ($row = 1; $row <= 100; ++$row) {
            $big[] = $cells(...array_map(static fn (int $column): string => sprintf('R%dC%d', $row, $column), range(1, 12)));
        }

        return [
            'every kind of block' => DemoPages::everyBlock($media, 'office@example.org'),
            'a page under it' => [$text('<p>Pages can sit under other pages; their addresses follow.</p>')],
            'for members' => [$text('<p>Welcome, {{ user.first_name | "member" }}. Only people with an account on {{ site.name }} can read this page.</p>')],
            'landing layout' => [
                ['type' => 'hero', 'version' => 1, 'data' => ['heading' => 'A hero that is the page’s title', 'lead' => 'The layout leaves out its own title.', 'layout' => 'text_only', 'heading_is_page_title' => true]],
                $heading('About this layout'),
                $text('<p>Themes that don\'t have this layout show this page in their standard one.</p>'),
            ],
            'starter home page' => [$text("<p>Welcome to the website of Acme. Here you can find out who we are.</p>\n<h2>Find your way around</h2>\n<ul>\n<li><a href=\"/about\">About us</a>: who we are.</li>\n</ul>")],
            'formatting, lang and colours' => [
                $text('<p lang="fr">Bonjour <strong>tout</strong> le <em>monde</em>, <abbr title="as soon as possible">ASAP</abbr>, <span style="color: #b00020">rouge</span>.</p><p>Line one<br>line two \\ and a | bar</p>'),
                ['type' => 'rich_text', 'version' => 1, 'data' => ['html' => '<p>Two neighbouring text blocks stay two blocks.</p>'], 'styles' => ['align' => 'center', 'background' => 'accent']],
            ],
            'nested columns' => [
                ['type' => 'columns', 'version' => 1, 'data' => ['columns' => [
                    ['blocks' => [$heading('Left', 3), $text('<p>Left column.</p>')]],
                    ['blocks' => []],
                    ['blocks' => [$text('<p>Right column.</p>'), $table([['heading' => 'Ticket'], ['heading' => 'Price', 'align' => 'end']], [$cells('Adult', '£4'), $cells('Child', '')])]],
                ]], 'styles' => ['width' => 'wide']],
                $text('<p>After the columns.</p>'),
                ['type' => 'columns', 'version' => 1, 'data' => ['columns' => [['blocks' => [$text('<p>A</p>')]], ['blocks' => [$text('<p>B</p>')]]]]],
            ],
            'module and locked blocks' => [
                ['type' => 'acme.note', 'version' => 1, 'data' => ['text' => "From a module,\non two lines", 'tone' => 7, 'pinned' => false, 'priority' => -3, 'ratio' => 1.5, 'links' => [['text' => 'Home', 'url' => '/'], [], ['url' => '/about']]]],
                ['type' => 'acme.example', 'version' => 1, 'data' => []],
                ['type' => 'gone.type', 'version' => 3, 'data' => ['anything' => ['kept' => true]], 'styles' => ['variant' => 'old']],
                ['type' => CoreBlockTypes::LOCKED, 'version' => 1, 'data' => ['agreed' => true, 'size' => 2, 'rows' => [['cells' => [['text' => 'x']]]]]],
                ['type' => 'image', 'version' => 1, 'data' => ['media' => 11, 'alt' => 'Kept', 'unknown_field' => 'makes it locked']],
                $text('<p>Between the locked blocks.</p>'),
                ['type' => 'acme.stack', 'version' => 1, 'data' => ['title' => 'A stack', 'blocks' => [$heading('In the stack'), ['type' => 'faq', 'version' => 1, 'data' => ['items' => [['question' => 'Why?', 'answer' => '<p>Because <em>yes</em>.</p>']]]]]]],
            ],
            'tables' => [
                $table([['heading' => 'Day'], ['heading' => 'Opens', 'align' => 'end'], ['heading' => 'Note', 'align' => 'center']], [
                    $cells('Monday', '09:00', ''),
                    $cells('Sunday', '<strong>Closed</strong>', 'a | bar, a \\ backslash'),
                    $cells('Holidays', '<a href="/contact">Ask us</a>', "Line one<br>line two"),
                    $cells('<span lang="pt-PT">Sábado</span>', '10:00', ''),
                ], ['row_headings' => true]),
                $table([['heading' => 'Item'], ['heading' => 'Value']], [$cells('', ''), $cells('A', 'B')]),
                ['type' => 'table', 'version' => 1, 'data' => ['caption' => 'Twelve by a hundred', 'columns' => array_map(static fn (int $column): array => ['heading' => 'Column ' . $column], range(1, 12)), 'rows' => $big], 'styles' => ['variant' => 'striped']],
            ],
            'markers and fences in text and code' => [
                $text("<p>::: block image b1</p><p>:::</p><p>@ columns.2</p><p>\\::: an escaped marker, and {{ site.name }}</p><pre><code>::: block heading b9\n```\n:::\n</code></pre>"),
                ['type' => 'code', 'version' => 1, 'data' => ['variants' => [['language' => 'markdown', 'code' => "::: block image b4\nalt: x\n:::\n```php\necho 1;\n```\n@ columns.1"]]]],
                $heading('# not a level-one heading, ### nor *emphasis* `code` | bar'),
            ],
            'empty page' => [],
        ];
    }
}
