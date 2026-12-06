<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Admin\Document\Html;

use Dom\Element;
use Dom\HTMLDocument;
use SightPress\Core\Block\Contract\RichText;
use SightPress\Core\Template\Message;

/**
 * What cleaning takes out of HTML written in the HTML editor, said in words rather than dropped silently
 * (page-editors.md, *The hard parts* 4): the elements the allow-list doesn't keep (a picture points to the Image block),
 * event handlers and `javascript:` links. The HTML that is saved is still cleaned by the block checks; this only
 * tells the person what that will remove.
 */
final readonly class HtmlCleaning
{
    public function __construct(private RichText $richText = new RichText())
    {
    }

    /**
     * @return list<Message> what cleaning takes out, each said once
     */
    public function removed(string $html, bool $inline, Message $block): array
    {
        if (!str_contains($html, '<')) {
            return [];
        }
        $before = self::count($html);
        $after = self::count($inline ? $this->richText->cleanInline($html) : $this->richText->clean($html));
        $removed = [];
        foreach ($before['elements'] as $name => $count) {
            if (($after['elements'][$name] ?? 0) >= $count) {
                continue;
            }
            $removed[] = match (true) {
                $name === 'img', $name === 'picture' => new Message('{block}: a picture (<{element}>) is taken out when you save: pictures go in an Image block.', ['block' => $block, 'element' => $name]),
                $inline && in_array($name, ['p', 'ul', 'ol', 'li', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'pre', 'div'], true) => new Message('{block}: <{element}> is made into lines in a table cell, which holds text only; its words are kept.', ['block' => $block, 'element' => $name]),
                default => new Message('{block}: <{element}> isn’t allowed here and is taken out when you save.', ['block' => $block, 'element' => $name]),
            };
        }
        if ($before['handlers'] > 0) {
            $removed[] = new Message('{block}: event handlers (such as onclick) are taken out when you save.', ['block' => $block]);
        }
        if ($before['scripts'] > $after['scripts']) {
            $removed[] = new Message('{block}: a link to a javascript: address is taken out when you save.', ['block' => $block]);
        }

        return $removed;
    }

    /**
     * @return array{elements: array<string, int>, handlers: int, scripts: int}
     */
    private static function count(string $html): array
    {
        $body = HTMLDocument::createFromString('<!DOCTYPE html><html><body>' . $html . '</body></html>', LIBXML_NOERROR)->body;
        $counts = ['elements' => [], 'handlers' => 0, 'scripts' => 0];
        foreach ($body?->querySelectorAll('*') ?? [] as $element) {
            $counts['elements'][$element->localName] = ($counts['elements'][$element->localName] ?? 0) + 1;
            foreach ($element->attributes as $attribute) {
                $counts['handlers'] += str_starts_with(strtolower($attribute->name), 'on') ? 1 : 0;
                $counts['scripts'] += preg_match('/^\s*javascript:/i', $attribute->value) === 1 ? 1 : 0;
            }
        }

        return $counts;
    }
}
