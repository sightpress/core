<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Http;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use SightPress\Core\Admin\Contract\AdminScreens;
use SightPress\Core\Page\Contract\ProposedText;
use SightPress\Core\Page\Contract\StarterContent;
use SightPress\Core\Privacy\Contract\PolicyPage;
use SightPress\Core\Privacy\Policy\PolicyReview;
use SightPress\Core\Privacy\Policy\PolicyText;
use SightPress\Core\Privacy\PrivacyModule;
use SightPress\Core\Rbac\Contract\Actor;
use SightPress\Core\Template\LanguageName;
use SightPress\Core\Template\Message;
use SightPress\Core\Tenant\Site;
use SightPress\Module\Event\SettingsChanged;
use Slim\Exception\HttpForbiddenException;

/**
 * *Settings → Privacy → Privacy Policy* (`/admin/settings/privacy/policy`, GD-5): what changed since the policy was last
 * checked, the text made from what the site keeps now, in each language, and two ways on: put that text in the page's
 * history to compare and open it in the editor, or say that the policy is right as it is. Neither changes the page.
 *
 * POST `op=propose|accept`.
 */
final readonly class PolicyHandler implements RequestHandlerInterface
{
    public const string PATH = '/admin/settings/privacy/policy';

    /** Either is enough. */
    public const array PERMISSIONS = [PrivacyModule::MANAGE, 'settings.manage'];

    public function __construct(
        private AdminScreens $screens,
        private PolicyPage $page,
        private PolicyText $text,
        private PolicyReview $review,
        private ProposedText $proposals,
        private StarterContent $starter,
        private EventDispatcherInterface $events,
        private Site $site,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = Actor::fromRequest($request);
        if (!array_any(self::PERMISSIONS, $actor->has(...))) {
            throw new HttpForbiddenException($request);
        }
        $id = $this->page->id();
        $locales = $id === null ? [] : array_values(array_intersect($this->site->locales, $this->proposals->locales($id)));
        $texts = [];
        foreach ($locales === [] ? [$this->site->defaultLocale] : $locales as $locale) {
            $texts[$locale] = $this->text->html($locale, $this->starter->addressOf('contact', $locale));
        }
        if ($request->getMethod() === 'POST') {
            $body = $request->getParsedBody();
            $op = is_array($body) ? $body['op'] ?? null : null;

            return $op === 'propose' && $id !== null && $locales !== [] ? $this->propose($request, $actor, $id, $texts) : $this->accept($request, $actor, $op === 'accept');
        }

        return $this->screens->render($request, '@privacy/policy-review.html.twig', [
            'changes' => $this->review->changes(),
            'page_path' => $locales === [] ? null : '/admin/pages/' . $id,
            'may_propose' => $id !== null && $this->proposals->mayPropose($actor, $id),
            'texts' => array_map(static fn (string $locale, string $html): array => ['locale' => $locale, 'language' => new LanguageName($locale), 'html' => $html], array_keys($texts), $texts),
            'action' => self::PATH,
            'settings_path' => PrivacySettingsHandler::PATH,
        ]);
    }

    /**
     * @param array<string, string> $texts
     */
    private function propose(ServerRequestInterface $request, Actor $actor, int $id, array $texts): ResponseInterface
    {
        if (!$this->proposals->mayPropose($actor, $id)) {
            throw new HttpForbiddenException($request, 'You can’t change this page now.');
        }
        $version = $this->proposals->propose($id, $texts, $actor->userId);

        return $this->screens->redirect($request, sprintf('/admin/pages/%d/revisions/%d', $id, (int) $version) . (isset($texts[$this->site->defaultLocale]) ? '' : '?locale=' . rawurlencode((string) array_key_first($texts))), new Message('The new text is version {version} of the page. Visitors don’t see it: compare it here, then open it in the editor to use it.', ['version' => (string) $version]));
    }

    private function accept(ServerRequestInterface $request, Actor $actor, bool $accept): ResponseInterface
    {
        if ($accept) {
            $this->review->accept();
            $this->events->dispatch(new SettingsChanged([PolicyReview::SETTING], $actor->userId));
        }

        return $this->screens->redirect($request, self::PATH, $accept ? new Message('Thank you. You’ll be told when what the site keeps changes again.') : new Message('Nothing was changed.'));
    }
}
