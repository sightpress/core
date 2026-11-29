<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Export;

use DateTimeImmutable;
use Psr\Http\Message\ServerRequestInterface;
use SightPress\Core\Infrastructure\Privacy\ZipWriter;
use SightPress\Core\Privacy\Contract\PersonalDataInventory;
use SightPress\Core\Privacy\Contract\PrivacyText;
use SightPress\Core\Template\TemplateRenderer;
use SightPress\Core\Tenant\Site;
use SightPress\Module\Privacy\UserRef;

/**
 * *Download your data* (GD-3): asks every provider of the modules that are on for the person's records and writes
 * them into a ZIP: `data.json` (for machines, to take the data elsewhere) and `data.html` (an accessible page that
 * opens offline, in the person's language). Only the person's own data, never someone else's.
 */
final readonly class ExportBuilder
{
    public function __construct(
        private PersonalDataInventory $inventory,
        private TemplateRenderer $templates,
        private PrivacyText $text,
        private Site $site,
    ) {
    }

    /**
     * @param ServerRequestInterface $request carries the viewer whose language the page is in
     *
     * @return string the ZIP file
     */
    public function build(UserRef $user, ServerRequestInterface $request, DateTimeImmutable $now): string
    {
        $locale = $this->text->locale($request);
        $sets = [];
        foreach ($this->inventory->providers() as $key => $provider) {
            $set = $provider->describe();
            $records = [];
            foreach ($provider->export($user) as $record) {
                $records[] = $record;
            }
            $sets[$key] = [
                'label' => $this->text->translate($set->label, $locale),
                'purpose' => $this->text->translate($set->purpose, $locale),
                'records' => $records,
            ];
        }
        $json = json_encode([
            'site' => $this->site->name,
            'generated_at' => $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'data' => $sets,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $html = $this->templates->render($request, '@privacy/export/data.html.twig', [
            'site_name' => $this->site->name,
            'generated_at' => $now,
            'sets' => array_map(static fn (array $set): array => ['records' => array_map(
                static fn (array $record): array => array_map(self::text(...), $record),
                $set['records'],
            )] + $set, $sets),
        ]);
        $zip = new ZipWriter();
        $zip->add('data.json', $json . "\n", $now);
        $zip->add('data.html', $html, $now);

        return $zip->bytes();
    }

    /**
     * A record's value as text for `data.html`: lists and nested records as JSON.
     */
    public static function text(mixed $value): string
    {
        return match (true) {
            $value === null => '—',
            is_bool($value) => $value ? 'yes' : 'no',
            is_scalar($value) => (string) $value,
            default => (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        };
    }
}
