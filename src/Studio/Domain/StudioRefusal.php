<?php
declare(strict_types=1);

namespace App\Studio\Domain;

/**
 * Something the studio will not do, named by a code the page translates.
 */
final class StudioRefusal extends \RuntimeException
{
    public function __construct(public readonly string $reason, public readonly int $status = 400, ?\Throwable $previous = null)
    {
        parent::__construct($reason, 0, $previous);
    }

    /** Whether asking again later, with nothing changed, could succeed. */
    public function isPassing(): bool
    {
        return $this->status >= 500;
    }
}
