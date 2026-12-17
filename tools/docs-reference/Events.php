<?php

declare(strict_types=1);

namespace SightPress\Core\Tools\DocsReference;

use ReflectionClass;
use ReflectionClassConstant;
use ReflectionNamedType;
use ReflectionProperty;
use SightPress\Core\Audit\AuditRecorder;

/**
 * The events a module can listen to, from `module-interface`'s `Event` classes: when each one fires (the first
 * sentence of its docblock), its fields with their types and descriptions, and the values of fields that take one of
 * the class's constants. An event class without a description fails.
 */
final readonly class Events
{
    public function __construct(private string $moduleInterface)
    {
    }

    public function markdown(): string
    {
        $rows = [];
        $audited = array_flip(AuditRecorder::EVENTS);
        $files = glob($this->moduleInterface . '/src/Event/*.php');
        $files = $files === false ? [] : $files;
        sort($files);
        if ($files === []) {
            throw new ReferenceException(sprintf('No event classes in %s/src/Event.', $this->moduleInterface));
        }
        foreach ($files as $file) {
            $class = 'SightPress\\Module\\Event\\' . basename($file, '.php');
            if (!class_exists($class)) {
                throw new ReferenceException(sprintf('%s is not a class.', $class));
            }
            $reflection = new ReflectionClass($class);
            $when = Docblock::summary($reflection->getDocComment());
            if ($when === '') {
                throw new ReferenceException(sprintf('The event %s has no description: add a docblock that says when it fires.', $class));
            }
            $rows[] = [
                Html::code($reflection->getShortName()),
                Html::text($when),
                Html::items($this->fields($reflection)),
                isset($audited[$class]) ? 'Yes' : 'No',
            ];
        }

        return Html::table(
            'Events a module can listen to (namespace SightPress\\Module\\Event)',
            ['Event', 'When it fires', 'Fields', 'In the audit log'],
            $rows,
            ['', '', 'None', ''],
        );
    }

    /**
     * @param ReflectionClass<object> $class
     *
     * @return list<string> HTML
     */
    private function fields(ReflectionClass $class): array
    {
        $params = Docblock::params($class->getConstructor()?->getDocComment() ?? false);
        $constants = [];
        foreach ($class->getReflectionConstants(ReflectionClassConstant::IS_PUBLIC) as $constant) {
            if (is_string($constant->getValue())) {
                $constants[] = $constant->getValue();
            }
        }
        $items = [];
        foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            $type = $property->getType();
            $typeName = $type instanceof ReflectionNamedType ? ($type->allowsNull() && $type->getName() !== 'mixed' ? '?' : '') . $type->getName() : (string) $type;
            $about = $params[$property->getName()] ?? '';
            if ($constants !== [] && ($about === '' || str_contains($about, 'constants of this class')) && $property->getName() === 'change') {
                $about = 'one of ' . implode(', ', array_map(static fn (string $value): string => '`' . $value . '`', $constants));
            }
            $items[] = Html::code('$' . $property->getName()) . ' (' . Html::code($typeName) . ')' . ($about === '' ? '' : ': ' . Html::text($about));
        }

        return $items;
    }
}
