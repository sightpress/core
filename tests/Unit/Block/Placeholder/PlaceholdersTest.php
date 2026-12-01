<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Block\Placeholder;

use DI\ContainerBuilder;
use DateTimeImmutable;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use SightPress\Core\Block\Contract\InvalidBlocks;
use SightPress\Core\Block\Contract\PlaceholderPage;
use SightPress\Core\Block\DefaultBlockRenderer;
use SightPress\Core\Block\DefaultBlockValidator;
use SightPress\Core\Block\Placeholder\CoreDetails;
use SightPress\Core\Block\Placeholder\Detail;
use SightPress\Core\Block\Placeholder\DetailContext;
use SightPress\Core\Block\Placeholder\PlaceholderText;
use SightPress\Core\Block\Placeholder\Placeholders;
use SightPress\Core\Block\Placeholder\RichTextPlaceholders;
use SightPress\Core\Block\RichText\RichTextSanitizer;
use SightPress\Core\Block\SiteBlockContext;
use SightPress\Core\Block\SiteBlockContexts;
use SightPress\Core\Block\Type\FaqBlock;
use SightPress\Core\Content\PlaceholderCatalogue;
use SightPress\Core\Module\CoreModules;
use SightPress\Core\Module\ModuleLoader;
use SightPress\Core\Module\ModuleRegistry;
use SightPress\Core\Module\ModuleSelection;
use SightPress\Core\Site\Contract\SiteProfile;
use SightPress\Core\Tests\Support\BlockFixture;
use SightPress\Core\Tests\Support\Modules\DetailResolver;
use SightPress\Core\Tests\Support\PlainBlockContext;
use SightPress\Core\User\Entity\User;
use SightPress\Core\User\UserRepository;
use SightPress\Module\Placeholder\Placeholder;
use SightPress\Module\Placeholder\PlaceholderType;
use SightPress\Module\Text\Message as ModuleMessage;
use Symfony\Component\Validator\Validation;

#[CoversClass(UserRepository::class)]
#[CoversClass(Placeholders::class)]
#[CoversClass(PlaceholderText::class)]
#[CoversClass(RichTextPlaceholders::class)]
#[CoversClass(CoreDetails::class)]
#[CoversClass(Detail::class)]
#[CoversClass(DetailContext::class)]
#[CoversClass(PlaceholderPage::class)]
#[CoversClass(PlaceholderCatalogue::class)]
#[CoversClass(DefaultBlockRenderer::class)]
#[CoversClass(DefaultBlockValidator::class)]
#[CoversClass(SiteBlockContext::class)]
#[CoversClass(SiteBlockContexts::class)]
#[UsesNamespace('SightPress\Core')]
final class PlaceholdersTest extends TestCase
{
    private BlockFixture $fixture;

    private Placeholders $details;

    protected function setUp(): void
    {
        $this->fixture = new BlockFixture([new FaqBlock()]);
        $this->fixture->database->settings()->set(SiteProfile::NAME, 'River & <Room>');
        $this->fixture->database->settings()->set(SiteProfile::EMAIL, 'hello@example.org');
        $make = static fn (string $name, PlaceholderType $type = PlaceholderType::Text, bool $personal = false): array => ['module' => 'acme', 'placeholder' => new Placeholder($name, new ModuleMessage('Acme ' . $name), new ModuleMessage('About it.'), $type, $personal, DetailResolver::class)];
        $this->details = $this->fixture->details(new PlaceholderCatalogue([
            $make('acme.seats', PlaceholderType::Number), $make('acme.opens', PlaceholderType::DateTime), $make('acme.day', PlaceholderType::Date), $make('acme.map', PlaceholderType::Url),
            $make('acme.evil'), $make('acme.reader', personal: true), $make('acme.who'), $make('acme.fails'),
        ]));
    }

