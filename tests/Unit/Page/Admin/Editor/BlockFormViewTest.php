<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Page\Admin\Editor;

use SightPress\Core\Tests\Support\Text;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Block\Type\GalleryBlock;
use SightPress\Core\Media\MediaRepository;
use SightPress\Core\Media\MediaTypes;
use SightPress\Core\Page\Admin\Editor\BlockFormView;
use SightPress\Core\Page\Admin\Editor\EditorBlocks;
use SightPress\Core\Page\Admin\Editor\MediaChoices;
use SightPress\Core\Tests\Support\BlockFixture;
use SightPress\Core\Tests\Support\EveryFieldBlockType;
use SightPress\Core\Tests\Support\GridBlockType;

#[CoversClass(BlockFormView::class)]
#[CoversClass(EditorBlocks::class)]
#[UsesNamespace('SightPress\Core')]
final class BlockFormViewTest extends TestCase
{
    private BlockFormView $view;

    protected function setUp(): void
    {
        $fixture = new BlockFixture([new GalleryBlock(), new EveryFieldBlockType()]);
        $this->view = new BlockFormView($fixture->types, new MediaChoices(new MediaRepository($fixture->database->entityManager), new MediaTypes()), $fixture->details());
    }

    public function testTheTextsThatCanHoldDetailsSaySo(): void
    {
        $list = $this->view->build('en-GB', [
            ['type' => 'hero', 'version' => 1, 'data' => ['buttons' => [['text' => 'A', 'url' => '/']]]],
            ['type' => 'gallery', 'version' => 1, 'data' => ['images' => [['media' => 1]]]],
        ])->list;
        [$hero, $gallery] = self::items(self::get($list, 'blocks'));
        $flags = array_column(self::items(self::get($hero, 'controls')), 'details', 'label');

        self::assertSame([true, true, false], [$flags['Heading'], $flags['Lead'], $flags['Layout']]);
        $buttons = array_values(array_filter(self::items(self::get($hero, 'controls')), static fn (mixed $control): bool => is_array($control) && isset($control['items'])))[0] ?? null;
        self::assertTrue(self::get($buttons, 'items', 0, 'controls', 1, 'details'));
        self::assertArrayNotHasKey('details', (array) self::get($gallery, 'controls', 0));
    }

    public function testShowsEachBlockAsAFieldsetWithAControlPerField(): void
    {
        /** @var list<array{type: string, version: int, data: array<string, mixed>}> $blocks a broken block too, as a form could send it */
        $blocks = [
            ['type' => 'heading', 'version' => 1, 'data' => ['text' => 'Hello', 'level' => 3]],
            ['type' => 'image', 'version' => 1, 'data' => ['media' => 4, 'decorative' => true]],
            ['type' => 'gone.block', 'version' => 2, 'data' => ['keep' => 'me']],
            ['data' => 'nonsense'],
        ];
        $editor = $this->view->build('en-GB', $blocks, previews: ['/blocks/0' => '<p>Preview</p>']);
        $list = $editor->list;

        self::assertSame(['blocks', '/blocks', 'en-gb-blocks', 'blocks', 'Blocks', true, true], Text::of([self::get($list, 'kind'), self::get($list, 'pointer'), self::get($list, 'id'), self::get($list, 'name'), self::get($list, 'label'), self::get($list, 'can_add'), self::get($list, 'top_level')]));
        [$heading, $image, $gone, $nonsense] = self::items(self::get($list, 'blocks'));
        self::assertSame('Block 1 of 4: Heading', Text::of(self::get($heading, 'legend')));
        self::assertSame('block 1, Heading', Text::of(self::get($heading, 'short')));
        self::assertSame(['down', 'remove'], Text::of(self::get($heading, 'moves')));
        self::assertSame('<p>Preview</p>', Text::of(self::get($heading, 'preview')));
        self::assertNull(self::get($heading, 'kept'));
        [$text, $level] = self::items(self::get($heading, 'controls'));
        self::assertSame(['text', 'Heading text', 'blocks[0][data][text]', 'en-gb-blocks-0-data-text', 'Hello', true, 200], Text::of([self::get($text, 'kind'), self::get($text, 'label'), self::get($text, 'name'), self::get($text, 'id'), self::get($text, 'value'), self::get($text, 'required'), self::get($text, 'maxlength')]));
        self::assertSame(['select', '3', ['2' => '2', '3' => '3', '4' => '4', '5' => '5', '6' => '6']], Text::of([self::get($level, 'kind'), self::get($level, 'value'), self::get($level, 'choices')]));
        self::assertIsString(self::get($level, 'hint'));

        self::assertSame(['up', 'down', 'remove'], Text::of(self::get($image, 'moves')));
        [$media, $alt, $decorative] = self::items(self::get($image, 'controls'));
        self::assertSame(['media', [4 => 'File 4 (no longer in the media library)']], Text::of([self::get($media, 'kind'), self::get($media, 'choices')]));
        self::assertSame(['', false], Text::of([self::get($alt, 'value'), self::get($alt, 'required')]));
        self::assertSame(['checkbox', true, ''], Text::of([self::get($decorative, 'kind'), self::get($decorative, 'checked'), self::get($decorative, 'value')]));

        self::assertSame('Block 3 of 4: Unknown block "gone.block"', Text::of(self::get($gone, 'legend')));
        self::assertSame('{"keep":"me"}', Text::of(self::get($gone, 'kept')));
        self::assertSame([], Text::of(self::get($gone, 'controls')));
        self::assertSame(2, self::get($gone, 'version'));
        self::assertSame([1, 'Block 4 of 4: Unknown block ""', ['up', 'remove']], Text::of([self::get($nonsense, 'version'), self::get($nonsense, 'legend'), self::get($nonsense, 'moves')]));
        self::assertSame([], Text::of($editor->errors));
    }

