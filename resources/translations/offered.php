<?php

/**
 * The interface languages people can choose. A region is added here once a fluent speaker has reviewed all of its
 * texts (`bin/sightpress-translations translations:check --report` shows 100% final for the region's file and its
 * language's). The others stay in the package as drafts; `admin.draft_languages` in `config/tenant.php` shows them to
 * reviewers.
 */

declare(strict_types=1);

return [
    'de-AT',
    'de-CH',
    'de-DE',
    'en-AU',
    'en-CA',
    'en-GB',
    'en-IE',
    'en-NZ',
    'en-US',
    'es-419',
    'es-AR',
    'es-ES',
    'es-MX',
    'es-US',
    'fr-BE',
    'fr-CA',
    'fr-CH',
    'fr-FR',
    'it-CH',
    'it-IT',
    'pt-BR',
    'pt-PT',
];