    public function testFillsInTextsWithFallbacks(): void
    {
        self::assertSame('© 2026 River & <Room>, call us', $this->fill('© {{ year }} {{site.name}}, {{ site.phone | "call us" }}'));
        self::assertSame(' {{ 1 + 2 }} {{ nothing.here }}', $this->fill('{{ site.phone }} {{ 1 + 2 }} {{ nothing.here }}'));
        self::assertSame('A page, 30 November 2026, https://demo.example', $this->fill('{{ page.title }}, {{ page.updated }}, {{ site.url }}'));
        self::assertSame('1,234', $this->fill('{{ acme.seats }}'));
        self::assertStringContainsString('24 Dec 2026', $this->fill('{{ acme.opens }}'));
        self::assertSame('1.234', $this->details->fill('{{ acme.seats }}', 'pt-BR', new PlaceholderPage('A')));
        self::assertSame('later', $this->fill('{{ acme.fails | "later" }}'), 'a module that fails');
        self::assertSame('hello@example.org, hello@example.org', $this->fill('{{ site.email }}, {{ site.email | "none" }}'));
        self::assertSame(',,', $this->fill('{{ site.legal_name }},{{ site.description }},{{ site.address }}'));
    }

    public function testEveryValueIsEscapedWhereItGoes(): void
    {
        $blocks = [
            ['type' => 'heading', 'version' => 1, 'data' => ['text' => '{{ acme.evil }}', 'level' => 2]],
            ['type' => 'rich_text', 'version' => 1, 'data' => ['html' => '<p>{{ acme.evil }} <a href="{{ acme.evil }}">a</a> <a href="/x?q={{ acme.evil }}">b</a> <code>{{ acme.evil }}</code></p>']],
            ['type' => 'call_to_action', 'version' => 1, 'data' => ['text' => 'Go', 'url' => '{{ acme.evil }}']],
        ];
        $html = $this->renderer()->html($blocks, $this->fixture->context());
        $markdown = $this->renderer()->markdown($blocks, $this->fixture->context());

        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('href="javascript:', $html);
        self::assertStringContainsString('<h2 class="block-heading">javascript:alert(1)//&quot;&gt;&lt;script&gt;', $html);
        self::assertStringContainsString('<a href="#">a</a>', $html);
        self::assertStringContainsString('<a href="/x?q=javascript%3Aalert%281%29%2F%2F%22%3E%3Cscript%3E', $html);
        self::assertStringContainsString('<code>{{ acme.evil }}</code>', $html, 'code is shown as it is');
        self::assertStringContainsString('<a class="button" href="#">Go</a>', $html);
        self::assertStringNotContainsString('](javascript:', $markdown);
        self::assertStringNotContainsString('<script', str_replace('\\<script', '', $markdown));
        self::assertStringNotContainsString('[x](y)', $markdown);
    }

    public function testLinks(): void
    {
        $this->fixture->database->settings()->set(SiteProfile::PHONE, '+44 20 7946-0018');
        $link = fn (string $url): string => $this->renderer()->markdown([['type' => 'call_to_action', 'version' => 1, 'data' => ['text' => 'Go', 'url' => $url]]], $this->fixture->context());

        self::assertSame('[Go](mailto:hello@example.org)', $link('mailto:{{ site.email }}'));
        self::assertSame('[Go](tel:+442079460018)', $link('tel:{{ site.phone }}'));
        self::assertSame('[Go](https://maps.example/a?b=c&d)', $link('{{ acme.map }}'));
        self::assertSame('[Go](https://demo.example/contact)', $link('{{ site.url }}/contact'));
        self::assertSame('[Go](https://demo.example/contact)', $link('{{ nothing.here | "/contact" }}'));
        self::assertSame('[Go](#)', $link('mailto:{{ site.legal_name }}'));
    }

