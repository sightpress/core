<?php

declare(strict_types=1);

namespace SightPress\Core\Page\Provisioning;

use Psr\Clock\ClockInterface;
use SightPress\Core\Infrastructure\Container\Services;
use SightPress\Core\Page\PageContent;
use SightPress\Core\Page\PageEditor;
use SightPress\Core\Page\PageRedirects;
use SightPress\Core\Page\PageRepository;
use SightPress\Core\Rbac\Contract\PageState;
use SightPress\Core\Site\Contract\SiteProfile;
use SightPress\Core\Site\Contract\SiteProvisioning;
use SightPress\Core\Site\Contract\SiteSettings;

/**
 * Demo content, step 3 of 4: a published page with one block of every kind core has, using the demo media files,
 * and a published page under it written by the demo contributor; a published page for members only, a page in the
 * trash, a redirect (`/visit` → `/every-block`) and a page in each optional layout. The page with every block and the
 * page for members use placeholders (BL-6): site and page details, and the reader's first name for members. On a site
 * in several languages, these pages are copied into every other language and published there, so the demo has
 * translations (as "Translate from" starts them: to translate). Unless the site already lists some, it gets example
 * *Profiles on other sites*, so the page's links to social networks have something to show.
 * Shares `demo.page`, `demo.subpage` and `demo.members`.
 */
