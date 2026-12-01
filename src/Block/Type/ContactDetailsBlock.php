<?php

declare(strict_types=1);

namespace SightPress\Core\Block\Type;

use SightPress\Core\Block\Html;
use SightPress\Core\Site\Contract\SiteProfile;
use SightPress\Core\Site\Contract\SiteSettings;
use SightPress\Core\Template\Message;
use SightPress\Core\Template\Translations;
use SightPress\Core\Tenant\Site;
use SightPress\Module\Block\BlockContext;
use SightPress\Module\Block\BlockOption;
use SightPress\Module\Block\BlockStyles;
use SightPress\Module\Block\StyledBlockType;

/**
 * How to reach the site's owner, taken from the site settings (name, address, phone, email) so nothing is typed twice
 * and a change there shows on every page, with opening hours written in the block. Details the settings don't have, or
 * the editor left out, aren't shown.
 */
final readonly class ContactDetailsBlock implements StyledBlockType
{
    public function __construct(
        private Site $site,
        private SiteSettings $settings,
        private Translations $translations,
    ) {
    }

    public function name(): string
    {
        return 'contact_details';
    }

    public function label(): string
    {
        return 'Contact details';
    }

    public function version(): int
    {
        return 1;
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'hide_name' => ['title' => 'Leave out the name', 'description' => 'The name, address, phone number and email address come from the site settings.', 'type' => 'boolean'],
                'hide_address' => ['title' => 'Leave out the address', 'type' => 'boolean'],
                'hide_phone' => ['title' => 'Leave out the phone number', 'type' => 'boolean'],
                'hide_email' => ['title' => 'Leave out the email address', 'type' => 'boolean'],
                'opening_hours' => ['title' => 'Opening hours', 'description' => 'One line for each day or group of days, for example "Monday to Friday, 10:00 to 18:00".', 'type' => 'string', 'maxLength' => 1000],
            ],
        ];
    }

    public function styles(): BlockStyles
    {
        return new BlockStyles([], [BlockOption::Background, BlockOption::Width, BlockOption::Spacing]);
    }

    public function upgradeData(int $fromVersion, array $data): array
    {
        return $data;
    }

    public function render(array $data, BlockContext $context): string
    {
        $details = $this->details($data);
        $html = '';
        if ($details['name'] !== '') {
            $html .= '<p class="block-contact-details__name">' . Html::e($details['name']) . '</p>';
        }
        if ($details['address'] !== '') {
            $html .= '<p>' . self::lines($details['address']) . '</p>';
        }
        if ($details['phone'] !== '') {
            $html .= '<p>' . Html::e($this->word(new Message('Phone:'), $context)) . ' <a href="tel:' . Html::e(self::tel($details['phone'])) . '">' . Html::e($details['phone']) . '</a></p>';
        }
        if ($details['email'] !== '') {
            $html .= '<p>' . Html::e($this->word(new Message('Email:'), $context)) . ' <a href="mailto:' . Html::e($details['email']) . '">' . Html::e($details['email']) . '</a></p>';
        }
        $html = $html === '' ? '' : '<address>' . $html . '</address>';
        if ($details['hours'] !== '') {
            $html .= '<p class="block-contact-details__hours"><strong>' . Html::e($this->word(new Message('Opening hours:'), $context)) . '</strong><br>' . self::lines($details['hours']) . '</p>';
        }

        return $html === '' ? '' : '<div class="block-contact-details">' . $html . '</div>';
    }

    public function renderMarkdown(array $data, BlockContext $context): string
    {
        $details = $this->details($data);
        $lines = [
            $details['name'] === '' ? '' : '**' . Html::markdown($details['name']) . '**',
            self::markdownLines($details['address']),
            $details['phone'] === '' ? '' : $this->word(new Message('Phone:'), $context) . ' [' . Html::markdown($details['phone']) . '](tel:' . self::tel($details['phone']) . ')',
            $details['email'] === '' ? '' : $this->word(new Message('Email:'), $context) . ' [' . Html::markdown($details['email']) . '](mailto:' . $details['email'] . ')',
            $details['hours'] === '' ? '' : '**' . $this->word(new Message('Opening hours:'), $context) . "**\\\n" . self::markdownLines($details['hours']),
        ];

        return implode("\n\n", array_filter($lines, static fn (string $line): bool => $line !== ''));
    }

    public function structuredData(array $data, BlockContext $context): ?array
    {
        return null;
    }

    public function a11yRules(): array
    {
        return [];
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array{name: string, address: string, phone: string, email: string, hours: string}
     */
    private function details(array $data): array
    {
        $profile = SiteProfile::read($this->settings);
        $shown = static fn (string $key, ?string $value): string => ($data['hide_' . $key] ?? false) === true ? '' : (string) $value;

        return [
            'name' => $shown('name', $profile->legalName ?? $this->settings->get(SiteProfile::NAME) ?? $this->site->name),
            'address' => $shown('address', $profile->address),
            'phone' => $shown('phone', $profile->phone),
            'email' => $shown('email', $profile->email),
            'hours' => trim(Html::text($data, 'opening_hours')),
        ];
    }

    private static function tel(string $phone): string
    {
        return (string) preg_replace('/[^0-9+]/', '', $phone);
    }

    private static function lines(string $text): string
    {
        return implode('<br>', array_map(static fn (string $line): string => Html::e(trim($line)), SiteProfile::lines(trim($text))));
    }

    private static function markdownLines(string $text): string
    {
        return implode("\\\n", array_map(Html::markdown(...), SiteProfile::lines(trim($text))));
    }

    private function word(Message $message, BlockContext $context): string
    {
        return $this->translations->translate($message, [], $context->locale());
    }
}
