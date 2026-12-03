<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Contract;

/**
 * The words of block schemas that core gives a meaning to, for modules that read schemas (the page editor builds
 * its fields from them) or write them. A block type's JSON Schema may use `format` with one of these values, and
 * `contentMediaType` {@see HTML} for rich text, with `format` {@see FORMAT_INLINE} for rich text that stays inside one
 * line of a paragraph (a table cell). `title` names a field for editors and `description` explains it.
 */
final class BlockSchema
{
    /** A link: an address on the site (`/contact`) or a full web address. */
    public const string FORMAT_LINK = 'link';

    public const string FORMAT_EMAIL = 'email';

    /** Code: text kept exactly as it is, with no control characters but tabs and line breaks. */
    public const string FORMAT_CODE = 'code';

    /** The id of any file in the media library. */
    public const string FORMAT_MEDIA = 'media';

    /** The id of a picture in the media library. */
    public const string FORMAT_IMAGE = 'media-image';

    public const string FORMAT_VIDEO = 'media-video';

    public const string FORMAT_AUDIO = 'media-audio';

    public const string FORMAT_DOCUMENT = 'media-document';

    /** The id of a WebVTT captions file (`text/vtt`) in the media library. */
    public const string FORMAT_CAPTIONS = 'media-captions';

    /** Formats of media library ids. */
    public const array MEDIA_FORMATS = [
        self::FORMAT_MEDIA, self::FORMAT_IMAGE, self::FORMAT_VIDEO, self::FORMAT_AUDIO, self::FORMAT_DOCUMENT,
        self::FORMAT_CAPTIONS,
    ];

    /**
     * Inline rich text, only with `contentMediaType` {@see HTML}: emphasis, links, abbreviations, code, line breaks,
     * `lang` and colours, but no paragraphs, lists, headings, quotes or pictures. Their text is kept and the elements
     * are taken away when it is saved (ADR-0093).
     */
    public const string FORMAT_INLINE = 'inline';

    /** `contentMediaType` of rich text, cleaned with an allow-list when it is saved. */
    public const string HTML = 'text/html';
}