    public function testListsInsideBlocksGetFieldsetsOfTheirOwn(): void
    {
        $list = $this->view->build('en-GB', [
            ['type' => 'gallery', 'version' => 1, 'data' => ['images' => [['media' => 1]]]],
            ['type' => 'columns', 'version' => 1, 'data' => ['columns' => [['blocks' => [['type' => 'heading', 'version' => 1, 'data' => []]]], ['blocks' => []]]]],
            ['type' => 'acme.every_field', 'version' => 1, 'data' => ['rows' => [['cells' => []], 'junk'], 'agreed' => true, 'colour' => 7]],
        ])->list;
        [$gallery, $columns, $every] = self::items(self::get($list, 'blocks'));

        $images = self::get($gallery, 'controls', 0);
        self::assertSame(['items', 'Picture', true, 'Pictures'], Text::of([self::get($images, 'kind'), self::get($images, 'noun'), self::get($images, 'can_add'), self::get($images, 'list_label')]));
        self::assertSame('Picture 1 of 1', Text::of(self::get($images, 'items', 0, 'legend')));
        self::assertSame([], Text::of(self::get($images, 'items', 0, 'moves')), 'a gallery keeps at least one picture');
        self::assertSame('blocks[0][data][images][0]', Text::of(self::get($images, 'items', 0, 'name')));
        self::assertSame('picture 1', Text::of(self::get($images, 'items', 0, 'short')));

        $columnList = self::get($columns, 'controls', 0);
        self::assertSame(['Column 1 of 2', ['down']], Text::of([self::get($columnList, 'items', 0, 'legend'), self::get($columnList, 'items', 0, 'moves')]), 'columns keep at least two');
        $inside = self::get($columnList, 'items', 0, 'controls', 0);
        self::assertSame(['blocks', '/blocks/1/data/columns/0/blocks', false, true], Text::of([self::get($inside, 'kind'), self::get($inside, 'pointer'), self::get($inside, 'top_level'), self::get($inside, 'can_add')]));
        $choices = self::get($inside, 'add_choices');
        self::assertIsArray($choices);
        self::assertArrayNotHasKey('columns', $choices, 'no columns inside columns');
        self::assertSame('Block 1 of 1: Heading', Text::of(self::get($inside, 'blocks', 0, 'legend')));

        $rows = self::get($every, 'controls', 6);
        self::assertSame(['Item', 'Item 1 of 2', ['down', 'remove']], Text::of([self::get($rows, 'noun'), self::get($rows, 'items', 0, 'legend'), self::get($rows, 'items', 0, 'moves')]));
        self::assertSame(['checkbox', true], Text::of([self::get($every, 'controls', 0, 'kind'), self::get($every, 'controls', 0, 'checked')]));
        self::assertSame('7', Text::of(self::get($every, 'controls', 4, 'value')));
        self::assertSame(['red' => 'Bright red', 'blue' => 'Blue', '7' => '7'], Text::of(self::get($every, 'controls', 4, 'choices')));
        self::assertSame(['email', 'number', 'number'], Text::of([self::get($every, 'controls', 5, 'kind'), self::get($every, 'controls', 1, 'kind'), self::get($every, 'controls', 3, 'kind')]));
    }

    public function testPutsEachErrorOnItsFieldOrTheNearestBlockAndListsThemInPageOrder(): void
    {
        $editor = $this->view->build('en-GB', [
            ['type' => 'heading', 'version' => 1, 'data' => []],
            ['type' => 'image', 'version' => 1, 'data' => []],
        ], [
            '/blocks/1/data/somewhere/deep' => 'Something is wrong with this image.',
            '/blocks/0/data/text' => 'Fill in this field.',
            '/elsewhere' => 'Something else.',
        ]);

        self::assertSame([
            ['id' => 'en-gb-blocks', 'message' => 'Blocks: Something else.'],
            ['id' => 'en-gb-blocks-0-data-text', 'message' => 'Heading text: Fill in this field.'],
            ['id' => 'en-gb-blocks-1', 'message' => 'Block 2 of 2: Image: Something is wrong with this image.'],
        ], Text::of($editor->errors));
        self::assertIsArray(self::get($editor->list, 'blocks'));
        self::assertSame(['Fill in this field.'], Text::of(self::get($editor->list, 'blocks', 0, 'controls', 0, 'errors')));
        self::assertSame(['Something is wrong with this image.'], Text::of(self::get($editor->list, 'blocks', 1, 'errors')));
    }

