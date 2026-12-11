<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Editor;

use Dom\Element;
use Dom\HTMLDocument;

/**
 * A page's blocks as the page editor shows them in its preview, which sits inside the editor's own form. Anything in
 * the blocks that is a form of its own (the contact form block) becomes a plain container with every control turned
 * off: a browser ignores a `<form>` inside a form but not its `</form>`, which would end the editor's form there and
 * leave the rest of the page out of what is saved; and a preview is only to be looked at, so nothing in it sends
 * anything or adds its fields to the page's.
 */
final class InertPreview
{
    private const array CONTROLS = ['input', 'button', 'select', 'textarea'];

    public static function of(string $html): string
    {
        $document = HTMLDocument::createFromString('<!DOCTYPE html><html><body>' . $html . '</body></html>', LIBXML_NOERROR);
        $body = $document->body ?? throw new \LogicException('An HTML document always has a body.');
        foreach ($body->querySelectorAll('form') as $form) {
            $container = $document->createElement('div');
            foreach (['class', 'id', 'aria-label', 'aria-labelledby', 'aria-describedby'] as $attribute) {
                if ($form->hasAttribute($attribute)) {
                    $container->setAttribute($attribute, (string) $form->getAttribute($attribute));
                }
            }
            while ($form->firstChild !== null) {
                $container->appendChild($form->firstChild);
            }
            $form->replaceWith($container);
        }
        foreach ($body->querySelectorAll(implode(', ', self::CONTROLS)) as $control) {
            self::turnOff($control);
        }

        return $body->innerHTML;
    }

    private static function turnOff(Element $control): void
    {
        $control->setAttribute('disabled', '');
        $control->removeAttribute('form');
        if ($control->localName === 'button') {
            $control->setAttribute('type', 'button');
        }
    }
}
