<?php

declare(strict_types=1);

namespace Tests\Integration;

final readonly class Person
{
    public function __construct(public string $name, public int $salary)
    {
    }
}
