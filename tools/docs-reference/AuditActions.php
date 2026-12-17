<?php

declare(strict_types=1);

namespace SightPress\Core\Tools\DocsReference;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use ReflectionClass;
use ReflectionClassConstant;
use SightPress\Core\Page\Contract\PageTransition;
use SightPress\Core\Rbac\Contract\RoleEdited;
use SightPress\Module\Event\MenuChanged;
use SightPress\Module\Event\RedirectChanged;
use SightPress\Module\Event\SiteModuleChanged;

/**
 * Every action name the audit log can show, read from the code: the entries the audit recorder makes from events
 * (`$this->entry(…)`) and the ones modules write themselves (`new AuditRecord(…)`). An action made from an event
 * value (such as `'page.' . $event->transition`) is expanded with that value's constants; a new kind of name the
 * reference can't read fails, so it can't be left out.
 */
final readonly class AuditActions
{
    /** An action prefix followed by an event value => the class whose constants (or enum cases) are the values. */
    private const array EXPANSIONS = [
        'page.' => PageTransition::class,
        'redirect.' => RedirectChanged::class,
        'menu.' => MenuChanged::class,
        'role.' => RoleEdited::class,
        'feature.' => SiteModuleChanged::class,
    ];

    /** The audit recorder, whose `$this->entry(…)` calls make the entries of events. */
    private const string RECORDER = 'src/Audit/AuditRecorder.php';

    public function __construct(private string $root)
    {
    }

    public function markdown(): string
    {
        $actions = [];
        $parser = new ParserFactory()->createForHostVersion();
        $finder = new NodeFinder();
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root . '/src', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $code = (string) file_get_contents($file->getPathname());
            $where = substr($file->getPathname(), strlen($this->root) + 1);
            $recorder = $where === self::RECORDER;
            if (!str_contains($code, 'AuditRecord(') && !$recorder) {
                continue;
            }
            foreach ($finder->find($parser->parse($code) ?? [], static fn (Node $node): bool => self::isRecord($node, $recorder)) as $node) {
                if ((!$node instanceof Expr\New_ && !$node instanceof Expr\MethodCall) || $node->isFirstClassCallable()) {
                    continue;
                }
                $args = $node->getArgs();
                [$action, $summary, $type] = $node instanceof Expr\New_ ? [$args[0] ?? null, $args[1] ?? null, $args[3] ?? null] : [$args[1] ?? null, $args[4] ?? null, $args[2] ?? null];
                if ($action === null) {
                    throw new ReferenceException(sprintf('An audit entry in %s on line %d has no action.', $where, $node->getStartLine()));
                }
                $summaries = $summary === null ? [] : self::summaries($summary->value);
                foreach (self::names($action->value, $where, $node->getStartLine()) as $name => $value) {
                    $actions[$name] ??= ['type' => $type?->value instanceof Node\Scalar\String_ ? $type->value->value : '', 'where' => $where, 'summary' => ''];
                    $actions[$name]['summary'] = $actions[$name]['summary'] !== '' ? $actions[$name]['summary'] : ($summaries[$value] ?? $summaries[''] ?? (count($summaries) === 1 ? (string) reset($summaries) : ''));
                }
            }
        }
        ksort($actions);

        $rows = [];
        foreach ($actions as $name => $action) {
            $rows[] = [Html::code($name), Html::text($action['summary']), $action['type'] === '' ? '' : Html::code($action['type']), Html::code($action['where'])];
        }

        return Html::table(
            'Actions the audit log records',
            ['Action', 'What the entry says (… is filled in)', 'Kind of item', 'Recorded in'],
            $rows,
            ['', 'Depends on the change', 'None', ''],
        );
    }

    private static function isRecord(Node $node, bool $recorder): bool
    {
        return ($node instanceof Expr\New_ && $node->class instanceof Node\Name && $node->class->getLast() === 'AuditRecord')
            || ($recorder && $node instanceof Expr\MethodCall && $node->var instanceof Expr\Variable && $node->var->name === 'this'
                && $node->name instanceof Node\Identifier && $node->name->toString() === 'entry');
    }

    /**
     * @return array<string, string> action name => the event value it came from ('' for a plain name)
     */
    private static function names(Expr $action, string $where, int $line): array
    {
        if ($action instanceof Node\Scalar\String_) {
            return [$action->value => ''];
        }
        if ($action instanceof Expr\Ternary && $action->if !== null) {
            // Each branch is told apart, so a summary chosen by the same condition goes with its own branch.
            return array_map(static fn (string $value): string => $value === '' ? '?if' : $value, self::names($action->if, $where, $line))
                + array_map(static fn (string $value): string => $value === '' ? '?else' : $value, self::names($action->else, $where, $line));
        }
        if ($action instanceof Expr\BinaryOp\Concat && $action->left instanceof Node\Scalar\String_ && isset(self::EXPANSIONS[$action->left->value])) {
            $names = [];
            foreach (self::values(self::EXPANSIONS[$action->left->value]) as $value) {
                $names[$action->left->value . $value] = $value;
            }

            return $names;
        }

        throw new ReferenceException(sprintf('The audit action in %s on line %d is made in a way tools/docs-reference/AuditActions.php can\'t read: add it to EXPANSIONS.', $where, $line));
    }

    /**
     * @param class-string $class
     *
     * @return list<string>
     */
    private static function values(string $class): array
    {
        $reflection = new ReflectionClass($class);
        if (enum_exists($class)) {
            $values = [];
            foreach ((new \ReflectionEnum($class))->getCases() as $case) {
                $value = $case->getValue();
                $values[] = $value instanceof \BackedEnum ? (string) $value->value : $value->name;
            }

            return $values;
        }
        $values = [];
        foreach ($reflection->getReflectionConstants(ReflectionClassConstant::IS_PUBLIC) as $constant) {
            if (is_string($constant->getValue())) {
                $values[] = $constant->getValue();
            }
        }

        return $values;
    }

    /**
     * The text of an entry's summary, by event value when it is chosen by a match ('' for a single text).
     *
     * @return array<string, string>
     */
    private static function summaries(Expr $summary): array
    {
        if ($summary instanceof Node\Scalar\String_) {
            return ['' => $summary->value];
        }
        if ($summary instanceof Expr\Ternary && $summary->if !== null) {
            $if = self::summaries($summary->if)[''] ?? null;
            $else = self::summaries($summary->else)[''] ?? null;

            return array_filter(['?if' => $if, '?else' => $else], is_string(...));
        }
        if ($summary instanceof Expr\FuncCall && $summary->name instanceof Node\Name && $summary->name->toString() === 'sprintf') {
            $format = $summary->getArgs()[0]->value ?? null;
            if ($format instanceof Node\Scalar\String_) {
                return ['' => self::blank($format->value)];
            }
            if ($format instanceof Expr\Match_) {
                $texts = [];
                foreach ($format->arms as $arm) {
                    foreach ($arm->conds ?? [] as $condition) {
                        if ($arm->body instanceof Node\Scalar\String_ && $condition instanceof Expr\ClassConstFetch && $condition->class instanceof Node\Name && $condition->name instanceof Node\Identifier) {
                            $texts[self::constant($condition->class->toString(), $condition->name->toString())] = self::blank($arm->body->value);
                        }
                    }
                }

                return $texts;
            }
        }
        if ($summary instanceof Expr\Match_) {
            $texts = [];
            foreach ($summary->arms as $arm) {
                $text = self::summaries($arm->body)[''] ?? null;
                foreach ($arm->conds ?? [] as $condition) {
                    if ($text !== null && $condition instanceof Expr\ClassConstFetch && $condition->class instanceof Node\Name && $condition->name instanceof Node\Identifier) {
                        $texts[self::constant($condition->class->toString(), $condition->name->toString())] = $text;
                    }
                }
            }

            return $texts;
        }

        return [];
    }

    private static function constant(string $class, string $name): string
    {
        foreach (self::EXPANSIONS as $known) {
            if ((new ReflectionClass($known))->getShortName() === $class || $known === $class) {
                $value = constant($known . '::' . $name);

                return $value instanceof \BackedEnum ? (string) $value->value : (is_string($value) ? $value : '');
            }
        }

        return '';
    }

    private static function blank(string $format): string
    {
        return str_replace(['%s', '%d'], '…', $format);
    }
}
