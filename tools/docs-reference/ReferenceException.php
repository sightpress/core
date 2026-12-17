<?php

declare(strict_types=1);

namespace SightPress\Core\Tools\DocsReference;

use RuntimeException;

/**
 * The code and the reference disagree, or the reference can't be written: the message says what to fix.
 */
final class ReferenceException extends RuntimeException
{
}
