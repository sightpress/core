<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Block\Type;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Block\Type\DividerBlock;
use SightPress\Core\Tests\Support\BlockFixture;
use SightPress\Core\Tests\Support\PlainBlockContext;
use SightPress\Module\Block\BlockOption;
use SightPress\Module\Block\BlockVariant;

#[CoversClass(DividerBlock::class)]
#[UsesNamespace('SightPress\Core')]
final class DividerBlockTest extends TestCase
{
    public function testDescribesItself(): void
    {
        $type = new DividerBlock();

        self::assertSame(['divider', 'Divider', 1], [$type->name(), $type->label(), $type->version()]);
        self::assertSame(['a' => 1], $type->upgradeData(1, ['a' => 1]));
        self::assertSame([[], ['width', 'spacing']], [
            array_map(static fn (BlockVariant $variant): string => $variant->name, $type->styles()->variants),
            array_map(static fn (BlockOption $option): string => $option->value, $type->styles()->options),
        ]);
        self::assertNull($type->structuredData([], new PlainBlockContext()));
    }

    public function testIsALine(): void
    {
        $type = new DividerBlock();

        self::assertSame(['<hr class="block-divider">', '---', []], [$type->render([], new PlainBlockContext()), $type->renderMarkdown([], new PlainBlockContext()), $type->a11yRules()]);
        self::assertSame([], new BlockFixture([$type])->validator()->validate([['type' => 'divider', 'version' => 1, 'data' => []]])->blocks[0]['data']);
    }
}