final readonly class DemoPages
{
    public const int PRIORITY = SiteProvisioning::DEMO - 20;

    /**
     * The demo site's profiles on other sites: example accounts, one per network, so each gets its icon.
     */
    public const array PROFILES = [
        'https://www.facebook.com/example',
        'https://www.instagram.com/example',
        'https://www.linkedin.com/company/example',
        'https://www.youtube.com/@example',
        'https://bsky.app/profile/example.bsky.social',
    ];

    public function __invoke(SiteProvisioning $event): void
    {
        if (!$event->demo) {
            return;
        }
        $editor = Services::get($event->services, PageEditor::class);
        $now = Services::get($event->services, ClockInterface::class)->now();
        $locale = $event->site->defaultLocale;
        $media = static fn (string $name): int => $event->shared('demo.' . $name) ?? throw new \LogicException(sprintf('The demo %s is missing.', $name));
        $text = static fn (string $html): array => ['type' => 'rich_text', 'version' => 1, 'data' => ['html' => $html]];
        $heading = static fn (string $title): array => ['type' => 'heading', 'version' => 1, 'data' => ['text' => $title, 'level' => 2]];
        $settings = Services::get($event->services, SiteSettings::class);
        if (SiteProfile::read($settings)->sameAs === []) {
            $settings->set(SiteProfile::SAME_AS, implode("\n", self::PROFILES));
            $event->report('Added example profiles on other sites, for the links to social networks.');
        }

        $page = $editor->create($locale, new PageContent(
            'Every kind of block',
            'every-block',
            'A demo page with one block of every kind, to try the site out.',
            'A demo page that shows every kind of block: text, quotes, lists, callouts, questions, pictures, a gallery, a video with captions, a recording with its transcript, a file, a table, a contact form, a list of pages, a map and a sign language video.',
            self::everyBlock($media, $event->admin->email),
        ), null, $event->adminId());
        $page->changeState(PageState::Published, $now);
        $subpage = $editor->create($locale, new PageContent(
            'A page under it',
            'under',
            'A demo page that sits under the page with every kind of block.',
            'A demo page that sits under the page with every kind of block.',
            [$text('<p>Pages can sit under other pages; their addresses follow.</p>')],
        ), $page, $event->shared('demo.contributor'));
        $subpage->changeState(PageState::Published, $now);
        $members = $editor->create($locale, new PageContent(
            'For members',
            'for-members',
            'A demo page that only people with an account can read, once they sign in.',
            'A demo page for members only.',
            [$text('<p>Welcome, {{ user.first_name | "member" }}. Only people with an account on {{ site.name }} can read this page, once they sign in.</p>')],
        ), null, $event->adminId());
        $members->setPublic(false, $now);
        $members->changeState(PageState::Published, $now);
        $old = $editor->create($locale, new PageContent(
            'Old news',
            'old-news',
            'A demo page in the trash: its address tells visitors it is gone.',
            'A demo page in the trash.',
            [$text('<p>This page is in the trash.</p>')],
        ), null, $event->adminId());
        $old->changeState(PageState::Trash, $now);
        $layouts = [];
        foreach (['landing' => 'A landing page', 'sidebar' => 'A page with a sidebar', 'full-width' => 'A full-width page'] as $layout => $title) {
            $layouts[$layout] = $editor->create($locale, new PageContent(
                $title,
                $layout . '-page',
                sprintf('A demo page in the %s layout.', $layout),
                sprintf('A demo page that shows the %s layout of the site\'s theme.', $layout),
                [...$layout === 'landing' ? [['type' => 'hero', 'version' => 1, 'data' => ['heading' => 'A hero that is the page’s title', 'lead' => 'The layout leaves out its own title.', 'layout' => 'text_only', 'heading_is_page_title' => true]]] : [], $heading('About this layout'), $text('<p>Themes that don\'t have this layout show this page in their standard one.</p>')],
            ), null, $event->adminId());
            $layouts[$layout]->setLayout($layout, $now);
            $layouts[$layout]->changeState(PageState::Published, $now);
        }
        Services::get($event->services, PageRepository::class)->flush();
        $translated = [];
        foreach ($event->site->locales as $other) {
            if ($other === $locale) {
                continue;
            }
            foreach ([$page, $subpage, $members, ...array_values($layouts)] as $demo) {
                $editor->translate($demo, $other, $locale, $event->adminId());
                $editor->publishTranslation($demo, $other, true, $event->adminId());
            }
            $translated[] = $other;
        }
        Services::get($event->services, PageRedirects::class)->add($locale, '/visit', '/every-block', $event->adminId());
        $event->share('demo.page', (int) $page->id());
        $event->share('demo.subpage', (int) $subpage->id());
        $event->share('demo.members', (int) $members->id());
        $event->report('Added the demo page "Every kind of block" (/every-block) and a page under it.');
        $event->report('Added a page for members only (/for-members), a page in the trash (/old-news) and a redirect from /visit to /every-block.');
        $event->report('Added a page in each of the landing, sidebar and full-width layouts.');
        if ($translated !== []) {
            $event->report(sprintf('Copied the demo pages into %s and published them there, to translate.', implode(', ', $translated)));
        }
    }
    /**
     * The blocks of the demo page with one block of every kind core has (also the page editors' round-trip fixture).
     *
     * @param \Closure(string): int $media the id of the demo media file with the name
     *
     * @return list<array{type: string, version: int, data: array<string, mixed>, styles?: array<string, string>}>
     */
    public static function everyBlock(\Closure $media, string $recipient): array
    {
        $text = static fn (string $html): array => ['type' => 'rich_text', 'version' => 1, 'data' => ['html' => $html]];
        $heading = static fn (string $title): array => ['type' => 'heading', 'version' => 1, 'data' => ['text' => $title, 'level' => 2]];

        return [
            $heading('Text'),
            $text('<p>A paragraph with <strong>strong</strong> and <em>emphasised</em> words, and <a href="/">a link to the home page</a>.</p><ul><li>A list</li><li>with two items</li></ul>'),
            $heading('A picture'),
            ['type' => 'image', 'version' => 1, 'data' => ['media' => $media('picture'), 'alt' => 'A test pattern: coloured bars, a gradient and circles.', 'caption' => 'The demo picture.']],
            $heading('A button'),
            ['type' => 'call_to_action', 'version' => 1, 'data' => ['text' => 'Go to the home page', 'url' => '/', 'style' => 'primary']],
            $heading('Buttons in a row'),
            ['type' => 'button_group', 'version' => 1, 'data' => ['buttons' => [['text' => 'Contact the demo office', 'url' => '/contact', 'style' => 'primary'], ['text' => 'About the demo', 'url' => '/about', 'style' => 'secondary']]]],
            ['type' => 'hero', 'version' => 1, 'data' => ['heading' => 'A picture beside a heading', 'lead' => 'It moves under the text when there isn’t room.', 'layout' => 'image_end', 'media' => $media('picture'), 'alt' => 'The test pattern, beside the text.']],
            ['type' => 'hero', 'version' => 1, 'data' => ['heading' => 'A picture behind a heading', 'lead' => 'The text is readable on any picture.', 'layout' => 'image_background', 'media' => $media('picture'), 'buttons' => [['text' => 'Go to the home page', 'url' => '/', 'style' => 'primary']]], 'styles' => ['width' => 'wide']],
            $heading('Contact details'),
            ['type' => 'contact_details', 'version' => 1, 'data' => ['opening_hours' => "Monday to Friday, 10:00 to 18:00\nSaturday, 10:00 to 16:00"]],
            ['type' => 'social_links', 'version' => 1, 'data' => ['colour' => 'brand', 'text' => 'hidden']],
            ['type' => 'social_links', 'version' => 1, 'data' => ['colour' => 'brand_badge', 'text' => 'visible'], 'styles' => ['background' => 'accent']],
            $heading('A quote'),
            ['type' => 'quote', 'version' => 1, 'data' => ['text' => 'I came in from the rain and stayed for the whole afternoon.', 'name' => 'Amina Yusuf', 'role' => 'Reader', 'source_text' => 'The visitors’ book', 'source_url' => '/about']],
            $heading('Lists'),
            ['type' => 'list', 'version' => 1, 'data' => ['style' => 'numbered', 'start' => 3, 'items' => [['text' => 'The third step'], ['text' => 'The fourth step']]]],
            ['type' => 'list', 'version' => 1, 'data' => ['style' => 'checklist', 'items' => [['text' => 'Open the site', 'done' => true], ['text' => 'Write the first page']]]],
            $heading('Callouts'),
            ['type' => 'callout', 'version' => 1, 'data' => ['kind' => 'info', 'html' => '<p>The demo content can be deleted at any time.</p>']],
            ['type' => 'callout', 'version' => 1, 'data' => ['kind' => 'tip', 'html' => '<p>Press <kbd>Tab</kbd> to reach <a href="/about">the next link</a>.</p>']],
            ['type' => 'callout', 'version' => 1, 'data' => ['kind' => 'warning', 'title' => 'The lift is closed', 'html' => '<p>Use the ramp by the car park.</p>']],
            ['type' => 'callout', 'version' => 1, 'data' => ['kind' => 'success', 'html' => '<p>Everything works.</p>']],
            $heading('An accordion'),
            ['type' => 'accordion', 'version' => 1, 'data' => ['items' => [
                ['title' => 'Getting here by bus', 'html' => '<p>Route 17 stops outside. See <a href="/contact">how to find us</a>.</p>'],
                ['title' => 'Getting here by car', 'html' => '<p>There are two wide parking spaces.</p>'],
            ]], 'styles' => ['background' => 'accent']],
            ['type' => 'divider', 'version' => 1, 'data' => []],
            $heading('Questions and answers'),
            ['type' => 'faq', 'version' => 1, 'data' => ['items' => [['question' => 'Can I bring my guide dog?', 'answer' => '<p>Yes, and there is a water bowl by the door.</p>']]]],
            ['type' => 'spacer', 'version' => 1, 'data' => ['size' => 'small']],
            $heading('Code'),
            ['type' => 'code', 'version' => 1, 'data' => ['caption' => 'Ask the site for a page as text.', 'line_numbers' => true, 'variants' => [
                ['language' => 'javascript', 'code' => "const page = await fetch('/every-block.md');\nconsole.log(await page.text()); // <style> is only text here", 'highlight_lines' => '2'],
                ['language' => 'php', 'code' => "<?php\n\necho file_get_contents('https://example.org/every-block.md');"],
                ['language' => 'bash', 'label' => 'cURL', 'code' => 'curl https://example.org/every-block.md'],
            ]]],
            ['type' => 'code', 'version' => 1, 'data' => ['variants' => [
                ['language' => 'shell-session', 'label' => 'Terminal', 'code' => "$ bin/sightpress site:list\ndemo  enabled\n$ bin/sightpress schedule:run", 'filename' => 'Terminal'],
                ['language' => 'php', 'code' => '$sites = $repository->all();'],
            ]]],
            $heading('Tables'),
            ['type' => 'table', 'version' => 1, 'data' => ['caption' => 'Opening hours', 'row_headings' => true, 'columns' => [['heading' => 'Day'], ['heading' => 'Opens', 'align' => 'end'], ['heading' => 'Closes', 'align' => 'end']], 'rows' => [
                ['cells' => [['html' => 'Monday to Friday'], ['html' => '10:00'], ['html' => '18:00']]],
                ['cells' => [['html' => 'Saturday'], ['html' => '10:00'], ['html' => '16:00']]],
                ['cells' => [['html' => 'Sunday'], ['html' => '<strong>Closed</strong>'], []]],
            ]], 'styles' => ['variant' => 'striped']],
            ['type' => 'table', 'version' => 1, 'data' => ['caption' => 'Rooms and what is in them', 'columns' => [['heading' => 'Room'], ['heading' => 'Floor', 'align' => 'center'], ['heading' => 'Seats', 'align' => 'end'], ['heading' => 'Step-free'], ['heading' => 'Hearing loop'], ['heading' => 'Screen'], ['heading' => 'Book it']], 'rows' => [
                ['cells' => [['html' => 'Reading room'], ['html' => 'Ground'], ['html' => '40'], ['html' => 'Yes'], ['html' => 'Yes'], ['html' => 'No'], ['html' => '<a href="/contact">Book the reading room</a>']]],
                ['cells' => [['html' => 'Study room'], ['html' => 'First'], ['html' => '8'], ['html' => 'Yes, by the lift'], ['html' => 'No'], ['html' => 'Yes'], ['html' => '<a href="/contact">Book the study room</a>']]],
            ]], 'styles' => ['variant' => 'compact']],
            $heading('Two columns'),
            ['type' => 'columns', 'version' => 1, 'data' => ['columns' => [
                ['blocks' => [$text('<p>The first column.</p>')]],
                ['blocks' => [$text('<p>The second column.</p>'), ['type' => 'table', 'version' => 1, 'data' => ['caption' => 'Prices', 'columns' => [['heading' => 'Ticket'], ['heading' => 'Price', 'align' => 'end']], 'rows' => [['cells' => [['html' => 'Adult'], ['html' => '£4']]], ['cells' => [['html' => 'Child'], ['html' => 'Free']]]]]]]],
            ]]],
            $heading('A gallery'),
            ['type' => 'gallery', 'version' => 1, 'data' => ['images' => [
                ['media' => $media('picture'), 'alt' => 'The test pattern again.'],
                ['media' => $media('picture'), 'decorative' => true],
            ], 'caption' => 'A gallery of two pictures.']],
            $heading('A video'),
            ['type' => 'video', 'version' => 1, 'data' => ['media' => $media('video'), 'title' => 'Test pattern with a tone', 'captions' => $media('captions')]],
            $heading('A recording'),
            ['type' => 'audio', 'version' => 1, 'data' => ['media' => $media('audio'), 'title' => 'A tone', 'transcript' => 'A single tone plays for two seconds. Nobody speaks.']],
            $heading('A file'),
            ['type' => 'file_download', 'version' => 1, 'data' => ['media' => $media('document'), 'text' => 'Opening hours']],
            $heading('A contact form'),
            ['type' => 'contact_form', 'version' => 1, 'data' => ['recipient' => $recipient, 'subject' => 'Message from the demo page']],
            $heading('A list of pages'),
            ['type' => 'page_list', 'version' => 1, 'data' => ['source' => 'pages_under_a_page', 'count' => 12, 'show_summaries' => true], 'styles' => ['variant' => 'cards']],
            $heading('A map'),
            ['type' => 'embed', 'version' => 1, 'data' => ['url' => 'https://www.openstreetmap.org/?mlat=51.5072&mlon=-0.1276#map=17/51.5072/-0.1276', 'title' => 'Map of the streets around the demo office']],
            $heading('Details that fill themselves in'),
            $text('<p>This page is “{{ page.title }}” on {{ site.name }}. Call {{ site.phone | "the number on the contact page" }} or write to {{ site.email | "the address on the contact page" }}: when the site’s details change, this text changes with them.</p>'),
            $heading('A sign language video'),
            ['type' => 'sign_language_video', 'version' => 1, 'data' => ['media' => $media('video'), 'title' => 'Test pattern, signed', 'sign_language' => 'british', 'captions' => $media('captions'), 'transcript' => 'A test pattern plays for two seconds. Nobody signs yet: this is where a signed version of the page would go.']],
        ];
    }
}
