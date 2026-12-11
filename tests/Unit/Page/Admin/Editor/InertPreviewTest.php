<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Page\Admin\Editor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Page\Admin\Editor\InertPreview;

#[CoversClass(InertPreview::class)]
final class InertPreviewTest extends TestCase
{
    public function testAFormInThePreviewIsOnlyShownAndCanNeitherEndNorSendTheEditorsForm(): void
    {
        $html = InertPreview::of('<p>Write to us.</p><form action="/contact" method="post" class="contact" id="contact-1" aria-labelledby="contact-title">'
            . '<input type="hidden" name="form_token" value="t"><label for="n">Your name</label><input id="n" name="name">'
            . '<textarea name="message"></textarea><select name="topic"><option>Books</option></select>'
            . '<button type="submit" form="contact-1">Send message</button></form><p>After the form.</p>');

        self::assertStringNotContainsString('<form', $html);
        self::assertStringNotContainsString('</form>', $html, 'nothing in the preview can end the editor’s form');
        self::assertStringContainsString('<div class="contact" id="contact-1" aria-labelledby="contact-title">', $html, 'it keeps how it looks and what it is called');
        self::assertStringNotContainsString('action=', $html);
        self::assertSame(5, substr_count($html, ' disabled=""'), 'every control is off, so none is sent with the page');
        self::assertStringContainsString('<button type="button" disabled="">Send message</button>', $html);
        self::assertStringNotContainsString('form="', $html);
        self::assertStringContainsString('<label for="n">Your name</label>', $html);
        self::assertStringEndsWith('<p>After the form.</p>', $html);
    }

    public function testAPreviewWithoutFormsIsUnchanged(): void
    {
        $html = '<h2>Opening hours</h2><p>We open <strong>every day</strong>.</p><table><tbody><tr><td>Monday</td></tr></tbody></table>';

        self::assertSame($html, InertPreview::of($html));
    }
}
