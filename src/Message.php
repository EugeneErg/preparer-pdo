<?php

declare(strict_types=1);

namespace EugeneErg\PreparerPdo;

/** What a connection has been told by another, Connection::listen(). */
final readonly class Message
{
    public function __construct(public string $channel, public string $text)
    {
    }
}