    public function testOffersAChoiceForEachLookOfTheBlock(): void
    {
        $editor = $this->view->build('en-GB', [
            ['type' => 'heading', 'version' => 1, 'data' => ['text' => 'A', 'level' => 2], 'styles' => ['align' => 'center']],
            ['type' => 'image', 'version' => 1, 'data' => []],
            ['type' => 'acme.every_field', 'version' => 1, 'data' => []],
        ], ['/blocks/0/styles/spacing' => 'Choose one of: medium, none, small, large.']);

        $heading = self::get($editor->list, 'blocks', 0);
        self::assertSame(['/blocks/0/styles/align', '/blocks/0/styles/spacing'], Text::of([self::get($heading, 'styles', 0, 'pointer'), self::get($heading, 'styles', 1, 'pointer')]));
        self::assertCount(2, self::items(self::get($heading, 'styles')));
        self::assertSame(['select', '/blocks/0/styles/align', 'en-gb-blocks-0-styles-align', 'blocks[0][styles][align]', 'Text alignment', 'center', true], Text::of([
            self::get($heading, 'styles', 0, 'kind'), self::get($heading, 'styles', 0, 'pointer'), self::get($heading, 'styles', 0, 'id'),
            self::get($heading, 'styles', 0, 'name'), self::get($heading, 'styles', 0, 'label'), self::get($heading, 'styles', 0, 'value'),
            self::get($heading, 'styles', 0, 'required'),
        ]));
        self::assertSame('Centred text is harder to read over more than a few lines.', Text::of(self::get($heading, 'styles', 0, 'hint')));
        self::assertSame('medium', self::get($heading, 'styles', 1, 'value'), 'the default when nothing is stored');
        self::assertSame(['Choose one of: medium, none, small, large.'], Text::of(self::get($heading, 'styles', 1, 'errors')));
        self::assertSame(['id' => 'en-gb-blocks-0-styles-spacing', 'message' => 'Space above and below: Choose one of: medium, none, small, large.'], Text::of($editor->errors[0]));
        self::assertSame(['plain' => 'Plain', 'rounded' => 'Rounded corners', 'bordered' => 'With a border'], Text::of(self::get($editor->list, 'blocks', 1, 'styles', 0, 'choices')));
        self::assertSame([], self::get($editor->list, 'blocks', 2, 'styles'));
    }

    public function testOffersTheBlockTypesInAlphabeticalOrder(): void
    {
        $top = $this->view->addable(true);

        self::assertSame(['call_to_action', 'columns', 'acme.every_field', 'gallery', 'heading', 'hero', 'image', 'rich_text'], Text::of(array_keys($top)));
        self::assertArrayNotHasKey('columns', $this->view->addable(false));
        self::assertArrayHasKey('acme.every_field', $this->view->addable(false));
    }

    /**
     * The value at the keys of a view tree.
     */
    private static function get(mixed $tree, int|string ...$keys): mixed
    {
        foreach ($keys as $key) {
            self::assertIsArray($tree);
            self::assertArrayHasKey($key, $tree);
            $tree = $tree[$key];
        }

        return $tree;
    }

    /**
     * @return list<mixed>
     */
    private static function items(mixed $list): array
    {
        self::assertIsArray($list);

        return array_values($list);
    }

    public function testInlineRichTextGetsASmallTextArea(): void
    {
        $fixture = new BlockFixture([new GridBlockType()]);
        $view = new BlockFormView($fixture->types, new MediaChoices(new MediaRepository($fixture->database->entityManager), new MediaTypes()), $fixture->details());
        $list = $view->build('en-GB', [
            ['type' => 'acme.grid', 'version' => 1, 'data' => ['columns' => [['heading' => 'Day']], 'rows' => [['cells' => [['html' => '<em>Monday</em>']]]]]],
            ['type' => 'rich_text', 'version' => 1, 'data' => ['html' => '<p>Text</p>']],
        ])->list;
        [$grid, $text] = self::items(self::get($list, 'blocks'));
        $cell = self::get($grid, 'controls', 3, 'items', 0, 'controls', 0, 'items', 0, 'controls', 0);

        self::assertSame(['html', true, '<em>Monday</em>', '/blocks/0/data/rows/0/cells/0/html'], Text::of([self::get($cell, 'kind'), self::get($cell, 'inline'), self::get($cell, 'value'), self::get($cell, 'pointer')]));
        self::assertFalse(self::get($text, 'controls', 0, 'inline'));
    }
}
