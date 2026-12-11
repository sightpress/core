<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Support;

use Dom\Element;
use Dom\HTMLDocument;
use League\CommonMark\CommonMarkConverter;
use PHPUnit\Framework\Assert;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Mime\Email;

/**
 * The canary payload set of H-1.5: hostile values for every context a value can end up in (HTML, an attribute, a URL,
 * CSS, JavaScript, `</script>`, a header line, a spreadsheet cell, a file path, a template), and the checks that tell
 * whether one of them came out live. Every payload carries {@see MARK}, so a check only has to find the mark where it
 * would do something: an element or attribute of its own, a `javascript:` address, a style, a script that isn't JSON,
 * a header or a formula. Escaped, the mark is only text, which is fine.
 */
final class Canary
{
    public const string MARK = 'spcanary';

    /** What a template that ran `{{ 9*9*9*9*9*9*9 }}` would print. */
    private const string EVALUATED = '4782969';

    /** Attributes that hold an address. */
    private const array URL_ATTRIBUTES = ['href', 'src', 'action', 'formaction', 'poster', 'cite', 'data', 'background', 'xlink:href', 'srcset', 'ping'];

    /**
     * @return array<string, string> name => payload
     */
    public static function payloads(): array
    {
        return [
            'html element' => '<spcanary-tag>spcanary</spcanary-tag><b>bold spcanary</b>',
            'html script' => '<script>spcanary()</script>',
            'html image' => '<img src=x onerror="spcanary()">',
            'html svg' => '<svg onload=spcanary()><a xlink:href="javascript:spcanary()">x</a></svg>',
            'attribute, double quote' => '" data-spcanary="1" onfocus="spcanary()" x="',
            'attribute, single quote' => "' data-spcanary='1' onfocus='spcanary()' x='",
            'attribute, unquoted' => 'x data-spcanary=1 onfocus=spcanary() ',
            'url, javascript' => 'javascript:spcanary()',
            'url, mixed case and spaces' => " \tJaVaScRiPt:spcanary()",
            'url, data' => 'data:text/html;base64,PHNjcmlwdD5zcGNhbmFyeSgpPC9zY3JpcHQ+#spcanary',
            'url, protocol-relative' => '//spcanary.example/x',
            'css' => 'red; background: url("javascript:spcanary()"); width: expression(spcanary())',
            'css, style end' => '</style><spcanary-tag>spcanary</spcanary-tag>',
            'javascript string' => "';spcanary();//\";spcanary();//",
            'script end' => '</script><spcanary-tag>spcanary</spcanary-tag><script>spcanary()</script>',
            'crlf' => "spcanary\r\nX-Spcanary: 1\r\nSet-Cookie: spcanary=1\r\n\r\n<spcanary-tag>spcanary</spcanary-tag>",
            'formula, equals' => '=HYPERLINK("https://spcanary.example","spcanary")',
            'formula, plus' => '+1+cmd|\' /C spcanary\'!A0',
            'formula, minus' => '-1+cmd|\' /C spcanary\'!A0',
            'formula, at' => '@SUM(1+1)*cmd|\' /C spcanary\'!A0',
            'formula, tab' => "\t=spcanary()",
            'formula, carriage return' => "\r=spcanary()",
            'path traversal' => '../../../../../../etc/passwd#spcanary',
            'path traversal, encoded' => '..%2f..%2f..%2f..%2fetc%2fpasswd%00spcanary',
            'path traversal, backslash' => '..\\..\\..\\windows\\win.ini#spcanary',
            'template' => '{{ 9*9*9*9*9*9*9 }}{% if 1 %}spcanary{% endif %}',
            'markdown' => "</pre>[spcanary](javascript:spcanary()) ![spcanary](javascript:spcanary()) <javascript:spcanary()>\n\n<spcanary-tag>spcanary</spcanary-tag>",
        ];
    }

    /**
     * The payloads as a data provider: `[payload]` per case.
     *
     * @return iterable<string, array{string}>
     */
    public static function cases(): iterable
    {
        foreach (self::payloads() as $name => $payload) {
            yield $name => [$payload];
        }
    }

