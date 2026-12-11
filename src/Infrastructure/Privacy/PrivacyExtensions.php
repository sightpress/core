<?php

declare(strict_types=1);

namespace SightPress\Core\Infrastructure\Privacy;

use Closure;
use LogicException;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use SightPress\Core\Infrastructure\Http\OutboundHostSource;
use SightPress\Core\Module\ModuleRegistry;
use SightPress\Module\Privacy\ConsentPurpose;
use SightPress\Module\Privacy\CookieDeclaration;
use SightPress\Module\Privacy\PersonalDataProvider;
use SightPress\Module\Privacy\ProcessorDeclaration;
use SightPress\Module\Privacy\ProcessorSource;
use Throwable;

/**
 * What the site's modules declare about personal data (`ModuleRegistrar::privacy()`, ADR-0077): their data sets,
 * cookies, third parties and consent purposes, built from the site's container when first needed. Only modules that
 * are on for the site take part. Shared code, so the privacy module and the outgoing HTTP client can use it without
 * reaching into the module loader (ADR-0009).
 *
 * Third parties are asked every time, so a feature that is set up or removed shows at once; one whose source fails
 * is left out (so its hosts are refused) and written to the log.
 */
final class PrivacyExtensions
{
    /** @var array<non-empty-string, array{string, PersonalDataProvider}>|null data set key => module id and provider */
    private ?array $providers = null;

    /** @var list<array{string, ProcessorSource}>|null */
    private ?array $sources = null;

    /**
     * @param list<OutboundHostSource> $hostSources core's services that call the operator's own hosts
     * @param ModuleRegistry|null      $allModules  every module of the tenant, also those off on the site
     * @param (Closure(string): bool)|null $hasData whether the site's database holds tables of a module (its
     *                                              migrations ran); a module that is off and was never on has none
     */
    public function __construct(
        private readonly ContainerInterface $container,
        private readonly ModuleRegistry $registry,
        private readonly LoggerInterface $logger,
        private readonly array $hostSources = [],
        private readonly ?ModuleRegistry $allModules = null,
        private readonly ?Closure $hasData = null,
    ) {
    }

    /**
     * @return array<non-empty-string, PersonalDataProvider> by data set key, in registration order
     *
     * @throws LogicException when the container builds something else, or two providers use the same key
     */
    public function providers(): array
    {
        return array_map(static fn (array $entry): PersonalDataProvider => $entry[1], $this->entries());
    }

    /**
     * @return array<non-empty-string, PersonalDataProvider> also those of modules that are off on the site but still
     *                                                       have their data (a module never turned on has no tables)
     */
    public function everyProvider(): array
    {
        $hasData = $this->hasData;
        $entries = $this->build($this->allModules ?? $this->registry);
        if ($hasData !== null) {
            $entries = array_filter($entries, fn (array $entry): bool => $this->registry->has($entry[0]) || $hasData($entry[0]));
        }

        return array_map(static fn (array $entry): PersonalDataProvider => $entry[1], $entries);
    }

    public function provider(string $key): ?PersonalDataProvider
    {
        return $this->entries()[$key][1] ?? null;
    }

    /**
     * The id of the module that keeps a data set.
     */
    public function moduleOf(string $key): ?string
    {
        return $this->entries()[$key][0] ?? null;
    }

    /**
     * @return list<CookieDeclaration>
     */
    public function cookies(): array
    {
        return array_map(static fn ($registered): CookieDeclaration => $registered->item, $this->registry->cookies());
    }

    /**
     * @return list<ConsentPurpose>
     */
    public function consentPurposes(): array
    {
        return array_map(static fn ($registered): ConsentPurpose => $registered->item, $this->registry->consentPurposes());
    }

    /**
     * The third parties the site sends personal data to right now, each id once (the first wins).
     *
     * @return array<non-empty-string, ProcessorDeclaration> by id
     */
    public function processors(): array
    {
        $processors = [];
        foreach ($this->sources() as [$module, $source]) {
            try {
                foreach ($source->processors() as $processor) {
                    $processors[$processor->id] ??= $processor;
                }
            } catch (Throwable $exception) {
                $this->logger->error('Processor source {source} of module "{module}" failed, so its third parties are left out and their addresses refused: {reason}', [
                    'source' => $source::class,
                    'module' => $module,
                    'reason' => $exception->getMessage(),
                ]);
            }
        }

        return $processors;
    }

    /**
     * Every host the site may call: those of its third parties and of the operator's own services.
     *
     * @return list<string>
     */
    public function outboundHosts(): array
    {
        $hosts = [];
        foreach ($this->processors() as $processor) {
            foreach ($processor->hosts as $host) {
                $hosts[] = $host;
            }
        }

        return [...$hosts, ...$this->ownHosts()];
    }

    /**
     * The hosts of the operator's own services, which may be on a private network (H-1.6): those core's services
     * name, by being an {@see OutboundHostSource}. A processor source may be one too, but only core's: a module's
     * hosts are always a third party's.
     *
     * @return list<string>
     */
    public function ownHosts(): array
    {
        $sources = $this->hostSources;
        foreach ($this->sources() as [, $source]) {
            if ($source instanceof OutboundHostSource && str_starts_with($source::class, 'SightPress\\Core\\')) {
                $sources[] = $source;
            }
        }
        $hosts = [];
        foreach ($sources as $source) {
            foreach ($source->outboundHosts() as $host) {
                $hosts[] = $host;
            }
        }

        return $hosts;
    }

    /**
     * @return array<non-empty-string, array{string, PersonalDataProvider}>
     */
    private function entries(): array
    {
        return $this->providers ??= $this->build($this->registry);
    }

    /**
     * @return array<non-empty-string, array{string, PersonalDataProvider}>
     */
    private function build(ModuleRegistry $registry): array
    {
        $providers = [];
        foreach ($registry->personalDataProviders() as $registered) {
            $provider = $this->container->get($registered->item);
            if (!$provider instanceof PersonalDataProvider) {
                throw new LogicException(sprintf('Personal data provider %s of module "%s" is not a %s.', $registered->item, $registered->module, PersonalDataProvider::class));
            }
            $key = $provider->describe()->key;
            if (isset($providers[$key])) {
                throw new LogicException(sprintf('Personal data provider %s of module "%s" uses the data set key "%s", which %s already uses.', $registered->item, $registered->module, $key, $providers[$key][1]::class));
            }
            $providers[$key] = [$registered->module, $provider];
        }

        return $providers;
    }

    /**
     * @return list<array{string, ProcessorSource}>
     */
    private function sources(): array
    {
        if ($this->sources === null) {
            $sources = [];
            foreach ($this->registry->processorSources() as $registered) {
                $source = $this->container->get($registered->item);
                if (!$source instanceof ProcessorSource) {
                    throw new LogicException(sprintf('Processor source %s of module "%s" is not a %s.', $registered->item, $registered->module, ProcessorSource::class));
                }
                $sources[] = [$registered->module, $source];
            }
            $this->sources = $sources;
        }

        return $this->sources;
    }
}
