<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Policy;

use SightPress\Core\Template\Message;
use SightPress\Core\Template\Translations;
use SightPress\Module\Dashboard\DashboardContext;
use SightPress\Module\Dashboard\DashboardWidget;

/**
 * "The Privacy Policy needs a review" on the dashboard (GD-5), with what changed; nothing while there is nothing to say.
 */
final readonly class PolicyWidget implements DashboardWidget
{
    public function __construct(
        private PolicyReview $review,
        private Translations $translations,
    ) {
    }

    public function id(): string
    {
        return 'privacy.policy';
    }

    public function title(): string
    {
        return new Message('The Privacy Policy needs a review')->text;
    }

    public function permission(): string
    {
        return 'settings.manage';
    }

    public function position(): int
    {
        return 5;
    }

    public function render(DashboardContext $context): string
    {
        $changes = $this->review->changes();
        if ($changes === []) {
            return '';
        }
        $text = fn (Message $message): string => htmlspecialchars($this->translations->translate($message, [], $context->locale()), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        $items = implode('', array_map(static fn (Message $change): string => '<li>' . $text($change) . '</li>', $changes));

        return sprintf(
            '<p>%s</p><ul>%s</ul><p><a href="%s">%s</a></p>',
            $text(new Message('What this site keeps about people has changed since the policy was last checked. The page doesn’t change by itself.')),
            $items,
            htmlspecialchars($context->url('privacy.policy'), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            $text(new Message('Review the Privacy Policy')),
        );
    }
}
