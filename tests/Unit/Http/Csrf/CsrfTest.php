<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Http\Csrf;

use LogicException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use SightPress\Core\Http\Csrf\CsrfMiddleware;
use SightPress\Core\Http\Csrf\CsrfToken;
use SightPress\Core\Http\Csrf\CsrfTokenMismatchException;
use SightPress\Core\Http\Csrf\CsrfTokens;
use SightPress\Core\Http\Csrf\FormTokens;
use SightPress\Core\Http\Session\Session;
use SightPress\Core\Tenant\SiteContext;
use SightPress\Core\Tests\Support\ArrayContainer;
use SightPress\Core\Tests\Support\CallbackHandler;
use SightPress\Core\Tests\Support\FixedClock;
use SightPress\Core\Tests\Support\SiteFixture;

#[CoversClass(CsrfMiddleware::class)]
#[CoversClass(CsrfTokens::class)]
#[CoversClass(CsrfToken::class)]
#[CoversClass(FormTokens::class)]
#[UsesClass(Session::class)]
#[UsesNamespace('SightPress\Core\Tenant')]
#[UsesClass(\SightPress\Core\Infrastructure\Crypto\SecretBox::class)]
final class CsrfTest extends TestCase
{
    private FixedClock $clock;

    private FormTokens $forms;

    protected function setUp(): void
    {
        $this->clock = new FixedClock();
        $this->forms = new FormTokens(SiteFixture::SECRET, $this->clock);
    }

    public function testAPublicFormIsAcceptedWithItsSignedTokenAndNoSession(): void
    {
        $session = new Session();
        $token = '';
        $this->send(new ServerRequest('GET', '/contact'), $session, static function (CsrfTokens $tokens) use (&$token): void {
            self::assertFalse($tokens->used());
            $token = $tokens->formToken('contact-1');
            self::assertFalse($tokens->used(), 'a signed token is the same for everyone: the page may be cached');
        });

        $handled = 0;
        foreach ([[], ['Sec-Fetch-Site' => 'same-origin', 'Origin' => 'null'], ['Sec-Fetch-Site' => 'none'], ['Origin' => 'https://EXAMPLE.org']] as $headers) {
            $this->send($this->publicForm($token, headers: $headers), $session, static function () use (&$handled): void {
                ++$handled;
            });
        }

        self::assertSame(4, $handled);
        self::assertSame([], $session->all());
    }

    public function testAPublicFormIsRefusedFromAnotherSiteOrWithoutAValidToken(): void
    {
        $token = $this->forms->issue('', 'contact-1');
        $session = new Session();
        $sessionToken = $this->tokenFor($session);
        $refused = [
            'another site, by its origin' => $this->publicForm($token, headers: ['Origin' => 'https://evil.example']),
            'a hidden origin' => $this->publicForm($token, headers: ['Origin' => 'null']),
            'another site' => $this->publicForm($token, headers: ['Sec-Fetch-Site' => 'cross-site', 'Origin' => 'https://example.org']),
            'a sibling domain' => $this->publicForm($token, headers: ['Sec-Fetch-Site' => 'same-site']),
            'another form' => $this->publicForm($token, 'contact-2'),
            'a forged token' => $this->publicForm(substr($token, 0, -1) . ($token[-1] === 'A' ? 'B' : 'A')),
            'no token' => $this->publicForm(''),
            'no form' => new ServerRequest('POST', 'https://example.org/contact-form'),
            'lists' => new ServerRequest('POST', 'https://example.org/contact-form')->withParsedBody(['form' => ['contact-1'], 'form_token' => [$token]]),
            'the token of another site' => $this->publicForm($token)->withAttribute(SiteContext::class, new SiteContext(SiteFixture::site(), new ArrayContainer())),
            'a token from the session' => new ServerRequest('POST', 'https://example.org/contact-form')->withParsedBody([$sessionToken->nameKey => $sessionToken->name, $sessionToken->valueKey => $sessionToken->value]),
            'a method forms can not send' => new ServerRequest('PUT', 'https://example.org/contact-form')->withParsedBody(['form' => 'contact-1', 'form_token' => $token]),
            'an address that keeps the session token' => new ServerRequest('POST', 'https://example.org/admin')->withParsedBody(['form' => 'contact-1', 'form_token' => $token]),
        ];
        foreach ($refused as $why => $request) {
            try {
                $this->send($request, $session, static fn () => self::fail($why));
                self::fail('Accepted: ' . $why);
            } catch (CsrfTokenMismatchException $exception) {
                self::assertSame(403, $exception->getCode(), $why);
            }
        }
    }

    public function testASignedTokenWorksForADayAndOnlyWithTheSameSecret(): void
    {
        $token = $this->forms->issue('site', 'contact-1');
        $this->clock->advance(86_400);
        self::assertTrue($this->forms->verifies('site', 'contact-1', $token));
        self::assertNotSame($token, $this->forms->issue('site', 'contact-1'));
        $this->clock->advance(FormTokens::LIFETIME);
        self::assertFalse($this->forms->verifies('site', 'contact-1', $token));

        $ahead = $this->forms->issue('site', 'contact-1');
        $this->clock->advance(-300);
        self::assertTrue($this->forms->verifies('site', 'contact-1', $ahead), 'the other server\'s clock is a little ahead');
        $this->clock->advance(-900);
        self::assertFalse($this->forms->verifies('site', 'contact-1', $ahead), 'it is from the future');
        $this->clock->advance(1200);

        self::assertTrue($this->forms->verifies('site', 'contact-1', $ahead));
        self::assertFalse($this->forms->verifies('site', 'contact-1', $ahead . "\n"));
        self::assertFalse(new FormTokens(str_repeat('x', 32), $this->clock)->verifies('site', 'contact-1', $ahead));
        $none = new FormTokens(null, $this->clock);
        self::assertFalse($none->verifies('site', 'contact-1', $none->issue('site', 'contact-1')));
    }

