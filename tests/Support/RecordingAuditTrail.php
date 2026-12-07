<?php

declare(strict_types=1);

namespace SightPress\Core\Tests\Support;

use SightPress\Module\Audit\AuditRecord;
use SightPress\Module\Audit\AuditTrail;

/**
 * Remembers the audit records written.
 */
final class RecordingAuditTrail implements AuditTrail
{
    /** @var list<AuditRecord> */
    public array $records = [];

    public function record(AuditRecord $record): void
    {
        $this->records[] = $record;
    }
}
