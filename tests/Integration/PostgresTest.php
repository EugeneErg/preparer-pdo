<?php

declare(strict_types=1);

namespace Tests\Integration;

final class PostgresTest extends ConnectionTestCase
{
    protected static function dsn(): string
    {
        return 'PREPARER_PG_DSN';
    }
}
