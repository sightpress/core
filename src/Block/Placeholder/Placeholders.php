<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Placeholder;

use Closure;
use DateTimeImmutable;
use Psr\Log\LoggerInterface;
use SightPress\Core\Block\Contract\PlaceholderPage;
use SightPress\Core\Block\Contract\TextDetails;
use SightPress\Core\Block\ParentBlockType;
use SightPress\Core\Block\Schema\SchemaConstraints;
use SightPress\Core\Block\Schema\SchemaWalker;
use SightPress\Core\Content\BlockTypeCatalogue;
use SightPress\Core\Content\PlaceholderCatalogue;
use SightPress\Core\Template\DateFormatter;
use SightPress\Core\Template\Format\IntlLocaleFormats;
use SightPress\Core\Template\Message;
use SightPress\Core\Template\Translations;
use SightPress\Core\Template\Viewer;
use SightPress\Core\Tenant\Site;
use SightPress\Module\Block\BlockType;
use SightPress\Module\Placeholder\PlaceholderType;
use Throwable;

/**
 * Fills in placeholders (ADR-0089). A block's data is stored with them and filled in just before its type draws it,
 * after it was cleaned, so whatever a value holds goes through the type's own escaping: as text in plain fields, as
 * escaped text in rich text, and percent-encoded in links, whose result is checked again like any link. Code is never
 * touched.
 *
 * A personal value is only filled in when the page says who is reading ({@see PlaceholderPage::$viewerId}), which core
 * only does for the HTML of members-only pages.
 */
final class Placeholders implements TextDetails
{
    /** The block types whose text can hold details. */
    public const array TYPES = ['heading', 'hero', 'rich_text', 'quote', 'list', 'callout', 'accordion', 'faq', 'call_to_action', 'button_group'];

    /** @var array<string, Detail>|null */
    private ?array $details = null;