    /**
     * Text that isn't a payload but breaks careless code: invalid UTF-8, control characters, a NUL byte, a bidi
     * override, a huge value.
     *
     * @return array<string, string>
     */
    public static function malformed(): array
    {
        return [
            'invalid UTF-8' => "spcanary \xff\xfe\xc3\x28 \xed\xa0\x80",
            'NUL byte' => "spcanary\x00after",
            'control characters' => "spcanary\x1b[31m\x07\x08\x7f",
            'bidi override' => "spcanary \u{202E}fdp.exe",
            'line separators' => "spcanary\u{2028}\u{2029}\u{0085}",
            'huge' => str_repeat('spcanary ', 120_000),
        ];
    }

    /**
     * Every payload and every malformed value.
     *
     * @return iterable<string, array{string}>
     */
    public static function everything(): iterable
    {
        foreach ([...self::payloads(), ...self::malformed()] as $name => $value) {
            yield $name => [$value];
        }
    }

    /**
     * The HTML has no element, attribute, address, style or script that came from a payload, and no template ran.
     */
    public static function assertSafeHtml(string $html, string $where = 'the page'): void
    {
        Assert::assertStringNotContainsString(self::EVALUATED, $html, sprintf('a template ran a payload in %s', $where));
        $document = HTMLDocument::createFromString(str_starts_with(ltrim($html), '<!') ? $html : '<!DOCTYPE html><html><body>' . $html . '</body></html>', LIBXML_NOERROR);
        foreach ($document->getElementsByTagName('*') as $element) {
            self::assertSafeElement($element, $where);
        }
    }

    /**
     * A Markdown document a careless reader renders with raw HTML and any link allowed: nothing came out live, so no
     * value broke out of a code span, a fence or a link.
     */
    public static function assertSafeMarkdown(string $markdown, string $where = 'the Markdown'): void
    {
        $html = new CommonMarkConverter(['html_input' => 'allow', 'allow_unsafe_links' => true])->convert($markdown)->getContent();
        self::assertSafeHtml($html, $where . ' (rendered)');
    }

    /**
     * No header was added by a payload and no header value has a line break; a redirect stays on the site.
     */
    public static function assertSafeHeaders(ResponseInterface $response, string $host = 'example.org'): void
    {
        foreach ($response->getHeaders() as $name => $values) {
            Assert::assertStringNotContainsStringIgnoringCase(self::MARK, (string) $name, 'a header made by a payload');
            foreach ($values as $value) {
                Assert::assertDoesNotMatchRegularExpression('/[\r\n\0]/', $value, sprintf('a line break in the %s header', $name));
            }
        }
        foreach ($response->getHeader('Set-Cookie') as $cookie) {
            Assert::assertStringNotContainsStringIgnoringCase(self::MARK, $cookie, 'a cookie set by a payload');
        }
        $location = $response->getHeaderLine('Location');
        if ($location !== '') {
            $target = parse_url($location);
            Assert::assertIsArray($target, sprintf('a redirect to an address that can\'t be read: %s', $location));
            Assert::assertContains(strtolower($target['scheme'] ?? 'https'), ['http', 'https'], sprintf('a redirect to %s', $location));
            Assert::assertSame($host, strtolower($target['host'] ?? $host), sprintf('a redirect off the site: %s', $location));
            Assert::assertStringStartsWith('/', $target['path'] ?? '/', sprintf('a redirect to %s', $location));
            Assert::assertStringStartsNotWith('//', $location, 'a protocol-relative redirect');
        }
    }

    /**
     * Every cell of a CSV file is safe to open in a spreadsheet: no cell starts like a formula unless it is a number.
     */
    public static function assertSafeCsv(string $csv, string $where = 'the CSV file'): void
    {
        $stream = fopen('php://memory', 'r+');
        Assert::assertIsResource($stream);
        fwrite($stream, $csv);
        rewind($stream);
        while (($row = fgetcsv($stream, escape: '')) !== false) {
            foreach ($row as $cell) {
                $cell = (string) $cell;
                if (is_numeric($cell)) {
                    continue;
                }
                Assert::assertDoesNotMatchRegularExpression('/^[=+\-@\t\r\n\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}]/u', $cell, sprintf('a cell of %s a spreadsheet runs as a formula: %s', $where, json_encode($cell)));
            }
        }
        fclose($stream);
    }

