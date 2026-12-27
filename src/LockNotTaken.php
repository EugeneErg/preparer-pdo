<?php

declare(strict_types=1);

namespace EugeneErg\PreparerPdo;

use EugeneErg\Preparer\Schema\NamedLock;
use RuntimeException;

/** Another has the lock still, Connection::withLock(). Nothing of the work is done. */
final class LockNotTaken extends RuntimeException
{
    public function __construct(public readonly NamedLock $lock, int $wait)
    {
        parent::__construct($wait === 0
            ? sprintf('The lock "%s" is taken by another.', $lock->name)
            : sprintf('The lock "%s" is taken by another, and has not become free in %d s.', $lock->name, $wait));
    }
}