    public function __construct(
        private readonly CoreDetails $core,
        private readonly PlaceholderCatalogue $modules,
        private readonly BlockTypeCatalogue $types,
        private readonly Translations $translations,
        private readonly Site $site,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * A block's data with its placeholders filled in.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function resolve(BlockType $type, array $data, string $locale, PlaceholderPage $page): array
    {
        return $this->walk($type, $data, fn (array $schema, string $value): string => match (true) {
            self::isLink($schema) => $this->link($value, $locale, $page),
            self::isHtml($schema) => RichTextPlaceholders::map(
                $value,
                fn (string $text): string => $this->fillText($text, $locale, $page),
                fn (string $href): string => $this->link($href, $locale, $page),
            ),
            default => $this->fillText($value, $locale, $page),
        });
    }

    /**
     * A block's data as its schema should check it: a link's placeholders replaced by an example of what they give.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function standIn(BlockType $type, array $data): array
    {
        return $this->walk($type, $data, fn (array $schema, string $value): string => self::isLink($schema)
            ? PlaceholderText::replace($value, fn (string $name): string => match ($this->details()[$name]->type ?? null) {
                PlaceholderType::Url => 'https://example.org',
                PlaceholderType::Email => 'name@example.org',
                PlaceholderType::Phone => '+4420',
                default => 'text',
            })
            : $value);
    }

    /**
     * What is wrong with a block's placeholders, by the field's pointer in its data: names nothing has.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, Message>
     */
    public function problems(BlockType $type, array $data): array
    {
        $problems = [];
        $this->walk($type, $data, function (array $schema, string $value, string $path) use (&$problems): string {
            $unknown = $this->unknown(self::words($schema, $value), true);
            if ($unknown !== null) {
                $problems[$path] = self::unknownMessage($unknown);
            }

            return $value;
        });

        return $problems;
    }

    public static function unknownMessage(string $written): Message
    {
        return new Message('{detail} isn’t a known detail. Choose one with “Insert detail”, or write it in another way.', ['detail' => $written]);
    }

    public function unknownIn(string $text): ?string
    {
        return $this->unknown($text, false);
    }

    public function fill(string $text, string $locale, PlaceholderPage $page): string
    {
        return $this->fillText($text, $locale, new PlaceholderPage($page->title, $page->updatedAt));
    }

    public function choices(string $locale, PlaceholderPage $page): array
    {
        $choices = [];
        foreach ($this->details() as $detail) {
            $choices[] = [
                'name' => $detail->name,
                'label' => $this->translations->translate($detail->label, [], $locale, $detail->domain),
                'description' => $this->translations->translate($detail->description, [], $locale, $detail->domain),
                'value' => $detail->personal ? null : $this->value($detail, $locale, new PlaceholderPage($page->title, $page->updatedAt)),
                'personal' => $detail->personal,
            ];
        }

        return $choices;
    }

    public function gaps(array $block, string $locale, PlaceholderPage $page, bool $public): array
    {
        $type = $this->types->get($block['type']);
        $gaps = [];
        if ($type === null) {
            return [];
        }
        $this->walk($type, $block['data'], function (array $schema, string $value, string $path) use (&$gaps, $locale, $page, $public): string {
            foreach (self::found($schema, $value) as $found) {
                $detail = $this->details()[$found['name']] ?? null;
                if ($detail === null || $found['fallback'] !== null) {
                    continue;
                }
                $label = $this->translations->translate($detail->label, [], Translations::SOURCE_LOCALE, $detail->domain);
                if ($detail->personal && $public) {
                    $gaps[] = ['pointer' => $path, 'message' => new Message('“{label}” is only shown on pages for members only, so here the text will show nothing. Add a fallback, such as {example}.', ['label' => self::label($detail, $label), 'example' => '{{ ' . $detail->name . ' | "friend" }}'])];
                } elseif (!$detail->personal && (string) $this->value($detail, $locale, $page) === '') {
                    $gaps[] = ['pointer' => $path, 'message' => new Message('“{label}” isn’t set, so the text will show nothing.', ['label' => self::label($detail, $label)])];
                }
            }

            return $value;
        });
        if ($type instanceof ParentBlockType) {
            foreach ($type->childLists($block['data']) as $pointer => $children) {
                foreach (self::blocks($children) as $index => $child) {
                    foreach ($this->gaps($child, $locale, $page, $public) as $gap) {
                        $gaps[] = ['pointer' => $pointer . '/' . $index . '/data' . $gap['pointer'], 'message' => $gap['message']];
                    }
                }
            }
        }

        return $gaps;
    }

    public function personalIn(array $blocks): bool
    {
        foreach (self::blocks($blocks) as $block) {
            $type = $this->types->get($block['type']);
            $personal = false;
            if ($type !== null) {
                $this->walk($type, $block['data'], function (array $schema, string $value) use (&$personal): string {
                    foreach (self::found($schema, $value) as $found) {
                        $personal = $personal || ($this->details()[$found['name']]->personal ?? false);
                    }

                    return $value;
                });
            }
            $inside = $type instanceof ParentBlockType ? array_merge(...array_values($type->childLists($block['data'])), ...[[]]) : [];
            if ($personal || ($inside !== [] && $this->personalIn($inside))) {
                return true;
            }
        }

        return false;
    }

    public function offeredIn(string $blockType): bool
    {
        return in_array($blockType, self::TYPES, true);
    }

    /**
     * Visits every text of a block that can hold placeholders and holds double braces.
     *
     * @param array<string, mixed>                                        $data
     * @param Closure(array<mixed>, string, string): string $visit the schema, the text and its pointer
     *
     * @return array<string, mixed>
     */
    private function walk(BlockType $type, array $data, Closure $visit): array
    {
        if (!$this->offeredIn($type->name())) {
            return $data;
        }
        $walked = SchemaWalker::walk($type->schema(), $data, static fn (array $schema, mixed $value, string $path): mixed => is_string($value) && str_contains($value, '{{') && !isset($schema['enum'])
            ? $visit($schema, $value, $path)
            : $value);

        /** @var array<string, mixed> */
        return is_array($walked) ? $walked : $data;
    }

    private function unknown(string $text, bool $personal): ?string
    {
        foreach (PlaceholderText::find($text) as $found) {
            $detail = $this->details()[$found['name']] ?? null;
            if ($detail === null || ($detail->personal && !$personal)) {
                return $found['text'];
            }
        }

        return PlaceholderText::malformed($text)[0] ?? null;
    }

    private function fillText(string $text, string $locale, PlaceholderPage $page): string
    {
        return PlaceholderText::replace($text, function (string $name, ?string $fallback, string $written) use ($locale, $page): string {
            $detail = $this->details()[$name] ?? null;
            if ($detail === null) {
                return $written;
            }
            $value = $this->value($detail, $locale, $page);

            return $value === null || $value === '' ? (string) $fallback : $value;
        });
    }

    /**
     * A link with its placeholders filled in. Values are percent-encoded; one at the very start may be a whole
     * address, if it is a safe one. What isn't a link any more then leads nowhere.
     */
    private function link(string $link, string $locale, PlaceholderPage $page): string
    {
        $filled = PlaceholderText::replace(trim($link), function (string $name, ?string $fallback, string $written, int $offset) use ($link, $locale, $page): string {
            $detail = $this->details()[$name] ?? null;
            $value = $detail === null ? null : $this->value($detail, $locale, $page);
            $value = $value === null || $value === '' ? (string) $fallback : $value;
            if ($offset === 0 && SchemaConstraints::isLink($value)) {
                return $value;
            }

            return stripos($link, 'tel:') === 0
                ? (string) preg_replace('/[^0-9+]/', '', $value)
                : str_replace('%40', '@', rawurlencode($value));
        });

        return SchemaConstraints::isLink($filled) ? $filled : '#';
    }

    /**
     * A detail's value for people, in the page's language; null when there is none, or when it is personal and nobody
     * may see it here. A module's resolver that fails gives none.
     */
    private function value(Detail $detail, string $locale, PlaceholderPage $page): ?string
    {
        if ($detail->personal && $page->viewerId === null) {
            return null;
        }
        if ($detail->placeholder === null) {
            $value = $this->core->value($detail->name, $page);
        } else {
            try {
                $value = $this->modules->resolver($detail->placeholder)->resolve($detail->name, new DetailContext($locale, $detail->personal ? $page->viewerId : null));
            } catch (Throwable $exception) {
                $this->logger->warning('A module could not give the value of a detail, so its fallback is shown.', ['module' => $detail->module, 'detail' => $detail->name, 'error' => $exception::class]);

                return null;
            }
        }

        return $this->format($value, $detail->type, $locale);
    }

    private function format(string|int|float|DateTimeImmutable|null $value, PlaceholderType $type, string $locale): ?string
    {
        if ($value instanceof DateTimeImmutable) {
            $viewer = Viewer::forPage($locale === '' ? $this->site->defaultLocale : $locale, $this->site->defaultTimezone);

            return $type === PlaceholderType::DateTime ? new DateFormatter()->dateTime($value, $viewer) : new DateFormatter()->date($value, $viewer);
        }
        if (is_int($value) || is_float($value)) {
            return new IntlLocaleFormats($locale === '' ? $this->site->defaultLocale : $locale, $this->site->defaultTimezone)->number($value);
        }

        return $value === null ? null : trim($value);
    }

    /**
     * @return array<string, Detail> core's first, then the modules'
     */
    private function details(): array
    {
        if ($this->details === null) {
            $this->details = [];
            foreach ($this->core->all() as $detail) {
                $this->details[$detail->name] = $detail;
            }
            foreach ($this->modules->all() as ['placeholder' => $placeholder, 'module' => $module]) {
                $this->details[$placeholder->name] ??= new Detail(
                    $placeholder->name,
                    new Message($placeholder->label->text, $placeholder->label->parameters),
                    new Message($placeholder->description->text, $placeholder->description->parameters),
                    $placeholder->type,
                    $placeholder->personal,
                    $placeholder->label->domain,
                    $placeholder,
                    $module,
                );
            }
        }

        return $this->details;
    }

    /**
     * Core's labels are translated with the sentence they are in; a module's has its own domain.
     */
    private static function label(Detail $detail, string $label): Message|string
    {
        return $detail->placeholder === null ? $detail->label : $label;
    }

    /**
     * @param array<mixed> $schema
     *
     * @return list<array{text: string, name: string, fallback: ?string}>
     */
    private static function found(array $schema, string $value): array
    {
        return PlaceholderText::find(self::words($schema, $value));
    }

    /**
     * The text placeholders are looked for in: all of a plain field; of rich text its words and links, not its code.
     *
     * @param array<mixed> $schema
     */
    private static function words(array $schema, string $value): string
    {
        return self::isHtml($schema) ? RichTextPlaceholders::words($value) : $value;
    }

    /**
     * @param array<mixed> $schema
     */
    private static function isLink(array $schema): bool
    {
        return ($schema['format'] ?? null) === SchemaConstraints::FORMAT_LINK;
    }

    /**
     * @param array<mixed> $schema
     */
    private static function isHtml(array $schema): bool
    {
        return ($schema['contentMediaType'] ?? null) === SchemaConstraints::HTML;
    }

    /**
     * @param array<array-key, mixed> $blocks
     *
     * @return array<int, array{type: string, data: array<string, mixed>}>
     */
    private static function blocks(array $blocks): array
    {
        $found = [];
        foreach (array_values($blocks) as $index => $block) {
            if (is_array($block) && is_string($block['type'] ?? null) && is_array($block['data'] ?? null)) {
                /** @var array<string, mixed> $data */
                $data = $block['data'];
                $found[$index] = ['type' => $block['type'], 'data' => $data];
            }
        }

        return $found;
    }
}