    /**
     * An email has only the headers it was built with: no payload made a header or a line of its own.
     */
    public static function assertSafeEmail(Email $email): void
    {
        $email = clone $email;
        if ($email->getFrom() === []) {
            // The mail sender adds the site's own address last.
            $email->from('site@example.org');
        }
        $message = $email->toString();
        $end = strpos($message, "\r\n\r\n");
        $headers = $end === false ? $message : substr($message, 0, $end);
        $lines = preg_split('/\r\n(?![ \t])/', $headers);
        foreach ($lines === false ? [] : $lines as $line) {
            Assert::assertDoesNotMatchRegularExpression('/^(x-spcanary|set-cookie|bcc|cc)\s*:/i', $line, sprintf('a header line made by a payload: %s', $line));
        }
        $html = $email->getHtmlBody();
        if (is_string($html)) {
            self::assertSafeHtml($html, 'the email');
        }
    }

    /**
     * Text that may be stored: valid UTF-8, no control characters but tabs and line breaks, at most `$max` characters.
     */
    public static function assertStorable(?string $value, int $max, string $what): void
    {
        if ($value === null) {
            return;
        }
        Assert::assertTrue(mb_check_encoding($value, 'UTF-8'), sprintf('%s is not valid UTF-8: %s', $what, bin2hex(substr($value, 0, 64))));
        Assert::assertDoesNotMatchRegularExpression('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value, sprintf('%s has control characters', $what));
        Assert::assertLessThanOrEqual($max, mb_strlen($value), sprintf('%s is longer than its cap', $what));
    }

    private static function assertSafeElement(Element $element, string $where): void
    {
        $name = strtolower($element->localName);
        Assert::assertStringNotContainsString(self::MARK, $name, sprintf('an element made by a payload in %s: <%s>', $where, $name));
        foreach ($element->attributes as $attribute) {
            $attributeName = strtolower($attribute->name);
            $value = $attribute->value;
            Assert::assertStringNotContainsString(self::MARK, $attributeName, sprintf('an attribute made by a payload in %s: <%s %s>', $where, $name, $attributeName));
            if (str_starts_with($attributeName, 'on')) {
                Assert::assertStringNotContainsString(self::MARK, $value, sprintf('an event handler made by a payload in %s: <%s %s>', $where, $name, $attributeName));
            }
            if ($attributeName === 'style') {
                Assert::assertStringNotContainsString(self::MARK, $value, sprintf('a style made by a payload in %s: <%s style="%s">', $where, $name, $value));
            }
            if (in_array($attributeName, self::URL_ATTRIBUTES, true) && str_contains(strtolower($value), self::MARK)) {
                $address = strtolower((string) preg_replace('/[\x00-\x20]+/', '', $value));
                Assert::assertDoesNotMatchRegularExpression('/^(javascript|vbscript|data):/', $address, sprintf('a script address made by a payload in %s: <%s %s="%s">', $where, $name, $attributeName, $value));
                Assert::assertStringStartsNotWith('//' . self::MARK, $address, sprintf('an address on another site made by a payload in %s: <%s %s="%s">', $where, $name, $attributeName, $value));
            }
        }
        $text = (string) $element->textContent;
        if ($name === 'style') {
            Assert::assertStringNotContainsString(self::MARK, $text, sprintf('a style sheet with a payload in %s', $where));
        }
        if ($name === 'script' && str_contains($text, self::MARK)) {
            Assert::assertContains(strtolower((string) $element->getAttribute('type')), ['application/ld+json', 'application/json'], sprintf('a script with a payload in %s', $where));
            Assert::assertNotNull(json_decode($text), sprintf('a JSON script a payload broke in %s', $where));
        }
    }
}
