<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Support\Document;

use ReflectionClass;
use SightPress\Core\Block\Code\CodeLanguages;
use SightPress\Core\Block\Type;
use SightPress\Core\Content\CodeLanguageCatalogue;
use SightPress\Core\Template\AssetUrls;
use SightPress\Core\Template\Translations;
use Symfony\Component\Translation\Translator;
use SightPress\Core\Contact\ContactFormBlock;
use SightPress\Core\Content\BlockTypeCatalogue;
use SightPress\Core\Page\PageListBlock;
use SightPress\Core\Tests\Support\EveryFieldBlockType;
use SightPress\Core\Tests\Support\Modules\ExampleBlockType;

/**
 * Every block type core has, plus a module's block and a block that can't be written as fields, for the page editors'
 * round-trip tests. Only their names, labels, schemas and looks are used, so types that need services are made
 * without them.
 */
final class CoreBlockTypes
{
    /** The test module's block type that can't be written as fields (a list in a list). */
    public const string LOCKED = 'acme.every_field';

    public static function catalogue(): BlockTypeCatalogue
    {
        $types = [];
        foreach ([
            Type\HeadingBlock::class, Type\RichTextBlock::class, Type\ImageBlock::class, Type\CallToActionBlock::class,
            Type\ColumnsBlock::class, Type\GalleryBlock::class, Type\VideoBlock::class, Type\AudioBlock::class,
            Type\FileDownloadBlock::class, Type\EmbedBlock::class, Type\SignLanguageVideoBlock::class, Type\QuoteBlock::class,
            Type\ListBlock::class, Type\CalloutBlock::class, Type\AccordionBlock::class, Type\FaqBlock::class,
            Type\DividerBlock::class, Type\SpacerBlock::class, Type\HeroBlock::class, Type\ButtonGroupBlock::class,
            Type\ContactDetailsBlock::class, Type\SocialLinksBlock::class, Type\CodeBlock::class, Type\TableBlock::class,
            ContactFormBlock::class, PageListBlock::class,
        ] as $class) {
            if ($class === Type\CodeBlock::class) {
                $types[] = ['module' => 'core', 'type' => new Type\CodeBlock(new CodeLanguageCatalogue(CodeLanguages::all()), new Translations(new Translator('en-GB')), new AssetUrls())];
                continue;
            }
            $reflection = new ReflectionClass($class);
            $constructor = $reflection->getConstructor();
            $types[] = ['module' => 'core', 'type' => $constructor === null || $constructor->getNumberOfParameters() === 0 ? $reflection->newInstance() : $reflection->newInstanceWithoutConstructor()];
        }
        $types[] = ['module' => 'acme', 'type' => new NoteBlockType()];
        $types[] = ['module' => 'acme', 'type' => new StackBlockType()];
        $types[] = ['module' => 'acme', 'type' => new ExampleBlockType()];
        $types[] = ['module' => 'acme', 'type' => new EveryFieldBlockType()];

        return new BlockTypeCatalogue($types);
    }
}
