<?php

declare(strict_types=1);

namespace SightPress\Core\Privacy;

use Psr\Http\Message\ServerRequestInterface;
use SightPress\Core\Privacy\Contract\PersonalDataInventory;
use SightPress\Core\Privacy\Contract\PrivacyText;
use SightPress\Core\Template\Message;

/**
 * Every data set of the modules that are on, in plain words in the viewer's language, for *Your data* and the admin's
 * *Data* screen (GD-3).
 */
final readonly class DataSetSummaries
{
    public function __construct(
        private PersonalDataInventory $inventory,
        private RetentionText $retention,
        private PrivacyText $text,
    ) {
    }

    /**
     * @return list<array{label: string, purpose: string, retention: Message, notes: string|null, erasure: string}>
     */
    public function of(ServerRequestInterface $request): array
    {
        $locale = $this->text->locale($request);
        $sets = [];
        foreach ($this->inventory->dataSets() as $set) {
            $sets[] = [
                'label' => $this->text->translate($set->label, $locale),
                'purpose' => $this->text->translate($set->purpose, $locale),
                'retention' => $this->retention->of($set->retention),
                'notes' => $set->notes === null ? null : $this->text->translate($set->notes, $locale),
                'erasure' => $set->erasure->value,
            ];
        }

        return $sets;
    }
}
