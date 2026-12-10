<?php

declare(strict_types=1);

namespace SightPress\Tools\Psalm;

use Psalm\Plugin\EventHandler\AfterCodebasePopulatedInterface;
use Psalm\Plugin\EventHandler\Event\AfterCodebasePopulatedEvent;
use Psalm\SymfonyPsalmPlugin\Twig\TemplateFileAnalyzer;
use SightPress\Core\Template\TemplateExtension;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * Lets the Symfony plugin's Twig taint analysis (psalm.xml) follow SightPress's templates. A module renders
 * `@search/results.html.twig`, the file `resources/views/search/results.html.twig`; the plugin names a template after
 * its path and loads it without namespaces, so a render call and the template it renders would not meet. This plugin
 * gives the plugin a Twig environment that loads the modules' namespaces and knows TemplateExtension's filters and
 * functions (a template using one the environment doesn't know is not analyzed at all), and TwigTemplateAnalyzer
 * names each template the way the modules render it.
 *
 * The environment is installed once the files are scanned (the plugin's template scanner builds its own before), and
 * again by TwigTemplateAnalyzer in an analysis worker that has none.
 *
 * Not loaded by the application: Psalm loads it from psalm.xml.
 */
final class TwigTemplatesPlugin implements AfterCodebasePopulatedInterface
{
    public const string ROOT = 'resources/views';

    private const string THEME = 'vendor/sightpress/theme-default/templates';

    /** @var array<string, string>|null folder under resources/views => the namespace its module registers */
    private static ?array $namespaces = null;

    private static ?Environment $environment = null;

    #[\Override]
    public static function afterCodebasePopulated(AfterCodebasePopulatedEvent $event): void
    {
        self::install();
    }

    /**
     * Makes the plugin analyze the templates with SightPress's environment.
     */
    public static function install(): void
    {
        $twig = self::$environment ?? self::$environment = self::environment();
        \Closure::bind(static function (Environment $twig): void {
            TemplateFileAnalyzer::$environment = $twig;
        }, null, TemplateFileAnalyzer::class)($twig);
    }

    private static function environment(): Environment
    {
        $base = dirname(__DIR__, 2);

        // The options of the plugin's own environment.
        $loader = new FilesystemLoader([self::ROOT, '.'], $base);
        // The default theme's partials, which core's templates import (`partials/pagination.html.twig`): a macro the
        // analysis can't load would count everything given to it as printed unescaped.
        if (is_dir($base . '/' . self::THEME)) {
            $loader->addPath(self::THEME);
        }
        foreach (self::namespaces() as $folder => $namespace) {
            $loader->addPath(self::ROOT . '/' . $folder, $namespace);
        }
        $twig = new Environment($loader, [
            'cache' => false,
            'auto_reload' => true,
            'debug' => true,
            'optimizations' => 0,
            'strict_variables' => false,
        ]);
        $twig->addExtension(self::extension());

        return $twig;
    }

    /**
     * `resources/views/search/results.html.twig` => `@search/results.html.twig`.
     */
    public static function templateName(string $fileName): string
    {
        $root = self::ROOT . '/';
        if (!str_starts_with($fileName, $root)) {
            return $fileName;
        }
        $path = substr($fileName, strlen($root));
        $folder = strstr($path, '/', true);

        $namespaces = self::namespaces();

        return $folder !== false && isset($namespaces[$folder])
            ? '@' . $namespaces[$folder] . substr($path, strlen($folder))
            : $path;
    }

    /**
     * TemplateExtension built without its services: the analysis only needs the callables of its filters and
     * functions, which name the methods they call.
     */
    private static function extension(): TemplateExtension
    {
        $arguments = [];
        foreach ((new \ReflectionMethod(TemplateExtension::class, '__construct'))->getParameters() as $parameter) {
            if ($parameter->isDefaultValueAvailable()) {
                break;
            }
            $type = $parameter->getType();
            if (!$type instanceof \ReflectionNamedType || $type->isBuiltin() || !class_exists($type->getName())) {
                throw new \LogicException(sprintf('TemplateExtension::__construct() parameter $%s is not a class.', $parameter->getName()));
            }
            $arguments[] = (new \ReflectionClass($type->getName()))->newInstanceWithoutConstructor();
        }

        return new \ReflectionClass(TemplateExtension::class)->newInstanceArgs($arguments);
    }

    /**
     * The view namespaces the modules register (`$registrar->views()->add(self::ID, … '/resources/views/<folder>')`),
     * read from their source so that a new module needs no change here.
     *
     * @return array<string, string>
     */
    private static function namespaces(): array
    {
        if (self::$namespaces !== null) {
            return self::$namespaces;
        }
        $src = dirname(__DIR__, 2) . '/src';
        $namespaces = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || !str_ends_with($file->getFilename(), 'Module.php')) {
                continue;
            }
            $code = (string) file_get_contents($file->getPathname());
            preg_match_all("~views\(\)->add\((self::ID|'([a-z0-9_]+)'),[^;]*'/resources/views/([a-z0-9_]+)'\)~", $code, $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                $namespace = $match[2];
                if ($match[1] === 'self::ID') {
                    preg_match('~^namespace ([\\\\\w]+);~m', $code, $namespaceName);
                    $namespace = constant(($namespaceName[1] ?? '') . '\\' . $file->getBasename('.php') . '::ID');
                    if (!is_string($namespace)) {
                        throw new \LogicException(sprintf('%s registers views under an ID that is not a string.', $file->getPathname()));
                    }
                }
                $namespaces[$match[3]] = $namespace;
            }
        }
        if ($namespaces === []) {
            throw new \LogicException('No module registers views: the pattern in ' . __FILE__ . ' no longer matches.');
        }

        return self::$namespaces = $namespaces;
    }
}
