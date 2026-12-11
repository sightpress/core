<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Unit\Infrastructure\Http;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * No code path builds its own HTTP client or opens a connection (H-1.6, ADR-0075): every outgoing request goes
 * through OutboundHttp, the tenant's one client, so its SSRF guard can't be skipped.
 */
#[CoversNothing]
final class OneOutboundClientTest extends TestCase
{
    /** Ways to reach another server without OutboundHttp. */
    private const string CLIENT = '~HttpClient::create\(|new \\\\?(Curl|Native|Amp|Mock|Scoping)HttpClient\b|ScopingHttpClient::for|\b(Psr18Client|HttplugClient)\b|GuzzleHttp\\\\|\bcurl_(init|exec|multi_init|multi_exec)\(|\bp?fsockopen\(|\bstream_socket_client\(|\bsocket_connect\(|\bget_headers\(|new \\\\?SoapClient\b|\b(file_get_contents|fopen|file|readfile|copy|getimagesize|simplexml_load_file|exif_read_data)\(\s*[\'"](?!php://)[a-z][a-z0-9+.-]*://~i';

    /** The AWS SDK's clients, which build their own HTTP client. */
    private const string AWS = '~new \\\\?([A-Za-z0-9_]+\\\\)*(S3Client|CloudFrontClient|StsClient|Sdk)\(~';

    /**
     * Where one may stay, and why.
     */
    private const array ALLOWED = [
        // The tenant's one client (OutboundHttp::INNER), which OutboundHttp wraps.
        'Infrastructure/Container/CoreServices.php' => self::CLIENT,
        // Demo content: a code block that shows PHP, never run.
        'Page/Provisioning/DemoPages.php' => self::CLIENT,
        // The operator's own storage (Amazon S3 or a compatible server the operator sets up from the command line)
        // and AWS provisioning: reached through the AWS SDK, never at an address a site's editor or a module gives.
        'Infrastructure/Storage/SiteFilesystems.php' => self::AWS,
        'Infrastructure/Storage/Provisioning/LazyAwsProvisioner.php' => self::AWS,
    ];

    public function testOnlyTheTenantsClientIsBuilt(): void
    {
        $src = dirname(__DIR__, 4) . '/src/';
        $found = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $path = substr($file->getPathname(), strlen($src));
            $code = (string) file_get_contents($file->getPathname());
            foreach ([self::CLIENT, self::AWS] as $rule) {
                if ((self::ALLOWED[$path] ?? null) !== $rule && preg_match($rule, $code) === 1) {
                    $found[] = $path;
                }
            }
        }

        self::assertSame([], $found, 'Ask for Symfony\Contracts\HttpClient\HttpClientInterface instead: the tenant\'s and the site\'s is OutboundHttp.');
    }

    public function testTheRulesFindWhatTheyLookFor(): void
    {
        foreach ([
            'HttpClient::create()', 'new CurlHttpClient()', 'new \NativeHttpClient([])', 'new GuzzleHttp\Client()',
            'curl_init($url)', 'fsockopen($host, 80)', 'stream_socket_client("tcp://x:80")', 'get_headers($url)',
            'file_get_contents(\'https://example.org/\')', 'fopen("http://169.254.169.254/", "r")', 'new SoapClient($wsdl)',
        ] as $code) {
            self::assertSame(1, preg_match(self::CLIENT, $code), $code);
        }
        foreach (['new S3Client($options)', 'new \Aws\S3\S3Client([])', 'new CloudFrontClient([])'] as $code) {
            self::assertSame(1, preg_match(self::AWS, $code), $code);
        }
        // PHP's own streams (the request body) are no request to another server.
        foreach (['file_get_contents($file)', 'new RetryableHttpClient($this->client)', 'HttpClientInterface $http', "fopen('php://input', 'r')", "file_get_contents('php://memory')"] as $code) {
            self::assertSame(0, preg_match(self::CLIENT, $code), $code);
        }
    }
}
