<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Block\Type;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Block\Type\SpacerBlock;
use SightPress\Core\Tests\Support\PlainBlockContext;

#[CoversClass(SpacerBlock::class)]
#[UsesNamespace('SightPress\Core')]
final class SpacerBlockTest extends TestCase
{
    public function testIsOnlyDecoration(): void
    {
        $type = new SpacerBlock();
        $context = new PlainBlockContext();

        self::assertSame(['spacer', 'Space', 1, [], null, ''], [$type->name(), $type->label(), $type->version(), $type->a11yRules(), $type->structuredData([], $context), $type->renderMarkdown([], $context)]);
        self::assertSame(['size' => 'small'], $type->upgradeData(1, ['size' => 'small']));
        self::assertSame(['size'], $type->schema()['required']);
        self::assertSame('<div class="block-spacer block-spacer--large" aria-hidden="true"></div>', $type->render(['size' => 'large'], $context));
        self::assertSame('<div class="block-spacer block-spacer--medium" aria-hidden="true"></div>', $type->render(['size' => '2rem'], $context));
    }
}