    public function testSavingChecksTheNamesAndKeepsWhatIsWritten(): void
    {
        $validator = new DefaultBlockValidator($this->fixture->types, Validation::createValidator(), new RichTextSanitizer(), $this->fixture->media(), $this->details);
        $html = '<p>{{ site.phone | "call <b> us" }} {{ site.phone | "call us" }} <a href="mailto:{{ site.email }}">Write</a> <a href="{{ acme.map }}" onclick="x()">Map</a> <a href="tel:{{ site.phone | "1" }}">Call</a></p>';
        $saved = $validator->validate([
            ['type' => 'rich_text', 'version' => 1, 'data' => ['html' => str_replace('"call <b> us"', '"call"', str_replace('| "1" }}', '| &quot;1&quot; }}', $html))]],
            ['type' => 'call_to_action', 'version' => 1, 'data' => ['text' => 'Write to {{ site.name }}', 'url' => 'mailto:{{ site.email }}']],
            ['type' => 'call_to_action', 'version' => 1, 'data' => ['text' => 'Call', 'url' => 'tel:{{ site.phone }}']],
            ['type' => 'call_to_action', 'version' => 1, 'data' => ['text' => 'Map', 'url' => '{{ acme.map }}']],
            ['type' => 'call_to_action', 'version' => 1, 'data' => ['text' => 'Hi {{ user.first_name | "you" }}', 'url' => '/hello-{{ year }}']],
        ])->blocks;

        self::assertSame('<p>{{ site.phone | "call" }} {{ site.phone | "call us" }} <a href="mailto:{{ site.email }}">Write</a> <a href="{{ acme.map }}">Map</a> <a href="tel:{{ site.phone | &quot;1&quot; }}">Call</a></p>', $saved[0]['data']['html']);
        self::assertSame('mailto:{{ site.email }}', $saved[1]['data']['url']);
        self::assertSame($saved, $validator->validate($saved)->blocks, 'saving again changes nothing');
        try {
            $validator->validate([
                ['type' => 'heading', 'version' => 1, 'data' => ['text' => 'Fax {{ site.fax }}', 'level' => 2]],
                ['type' => 'rich_text', 'version' => 1, 'data' => ['html' => '<p><code>{{ any.thing }}</code> {{ Site.Name }}</p>']],
                ['type' => 'faq', 'version' => 1, 'data' => ['items' => [['question' => '{{ site.name | upper }}', 'answer' => '<p>A <a href="/{{ nope.no }}">b</a></p>']]]],
                ['type' => 'call_to_action', 'version' => 1, 'data' => ['text' => 'Go', 'url' => 'java{{ site.name }}:x']],
            ]);
            self::fail('Unknown details were saved.');
        } catch (InvalidBlocks $invalid) {
            self::assertSame(
                ['/0/data/text', '/1/data/html', '/2/data/items/0/answer', '/2/data/items/0/question', '/3/data/url'],
                (static function (array $pointers): array {
                    sort($pointers);

                    return $pointers;
                })(array_map(static fn ($violation): string => $violation->pointer, $invalid->violations)),
            );
            self::assertSame('{{ site.fax }} isn’t a known detail. Choose one with “Insert detail”, or write it in another way.', (string) $invalid->violations[0]->message);
        }
    }

    public function testPersonalDetailsNeedAReader(): void
    {
        $user = new User('ada@example.org', 'Ada', 'Lovelace', 'UTC', new DateTimeImmutable());
        new UserRepository($this->fixture->database->entityManager)->save($user);
        $type = $this->fixture->types->get('heading') ?? throw new LogicException();
        $show = fn (PlaceholderPage $page): mixed => $this->details->resolve($type, ['text' => '{{ user.first_name | "friend" }}, {{ user.display_name | "you" }}, {{ acme.reader | "someone" }}, {{ acme.who }}', 'level' => 2], 'en-GB', $page)['text'];

        self::assertSame('friend, you, someone, account nobody', $show(new PlaceholderPage('A')));
        self::assertSame('Ada, Ada, account ' . $user->id() . ' in en-GB, account nobody', $show(new PlaceholderPage('A', null, $user->id())));
        self::assertSame('friend, you, account 999 in en-GB, account nobody', $show(new PlaceholderPage('A', null, 999)));
        self::assertSame('friend', $this->details->fill('{{ user.first_name | "friend" }}', 'en-GB', new PlaceholderPage('A', null, $user->id())), 'never outside blocks');
        self::assertSame('{{ user.first_name }}', $this->details->unknownIn('Hi {{ user.first_name }}'));
        self::assertNull($this->details->unknownIn('{{ site.name }}'));
    }

    public function testFindsPersonalDetailsAlsoInColumns(): void
    {
        $heading = static fn (string $text): array => ['type' => 'heading', 'version' => 1, 'data' => ['text' => $text, 'level' => 2]];
        $columns = static fn (array $block): array => ['type' => 'columns', 'version' => 1, 'data' => ['columns' => [['blocks' => [$block]], ['blocks' => []]]]];

        self::assertTrue($this->details->personalIn([$heading('{{ user.first_name }}')]));
        self::assertTrue($this->details->personalIn([$columns($heading('{{ acme.reader }}'))]));
        self::assertTrue($this->details->personalIn([['type' => 'rich_text', 'data' => ['html' => '<p>{{ user.display_name }}</p>']]]));
        self::assertFalse($this->details->personalIn([$columns($heading('{{ site.name }}')), ['type' => 'gone', 'data' => []], 'junk']));
        self::assertTrue($this->details->offeredIn('hero'));
        self::assertFalse($this->details->offeredIn('code'));
    }

