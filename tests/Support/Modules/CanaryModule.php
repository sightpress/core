<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Support\Modules;

use SightPress\Module\ModuleInterface;
use SightPress\Module\ModuleManifest;
use SightPress\Module\ModuleRegistrar;
use SightPress\Module\Routing\Route;

/**
 * A module that fails on purpose with a person's details (H-1.8): a route that fails in several ways
 * ({@see CanaryHandler}), a scheduled job ({@see CanaryJob}) and a command ({@see FailingCommand}).
 */
final class CanaryModule implements ModuleInterface
{
    public const string ID = 'acme.canary';

    public const string EMAIL = 'canary.h18@example.org';

    public const string PHONE = '+447700900461';

    public const string FIRST_NAME = 'Zebedee';

    public const string LAST_NAME = 'Quillfeather';

    public const string IP = '203.0.113.79';

    public function manifest(): ModuleManifest
    {
        return new ModuleManifest(self::ID, '1.0.0', enabledByDefault: true);
    }

    public function register(ModuleRegistrar $registrar): void
    {
        $registrar->services()->autowire(CanaryHandler::class);
        $registrar->routes()->add(new Route('acme.canary.fail', '/canary', CanaryHandler::class, ['GET', 'POST']));
        $registrar->services()->autowire(CanaryJob::class);
        $registrar->schedule()->add(CanaryJob::class);
        $registrar->commands()->add(FailingCommand::class);
    }
}
