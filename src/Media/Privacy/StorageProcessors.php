<?php

declare(strict_types=1);

namespace SightPress\Core\Media\Privacy;

use SightPress\Core\Infrastructure\Http\OutboundHostSource;
use SightPress\Core\Tenant\Site;
use SightPress\Core\Tenant\SiteS3Storage;
use SightPress\Module\Privacy\ProcessorDeclaration;
use SightPress\Module\Privacy\ProcessorSource;
use SightPress\Module\Text\Message;

/**
 * Where the site's files are kept and served from, while it uses cloud storage or a CDN (M-1, M-2, D50, ADR-0075):
 * Amazon S3, Cloudflare R2, or the CDN's host. A storage server at the operator's own address (such as MinIO) isn't a
 * third party; it is only allowed as an outgoing address, for the upload check.
 */
final readonly class StorageProcessors implements ProcessorSource, OutboundHostSource
{
    /** AWS regions and the country their data centres are in (checked 2026-11-29); others show as "not known". */
    private const array AWS_COUNTRIES = [
        'us-east-1' => 'US', 'us-east-2' => 'US', 'us-west-1' => 'US', 'us-west-2' => 'US', 'ca-central-1' => 'CA',
        'ca-west-1' => 'CA', 'mx-central-1' => 'MX', 'sa-east-1' => 'BR', 'eu-west-1' => 'IE', 'eu-west-2' => 'GB',
        'eu-west-3' => 'FR', 'eu-central-1' => 'DE', 'eu-central-2' => 'CH', 'eu-north-1' => 'SE', 'eu-south-1' => 'IT',
        'eu-south-2' => 'ES', 'il-central-1' => 'IL', 'me-south-1' => 'BH', 'me-central-1' => 'AE', 'af-south-1' => 'ZA',
        'ap-east-1' => 'HK', 'ap-east-2' => 'TW', 'ap-south-1' => 'IN', 'ap-south-2' => 'IN', 'ap-southeast-1' => 'SG',
        'ap-southeast-2' => 'AU', 'ap-southeast-3' => 'ID', 'ap-southeast-4' => 'AU', 'ap-southeast-5' => 'MY', 'ap-southeast-6' => 'NZ',
        'ap-southeast-7' => 'TH', 'ap-northeast-1' => 'JP', 'ap-northeast-2' => 'KR', 'ap-northeast-3' => 'JP',
    ];

    private const string UNKNOWN_COUNTRY = 'ZZ';

    public function __construct(private Site $site)
    {
    }

    public function processors(): iterable
    {
        $processors = [];
        $s3 = $this->site->storage->s3;
        $stored = new Message('The files added to the media library and the profile pictures of accounts, to keep them and deliver them to visitors.');
        if ($s3 !== null && $this->site->storage->adapter === 's3') {
            $processor = self::bucket($s3, $stored);
            if ($processor !== null) {
                $processors[] = $processor;
            }
        }
        $cdn = $this->site->storage->cdnUrl;
        if ($cdn !== null) {
            $processors[] = new ProcessorDeclaration(
                'media.cdn',
                (string) parse_url($cdn, PHP_URL_HOST),
                new Message('The internet address and browser details of visitors, as they download the site’s files, pictures and styles from it.'),
                [self::UNKNOWN_COUNTRY],
            );
        }

        return $processors;
    }

    public function outboundHosts(): iterable
    {
        $s3 = $this->site->storage->s3;
        if ($s3 === null || $this->site->storage->adapter !== 's3') {
            return [];
        }
        $host = strtolower((string) parse_url($s3->uploadOrigin(), PHP_URL_HOST));

        return $host === '' ? [] : [$host];
    }

    private static function bucket(SiteS3Storage $s3, Message $stored): ?ProcessorDeclaration
    {
        if ($s3->endpoint === null) {
            return new ProcessorDeclaration(
                'media.storage.aws',
                'Amazon Web Services (Amazon S3)',
                $stored,
                [self::AWS_COUNTRIES[$s3->region] ?? self::UNKNOWN_COUNTRY],
                privacyPolicyUrl: 'https://aws.amazon.com/privacy/',
                safeguards: new Message('EU standard contractual clauses, with the UK and Swiss addenda.'),
            );
        }
        $host = strtolower((string) parse_url($s3->endpoint, PHP_URL_HOST));
        if (str_ends_with($host, '.r2.cloudflarestorage.com')) {
            return new ProcessorDeclaration(
                'media.storage.cloudflare',
                'Cloudflare, Inc. (Cloudflare R2)',
                $stored,
                [match (true) {
                    str_ends_with($host, '.eu.r2.cloudflarestorage.com') => 'EU',
                    str_ends_with($host, '.us.r2.cloudflarestorage.com') => 'US',
                    default => self::UNKNOWN_COUNTRY, // location hints are no guarantee
                }],
                privacyPolicyUrl: 'https://www.cloudflare.com/privacypolicy/',
                safeguards: new Message('The EU-US Data Privacy Framework with its UK extension and the Swiss-US framework, or EU standard contractual clauses with the UK addendum and the changes Swiss law needs.'),
            );
        }
        // Another S3 service with a public name; a server on the operator's network isn't a third party.
        return str_contains($host, '.') && filter_var($host, FILTER_VALIDATE_IP) === false
            ? new ProcessorDeclaration('media.storage.s3', $host, $stored, [self::UNKNOWN_COUNTRY])
            : null;
    }
}
