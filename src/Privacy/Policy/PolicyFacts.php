<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Policy;

use SightPress\Core\Privacy\Contract\PersonalDataInventory;
use SightPress\Core\Privacy\RetentionText;
use SightPress\Core\Template\Message;
use SightPress\Core\Tenant\EnabledModules;
use SightPress\Module\Privacy\PersonalDataCategory;
use SightPress\Module\Privacy\PersonalDataSet;
use SightPress\Module\Privacy\ProcessorDeclaration;

/**
 * Everything the Privacy Policy and the record of processing are made from (GD-5): the controller, the data sets of the
 * modules that are on, the third parties configured now and the cookies.
 */
final readonly class PolicyFacts
{
    public function __construct(
        private PersonalDataInventory $inventory,
        private RetentionText $retention,
        private LawfulBases $bases,
        private Controllers $controllers,
        private EnabledModules $modules,
    ) {
    }

    public function controller(): Controller
    {
        return $this->controllers->current();
    }

    /**
     * @return array<string, PersonalDataSet>
     */
    public function dataSets(): array
    {
        return $this->inventory->dataSets();
    }

    /**
     * @return array<string, ProcessorDeclaration>
     */
    public function processors(): array
    {
        return $this->inventory->processors();
    }

    public function moduleOf(PersonalDataSet $set): string
    {
        return $this->inventory->moduleOf($set->key) ?? '';
    }

    public function retentionOf(PersonalDataSet $set): Message
    {
        return $this->retention->of($set->retention);
    }

    /**
     * @return list<array{names: list<string>, purpose: \SightPress\Module\Text\Message, lifetime: Message, necessary: bool}> cookies for the same
     *         purpose together (a cookie has another name over HTTPS)
     */
    public function cookies(): array
    {
        $cookies = [];
        foreach ($this->inventory->cookies() as $cookie) {
            $key = $cookie->purpose->text . '|' . $cookie->lifetime . '|' . $cookie->storage->value;
            $cookies[$key] ??= ['names' => [], 'purpose' => $cookie->purpose, 'lifetime' => self::lifetime($cookie->lifetime), 'necessary' => $cookie->strictlyNecessary];
            $cookies[$key]['names'][] = $cookie->name;
        }

        return array_values($cookies);
    }

    /**
     * @return list<Message> what is on and keeps nothing about people
     */
    public function notStored(): array
    {
        $texts = [];
        foreach (PersonalDataInventory::notStored() as $module => $text) {
            if ($this->modules->has($module)) {
                $texts[] = $text;
            }
        }

        return $texts;
    }

    /**
     * Each fact the policy states, so a change can be noticed: key => [its name, what is said about it].
     *
     * @return array<string, array{non-empty-string, string}>
     */
    public function all(): array
    {
        $facts = ['controller' => [new Message('Who is responsible')->text, (string) json_encode($this->controller())]];
        foreach ($this->dataSets() as $key => $set) {
            $facts['set:' . $key] = [$set->label->text, implode('|', [
                (string) $this->retentionOf($set), (string) json_encode($this->retentionOf($set)->export()), $this->bases->of($set)->value, $set->erasure->value, $set->purpose->text,
                implode(',', array_map(static fn (PersonalDataCategory $category): string => $category->value, $set->categories)),
            ])];
        }
        foreach ($this->processors() as $key => $processor) {
            $facts['processor:' . $key] = [$processor->name, implode('|', [$processor->dataSent->text, implode(',', $processor->countries), $processor->safeguards->text ?? ''])];
        }
        foreach ($this->inventory->cookies() as $cookie) {
            $facts['cookie:' . $cookie->name] = [$cookie->name, $cookie->purpose->text . '|' . $cookie->lifetime];
        }
        foreach (array_keys(PersonalDataInventory::notStored()) as $module) {
            if ($this->modules->has($module)) {
                $facts['feature:' . $module] = [match ($module) {
                    'analytics' => new Message('Visitor statistics')->text,
                    'search' => new Message('Site search')->text,
                    default => new Message('Contact form')->text,
                }, 'on'];
            }
        }

        return $facts;
    }

    private static function lifetime(?int $seconds): Message
    {
        return $seconds === null
            ? new Message('until you close the browser')
            : new Message('{count, plural, one {# day} other {# days}}', ['count' => max(1, (int) round($seconds / 86400))]);
    }
}
