<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy\Policy;

use SightPress\Core\Privacy\Contract\PrivacyText;
use SightPress\Core\Template\Message;
use SightPress\Core\Template\Translations;
use SightPress\Module\Privacy\ErasureRule;
use SightPress\Module\Privacy\PersonalDataCategory;

/**
 * The record of processing (Art. 30, GD-5) as tables of words in one language: who is responsible, what is kept and who
 * else gets it. The screen, the CSV file and `site:privacy:report` show the same.
 */
final readonly class ProcessingRecord
{
    public function __construct(
        private PolicyFacts $facts,
        private LawfulBases $bases,
        private PrivacyText $text,
        private Translations $translations,
    ) {
    }

    /**
     * @return list<array{string, string}> what and its value
     */
    public function controller(string $locale): array
    {
        $controller = $this->facts->controller();
        $authority = SupervisoryAuthority::of($controller->country);
        $rows = [
            [new Message('Name'), $controller->name],
            [new Message('Email address'), $controller->email],
            [new Message('Phone number'), $controller->phone],
            [new Message('Postal address'), $controller->address],
            [new Message('Country'), $controller->country === null ? null : PolicyText::country($controller->country, $locale)],
            [new Message('Data protection officer'), $controller->dpo],
            [new Message('Representative in the UK'), $controller->representativeUk],
            [new Message('Representative in the EU'), $controller->representativeEu],
            [new Message('Supervisory authority'), $authority === null ? null : $authority[0]],
        ];

        return array_map(fn (array $row): array => [$this->t($row[0], $locale), $row[1] ?? $this->t(new Message('Not given'), $locale)], $rows);
    }

    /**
     * @return list<string> the headings of {@see dataSets()}
     */
    public function dataSetHeadings(string $locale): array
    {
        return array_map(fn (Message $heading): string => $this->t($heading, $locale), [
            new Message('What is kept'), new Message('Why'), new Message('Kinds of data'), new Message('Lawful basis'),
            new Message('How long'), new Message('When someone is erased'), new Message('Feature'),
        ]);
    }

    /**
     * @return array<string, list<string>> data set key => a cell for each heading
     */
    public function dataSets(string $locale): array
    {
        $rows = [];
        foreach ($this->facts->dataSets() as $key => $set) {
            $basis = $this->t(LawfulBases::label($this->bases->of($set)), $locale);
            $rows[$key] = [
                $this->text->translate($set->label, $locale),
                $this->text->translate($set->purpose, $locale),
                implode(', ', array_map(fn (PersonalDataCategory $category): string => $this->t(self::category($category), $locale), $set->categories)),
                $this->bases->chosen($set) !== null ? $basis : $this->t(new Message('{basis} (suggested: you decide)', ['basis' => $basis]), $locale),
                $this->t($this->facts->retentionOf($set), $locale),
                $this->t(match ($set->erasure) {
                    ErasureRule::Delete => new Message('Deleted'),
                    ErasureRule::Pseudonymise => new Message('Stays without names or contact details'),
                    ErasureRule::Keep => new Message('Stays'),
                }, $locale),
                $this->facts->moduleOf($set),
            ];
        }

        return $rows;
    }

    /**
     * @return list<string> the headings of {@see processors()}
     */
    public function processorHeadings(string $locale): array
    {
        return array_map(fn (Message $heading): string => $this->t($heading, $locale), [
            new Message('Who'), new Message('What they get'), new Message('Where'), new Message('Outside the UK, the EEA and Switzerland'), new Message('How that is protected'),
        ]);
    }

    /**
     * @return array<string, list<string>> id => a cell for each heading
     */
    public function processors(string $locale): array
    {
        $rows = [];
        foreach ($this->facts->processors() as $id => $processor) {
            $named = PolicyText::countries($processor, $locale);
            $rows[$id] = [
                $processor->name,
                $this->text->translate($processor->dataSent, $locale),
                match (true) {
                    $named === '' => $this->t(new Message('Not stated'), $locale),
                    in_array('ZZ', $processor->countries, true) => $this->t(new Message('{countries} and other countries', ['countries' => $named]), $locale),
                    default => $named,
                },
                $this->t(array_any($processor->countries, SupervisoryAuthority::isTransfer(...)) ? new Message('Yes, or it may be') : new Message('No'), $locale),
                $processor->safeguards === null ? $this->t(new Message('Not stated'), $locale) : $this->text->translate($processor->safeguards, $locale),
            ];
        }

        return $rows;
    }

    /**
     * The whole record as CSV (RFC 4180), its three tables one after the other; cells a spreadsheet would run as a
     * formula start with an apostrophe.
     */
    public function csv(string $locale): string
    {
        $lines = [
            ...$this->controller($locale), [],
            $this->dataSetHeadings($locale), ...array_values($this->dataSets($locale)), [],
            $this->processorHeadings($locale), ...array_values($this->processors($locale)),
        ];

        return implode('', array_map(static fn (array $cells): string => implode(',', array_map(static function (string $cell): string {
            $cell = preg_match('/^[=+\-@\t\r]/', $cell) === 1 ? "'" . $cell : $cell;

            return preg_match('/[",\s]/', $cell) === 1 ? '"' . str_replace('"', '""', $cell) . '"' : $cell;
        }, $cells)) . "\n", $lines));
    }

    private function t(Message $message, string $locale): string
    {
        return $this->translations->translate($message, [], $locale);
    }

    private static function category(PersonalDataCategory $category): Message
    {
        return match ($category) {
            PersonalDataCategory::Identity => new Message('names and pictures'),
            PersonalDataCategory::Contact => new Message('contact details'),
            PersonalDataCategory::Account => new Message('account details'),
            PersonalDataCategory::Technical => new Message('technical details'),
            PersonalDataCategory::Usage => new Message('what they did'),
            PersonalDataCategory::Communications => new Message('messages'),
            PersonalDataCategory::Consent => new Message('what they agreed to'),
            PersonalDataCategory::Content => new Message('things they wrote or uploaded'),
        };
    }
}
