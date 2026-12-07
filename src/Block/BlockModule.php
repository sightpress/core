<?php

declare(strict_types=1);

namespace SightPress\Core\Block;

use SightPress\Core\Block\Contract\BlockContexts;
use SightPress\Core\Block\Contract\MediaTexts;
use SightPress\Core\Block\Contract\BlockRenderer;
use SightPress\Core\Block\Contract\BlockValidator;
use SightPress\Core\Block\Contract\TextDetails;
use SightPress\Core\Block\Placeholder\CoreDetails;
use SightPress\Core\Block\Placeholder\Placeholders;
use SightPress\Core\Block\RichText\RichTextSanitizer;
use SightPress\Core\Block\Contract\BlockFinder;
use SightPress\Core\Block\Type\AccordionBlock;
use SightPress\Core\Block\Type\AudioBlock;
use SightPress\Core\Block\Type\CalloutBlock;
use SightPress\Core\Block\Type\DividerBlock;
use SightPress\Core\Block\Type\FaqBlock;
use SightPress\Core\Block\Type\ListBlock;
use SightPress\Core\Block\Type\QuoteBlock;
use SightPress\Core\Block\Type\SpacerBlock;
use SightPress\Core\Block\Type\TableBlock;
use SightPress\Core\Block\Type\ButtonGroupBlock;
use SightPress\Core\Block\Type\CallToActionBlock;
use SightPress\Core\Block\Type\ContactDetailsBlock;
use SightPress\Core\Block\Type\HeroBlock;
use SightPress\Core\Block\Type\SocialLinksBlock;
use SightPress\Core\Block\Social\SocialIcons;
use SightPress\Core\Block\Social\SocialLinks;
use SightPress\Core\Block\Code\CodeLanguages;
use SightPress\Core\Block\Code\TempestHighlighter;
use SightPress\Core\Block\Type\CodeBlock;
use SightPress\Core\Block\Type\ColumnsBlock;
use SightPress\Module\Privacy\CookieDeclaration;
use SightPress\Module\Privacy\StorageKind;
use SightPress\Module\Text\Message;
use SightPress\Core\Block\Type\EmbedBlock;
use SightPress\Core\Block\Type\FileDownloadBlock;
use SightPress\Core\Block\Type\GalleryBlock;
use SightPress\Core\Block\Type\HeadingBlock;
use SightPress\Core\Block\Type\ImageBlock;
use SightPress\Core\Block\Type\RichTextBlock;
use SightPress\Core\Block\Type\SignLanguageVideoBlock;
use SightPress\Core\Block\Type\VideoBlock;
use SightPress\Module\ModuleInterface;
use SightPress\Module\ModuleManifest;
use SightPress\Module\ModuleRegistrar;
use SightPress\Module\ModuleRequirement;

/**
 * Content blocks (ADR-0005): core's block types (heading, text, image, call to action, columns, gallery, video, audio,
 * file download, embed, sign language video, quote, list, callout, accordion, FAQ, divider, space, hero, buttons, contact details, social links, code), the
 * {@see BlockValidator} that checks blocks against their type's schema before they are stored, and the
 * {@see BlockRenderer} that turns them into HTML, Markdown and schema.org nodes. Other modules add block types
 * through the block type registrar. Always on.
 */
final class BlockModule implements ModuleInterface
{
    public const string ID = 'block';

    public function manifest(): ModuleManifest
    {
        return new ModuleManifest(
            self::ID,
            '0.1.0',
            [new ModuleRequirement('site', '^0.1'), new ModuleRequirement('media', '^0.1'), new ModuleRequirement('theme', '^0.1'), new ModuleRequirement('user', '^0.1')],
            required: true,
        );
    }

    public function register(ModuleRegistrar $registrar): void
    {
        foreach ([
            HeadingBlock::class, RichTextBlock::class, ImageBlock::class, CallToActionBlock::class, ColumnsBlock::class,
            GalleryBlock::class, VideoBlock::class, AudioBlock::class, FileDownloadBlock::class, EmbedBlock::class,
            SignLanguageVideoBlock::class, QuoteBlock::class, ListBlock::class, CalloutBlock::class, AccordionBlock::class,
            FaqBlock::class, DividerBlock::class, SpacerBlock::class, HeroBlock::class, ButtonGroupBlock::class,
            ContactDetailsBlock::class, SocialLinksBlock::class, CodeBlock::class, TableBlock::class,
        ] as $type) {
            $registrar->blockTypes()->add($type);
        }

        foreach (SocialIcons::all() as $icon) {
            $registrar->blockTypes()->addIcon($icon);
        }

        foreach (CodeLanguages::all() as $language) {
            $registrar->blockTypes()->addCodeLanguage($language);
        }
        $registrar->privacy()->addCookie(new CookieDeclaration(
            CodeBlock::STORAGE_KEY,
            new Message('Remembers which programming language you picked in a code example, so other examples show it too. It stays in your browser.'),
            365 * 86_400,
            true,
            storage: StorageKind::LocalStorage,
        ));

        $registrar->views()->add(self::ID, dirname(__DIR__, 2) . '/resources/views/block');

        $services = $registrar->services();
        // These read the site's settings, so each site builds its own.
        $services->autowire(ContactDetailsBlock::class);
        $services->autowire(SocialLinks::class);
        $services->autowire(SocialLinksBlock::class);
        $services->autowire(CodeBlock::class);
        // Its script's address carries the site's asset version, so it renders with the site's templates.
        $services->autowire(EmbedBlock::class);
        $services->autowire(TempestHighlighter::class);
        $services->autowire(RichTextSanitizer::class);
        $services->autowire(CoreDetails::class);
        $services->autowire(Placeholders::class);
        $services->autowire(Placeholders::class, TextDetails::class, public: true);
        $services->autowire(DefaultBlockRenderer::class);
        $services->autowire(DefaultBlockValidator::class, BlockValidator::class, public: true);
        $services->autowire(DefaultBlockRenderer::class, BlockRenderer::class, public: true);
        $services->autowire(SiteBlockContexts::class, BlockContexts::class, public: true);
        $services->autowire(MediaTexts::class, public: true);
        $services->autowire(DefaultBlockFinder::class, BlockFinder::class, public: true);
    }
}