    public function testWarnsAboutWhatWillShowNothing(): void
    {
        $gaps = function (array $block, bool $public = true): array {
            /** @var array{type: string, data: array<string, mixed>} $block */
            return array_map(static fn (array $gap): array => [$gap['pointer'], (string) $gap['message']], $this->details->gaps($block, 'en-GB', new PlaceholderPage('A'), $public));
        };
        $heading = static fn (string $text): array => ['type' => 'heading', 'data' => ['text' => $text]];

        self::assertSame([['/text', '“Contact phone number” isn’t set, so the text will show nothing.']], $gaps($heading('{{ site.phone }} {{ site.phone | "x" }} {{ site.name }} {{ un.known }}')));
        self::assertSame([['/text', '“First name of the reader” is only shown on pages for members only, so here the text will show nothing. Add a fallback, such as {{ user.first_name | "friend" }}.']], $gaps($heading('{{ user.first_name }}')));
        self::assertSame([], $gaps($heading('{{ user.first_name }}'), false));
        self::assertSame([['/text', '“Acme acme.day” isn’t set, so the text will show nothing.']], $gaps($heading('{{ acme.day }}')));
        self::assertSame([['/columns/0/blocks/0/data/text', '“Contact phone number” isn’t set, so the text will show nothing.']], $gaps(['type' => 'columns', 'data' => ['columns' => [['blocks' => [['version' => 1] + $heading('{{ site.phone }}')]], ['blocks' => []]]]]));
        self::assertSame([], $gaps(['type' => 'gone', 'data' => []]));
    }

    public function testOffersEveryDetailWithItsValue(): void
    {
        $choices = array_column($this->details->choices('en-GB', new PlaceholderPage('A page')), null, 'name');

        self::assertSame('River & <Room>', $choices['site.name']['value']);
        self::assertSame('A page', $choices['page.title']['value']);
        self::assertSame([null, true], [$choices['user.first_name']['value'], $choices['user.first_name']['personal']]);
        self::assertSame(['Acme acme.seats', 'About it.', '1,234'], [$choices['acme.seats']['label'], $choices['acme.seats']['description'], $choices['acme.seats']['value']]);
    }

    public function testResolversAreBuiltOnceFromTheSite(): void
    {
        $placeholder = new Placeholder('acme.seats', new ModuleMessage('Seats'), new ModuleMessage('Seats.'), PlaceholderType::Number, false, DetailResolver::class);
        $registry = ModuleRegistry::register(new ModuleLoader('0.2.0')->catalogue(CoreModules::candidates())->resolve(new ModuleSelection()));
        $registry->addPlaceholder('acme', $placeholder);
        $catalogue = PlaceholderCatalogue::fromRegistry($registry, new ContainerBuilder()->build());

        self::assertSame(['acme.seats'], array_keys($catalogue->all()));
        self::assertSame($catalogue->resolver($placeholder), $catalogue->resolver($placeholder));
        $wrong = new PlaceholderCatalogue([['module' => 'acme', 'placeholder' => $placeholder]], static fn (): \stdClass => new \stdClass());
        self::assertSame('none', $this->fixture->details($wrong)->fill('{{ acme.seats | "none" }}', 'en-GB', new PlaceholderPage('A')));
        self::assertSame('en-GB', new DetailContext('', null)->locale());
    }

    public function testPlainContextsOfModulesGetNoPage(): void
    {
        self::assertSame('<h2 class="block-heading">[]</h2>', $this->renderer()->html([['type' => 'heading', 'version' => 1, 'data' => ['text' => '[{{ page.title }}]', 'level' => 2]]], new PlainBlockContext()));
        self::assertSame('<h2 class="block-heading">[A]</h2>', $this->renderer()->html([['type' => 'heading', 'version' => 1, 'data' => ['text' => '[{{ page.title }}]', 'level' => 2]]], $this->fixture->contexts()->create('en-GB', 'https://demo.example', null, new PlaceholderPage('A'))));
    }

    private function fill(string $text): string
    {
        return $this->details->fill($text, 'en-GB', new PlaceholderPage('A page', new DateTimeImmutable('2026-11-30 12:00:00 UTC')));
    }

    private function renderer(): DefaultBlockRenderer
    {
        return new DefaultBlockRenderer($this->fixture->types, $this->details);
    }
}
