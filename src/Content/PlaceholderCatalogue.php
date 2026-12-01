<?php

declare(strict_types=1);

namespace SightPress\Core\Content;

use Closure;
use Psr\Container\ContainerInterface;
use SightPress\Core\Module\ModuleRegistry;
use SightPress\Module\Placeholder\Placeholder;
use SightPress\Module\Placeholder\PlaceholderResolver;
use UnexpectedValueException;

/**
 * The placeholders of the modules that are on (ADR-0078), with their resolvers, built when they are first needed.
 * Core's own (`site.*`, `page.*`, `user.*` and `year`) are the block module's.
 */
final class PlaceholderCatalogue
{
    /** @var array<string, array{placeholder: Placeholder, module: string}> by name, sorted */
    private array $placeholders = [];

    /** @var array<string, PlaceholderResolver> */
    private array $resolvers = [];

    /**
     * @param list<array{placeholder: Placeholder, module: string}>       $placeholders
     * @param Closure(class-string<PlaceholderResolver>): mixed|null $build
     */
    public function __construct(array $placeholders = [], private readonly ?Closure $build = null)
    {
        foreach ($placeholders as $entry) {
            $this->placeholders[$entry['placeholder']->name] = $entry;
        }
        ksort($this->placeholders);
    }

    public static function fromRegistry(ModuleRegistry $registry, ContainerInterface $container): self
    {
        return new self(
            array_map(static fn ($registered): array => ['placeholder' => $registered->item, 'module' => $registered->module], $registry->placeholders()),
            static fn (string $class): mixed => $container->get($class),
        );
    }

    /**
     * @return array<string, array{placeholder: Placeholder, module: string}>
     */
    public function all(): array
    {
        return $this->placeholders;
    }

    public function resolver(Placeholder $placeholder): PlaceholderResolver
    {
        $class = $placeholder->resolver;
        if (!isset($this->resolvers[$class])) {
            $resolver = $this->build === null ? new $class() : ($this->build)($class);
            if (!$resolver instanceof PlaceholderResolver) {
                throw new UnexpectedValueException(sprintf('%s is not a placeholder resolver.', $class));
            }
            $this->resolvers[$class] = $resolver;
        }

        return $this->resolvers[$class];
    }
}