    /**
     * @param array<string, string> $headers
     */
    private function publicForm(string $token, string $form = 'contact-1', array $headers = []): ServerRequestInterface
    {
        return new ServerRequest('POST', 'https://example.org/contact-form', $headers)->withParsedBody(['form' => $form, 'form_token' => $token]);
    }

    public function testReadingAPageStartsNoSession(): void
    {
        $session = new Session();

        $this->send(new ServerRequest('GET', '/'), $session);

        self::assertSame([], $session->all());
    }

    public function testAFormTokenIsStoredInTheSessionAndReusedOnThePage(): void
    {
        $session = new Session();
        $token = null;

        $this->send(new ServerRequest('GET', '/form'), $session, static function (CsrfTokens $tokens) use (&$token): void {
            $token = $tokens->token();
            self::assertSame($token, $tokens->token());
        });

        self::assertInstanceOf(CsrfToken::class, $token);
        self::assertSame(['csrf_name', 'csrf_value'], [$token->nameKey, $token->valueKey]);
        self::assertStringStartsWith('csrf', $token->name);
        self::assertArrayHasKey($token->name, (array) $session->get(CsrfTokens::SESSION_KEY));
    }

    public function testAFormWithAValidTokenIsAcceptedAndTheTokenStaysValid(): void
    {
        $session = new Session();
        $token = $this->tokenFor($session);
        $handled = 0;

        foreach ([1, 2] as $attempt) {
            $this->send($this->post($token), $session, static function () use (&$handled): void {
                ++$handled;
            });
        }

        self::assertSame(2, $handled);
    }

    public function testTheTextMessageWebhookChecksItsOwnSignatureInstead(): void
    {
        $response = $this->send(new ServerRequest('POST', 'https://example.org/_sms/webhook'), new Session(), static fn (): null => null);

        self::assertSame(200, $response->getStatusCode());
    }

    public function testAFormWithoutAValidTokenIsRefused(): void
    {
        $session = new Session();
        $token = $this->tokenFor($session);
        $forged = new CsrfToken($token->nameKey, $token->name, $token->valueKey, base64_encode(str_repeat('x', 64)));

        foreach ([new ServerRequest('DELETE', '/pages/1'), $this->post($forged)] as $request) {
            try {
                $this->send($request, $session, static fn () => self::fail('The handler ran.'));
                self::fail('The request was accepted.');
            } catch (CsrfTokenMismatchException $exception) {
                self::assertSame(403, $exception->getCode());
            }
        }
    }

    public function testARequestWithoutAFormSendsTheTokenInHeaders(): void
    {
        $session = new Session();
        $token = $this->tokenFor($session);
        $handled = 0;

        $this->send(
            new ServerRequest('PATCH', '/uploads/1', [CsrfMiddleware::NAME_HEADER => $token->name, CsrfMiddleware::VALUE_HEADER => $token->value]),
            $session,
            static function () use (&$handled): void {
                ++$handled;
            },
        );
        self::assertSame(1, $handled);

        $this->expectException(CsrfTokenMismatchException::class);
        $this->send(new ServerRequest('PATCH', '/uploads/1', [CsrfMiddleware::NAME_HEADER => $token->name, CsrfMiddleware::VALUE_HEADER => 'forged']), $session);
    }

    public function testTokensComeFromTheRequest(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('There are no CSRF tokens: the CSRF middleware must run before this code.');

        CsrfTokens::fromRequest(new ServerRequest('GET', '/'));
    }

    private function tokenFor(Session $session): CsrfToken
    {
        $token = null;
        $this->send(new ServerRequest('GET', '/form'), $session, static function (CsrfTokens $tokens) use (&$token): void {
            $token = $tokens->token();
        });
        self::assertInstanceOf(CsrfToken::class, $token);

        return $token;
    }

    private function post(CsrfToken $token): ServerRequestInterface
    {
        return new ServerRequest('POST', '/pages')->withParsedBody([
            $token->nameKey => $token->name,
            $token->valueKey => $token->value,
            'title' => 'Hello',
        ]);
    }

    /**
     * @param (\Closure(CsrfTokens): mixed)|null $use
     */
    private function send(ServerRequestInterface $request, Session $session, ?\Closure $use = null): ResponseInterface
    {
        return new CsrfMiddleware(new Psr17Factory(), $this->forms)->process(
            $request->withAttribute(Session::class, $session),
            new CallbackHandler(static function (ServerRequestInterface $request) use ($use): ResponseInterface {
                if ($use !== null) {
                    $use(CsrfTokens::fromRequest($request));
                }

                return new Response();
            }),
        );
    }
}
