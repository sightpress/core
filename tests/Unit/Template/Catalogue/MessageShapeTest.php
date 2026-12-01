<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Template\Catalogue;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Template\Catalogue\MessageShape;

#[CoversClass(MessageShape::class)]
final class MessageShapeTest extends TestCase
{
    #[TestWith(['Hello {name}', '{name}, olá'])]
    #[TestWith(['{n, plural, one {# page of {title}} other {# pages of {title}}}', '{n, plural, one {# página de {title}} many {# de páginas de {title}} other {# páginas de {title}}}'])]
    #[TestWith(['At most {{ limit }} letters', 'No máximo {{  limit  }} letras'])]
    #[TestWith(['Don\'t', 'Não'])]
    #[TestWith(['It isn\'t "{title}"', 'Ce n’est pas « {title} »'])]
    #[TestWith(['{a, select, yes {Yes} other {No}}', "{a, select,\n yes {Oui}\n other {Non}\n}"])]
    #[TestWith(['Read <a href="/x">this</a>', 'Leia <a href="/x">isto</a>'])]
    #[TestWith(['Written \'{like this}\': {name}', '{name}: \'{comme ça}\''])]
    public function testATranslationThatKeepsTheParts(string $text, string $translation): void
    {
        self::assertSame(MessageShape::of($text), MessageShape::of($translation));
    }

    #[TestWith(['Hello {name}', 'Olá'])]
    #[TestWith(['The file of {name}', 'Le fichier de l\'{name}'])]
    #[TestWith(['Hello {name}', 'Olá {nome}'])]
    #[TestWith(['{n, plural, =0 {none} other {#}}', '{n, plural, other {#}}'])]
    #[TestWith(['{n, plural, one {#} other {#}}', '{n, plural, one {#}}'])]
    #[TestWith(['{a, select, yes {Yes} other {No}}', '{a, select, oui {Oui} other {Non}}'])]
    #[TestWith(['{n, number}', '{n}'])]
    #[TestWith(['At most {{ limit }} letters', 'No máximo {limit} letras'])]
    #[TestWith(['Read <strong>this</strong>', 'Leia isto'])]
    #[TestWith(['{n, plural, other {#}}', '{n, plural, other'])]
    public function testATranslationThatLosesOne(string $text, string $translation): void
    {
        self::assertNotSame(MessageShape::of($text), MessageShape::of($translation));
    }
}
