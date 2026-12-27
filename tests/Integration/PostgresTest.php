<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Query\Notify;
use EugeneErg\Preparer\Sql;
use EugeneErg\PreparerPdo\Connection;
use LogicException;
use PHPUnit\Framework\Attributes\TestDox;

final class PostgresTest extends ConnectionTestCase
{
    protected static function dsn(): string
    {
        return 'PREPARER_PG_DSN';
    }

    #[TestDox('Messages: from the call on, of the channels asked for, till the loop is over or left; queries run inside')]
    public function testListen(): void
    {
        $say = new Connection(self::connect());
        $db = new Connection(self::connect());
        $heard = $db->listen(['a', 'b'], wait: 0.2);
        $say->execute(new Notify('a', '1'));
        $say->execute(new Notify('c', 'not asked for'));
        $say->execute(new Notify('b'));
        $got = [];

        foreach ($heard as $message) {
            $got[] = [$message->channel, $message->text, $db->fetchValue(Sql::select('SELECT 1 AS n'))];
        }

        self::assertSame([['a', '1', 1], ['b', '', 1]], $got);

        // after the loop no one listens
        $say->execute(new Notify('a', 'to no one'));

        foreach ($db->listen('a', wait: 0.2) as $message) {
            self::fail('It was not listening: ' . $message->text);
        }
    }

    #[TestDox('Left early, it stops listening; a lost connection is an error; not in a transaction, not two at once')]
    public function testListenEnds(): void
    {
        $say = new Connection(self::connect());
        $pdo = self::connect();
        $db = new Connection($pdo);
        $heard = $db->listen('a');

        foreach (['1', '2', '3'] as $text) {
            $say->execute(new Notify('a', $text));
        }

        foreach ($heard as $message) {
            self::assertSame('1', $message->text);

            try {
                $db->listen('b');
                self::fail('Two at once.');
            } catch (LogicException $e) {
                self::assertStringContainsString('at once', $e->getMessage());
            }

            break;
        }

        unset($heard);
        self::assertSame([], iterator_to_array($db->listen('a', wait: 0.1)));

        try {
            $db->transaction(static fn (Connection $db) => $db->listen('a'));
            self::fail('In a transaction.');
        } catch (LogicException $e) {
            self::assertStringContainsString('inside a transaction', $e->getMessage());
        }

        $heard = $db->listen('a');
        $statement = $pdo->query('SELECT pg_backend_pid()');
        self::assertNotFalse($statement);
        $id = $statement->fetchColumn();
        self::assertIsInt($id);
        self::connect()->exec('SELECT pg_terminate_backend(' . $id . ')');
        $this->expectException(\PDOException::class);

        foreach ($heard as $message) {
            self::fail($message->text);
        }
    }
}
