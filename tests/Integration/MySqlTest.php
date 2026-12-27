<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Exception\QueryException;
use EugeneErg\Preparer\Sql;
use EugeneErg\PreparerPdo\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

use EugeneErg\Preparer\Enum\IsolationLevel;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Query\LockTable;
use EugeneErg\Preparer\Source\Table;

final class MySqlTest extends ConnectionTestCase
{
    protected static function dsn(): string
    {
        return 'PREPARER_MYSQL_DSN';
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function deadlocks(): iterable
    {
        yield 'let through' => [false, false];
        yield 'from two levels down' => [true, false];
        yield 'caught on the way' => [false, true];
    }

    #[DataProvider('deadlocks')]
    #[TestDox('A deadlock takes the whole transaction in MySQL, savepoints too: the outermost is run again — $_dataName')]
    public function testDeadlockInside(bool $deeper, bool $caught): void
    {
        $pdo = $this->pdo();
        $pdo->exec('DROP TABLE IF EXISTS locked');
        $pdo->exec('CREATE TABLE locked (id int PRIMARY KEY, v int NOT NULL)');
        $pdo->exec('INSERT INTO locked VALUES (1, 0), (2, 0), (3, 0), (4, 0), (5, 0), (6, 0)');

        // another connection holds 2 and wants 1; it has changed more, so it is ours that the server rolls back
        $other = proc_open([PHP_BINARY, '-r', <<<'PHP'
            $p = new PDO(getenv('PREPARER_MYSQL_DSN'));
            $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $p->beginTransaction();
            $p->exec('UPDATE locked SET v = v + 1 WHERE id IN (2, 4, 5, 6)');
            echo "ready\n";
            fgets(STDIN);
            $p->exec('UPDATE locked SET v = v + 1 WHERE id = 1');
            $p->commit();
            PHP], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        self::assertIsResource($other);
        self::assertSame("ready\n", fgets($pipes[1]));
        $db = $this->db();
        $runs = 0;
        $db->transaction(function (Connection $db) use (&$runs, $deeper, $caught, $pipes): void {
            $db->execute(Sql::statement('UPDATE locked SET v = v + 10 WHERE id = 1'));

            if (++$runs === 1) {
                fwrite($pipes[0], "go\n");
            }

            $inner = static fn (): int => $db->transaction(static fn (Connection $db): int => $db->execute(Sql::statement('UPDATE locked SET v = v + 10 WHERE id = 2')));

            try {
                $deeper ? $db->transaction($inner) : $inner();
            } catch (QueryException $e) {
                self::assertSame('40001', $e->sqlState());

                if (!$caught) {
                    throw $e;
                }
            }

            // outside of any transaction it would be kept, whatever comes after
            $db->execute(Sql::statement('UPDATE locked SET v = v + 100 WHERE id = 3'));
        }, attempts: 2);

        array_map(fclose(...), $pipes);
        proc_close($other);
        self::assertSame(2, $runs);
        self::assertFalse($db->inTransaction());
        self::assertSame([11, 11, 100], array_column($db->fetchAll(Sql::select('SELECT id, v FROM locked WHERE id < 4 ORDER BY id')), 'v'));
        $pdo->exec('DROP TABLE locked');
    }

    #[TestDox('LOCK TABLE in a transaction begun at READ COMMITTED is refused: the server does not show the level')]
    public function testLockTableLevel(): void
    {
        $db = new Connection(self::connect());
        $lock = new LockTable(new Table('pdo_staff'));
        $db->transaction(static fn (Connection $db) => $db->execute($lock));
        $db->transaction(static fn (Connection $db) => $db->execute($lock), IsolationLevel::Serializable);
        $this->expectException(PlacementException::class);
        $this->expectExceptionMessage('READ COMMITTED');
        $db->transaction(static fn (Connection $db) => $db->execute($lock), IsolationLevel::ReadCommitted);
    }

    #[TestDox('It has no messages')]
    public function testListen(): void
    {
        $this->expectException(PlacementException::class);
        (new Connection(self::connect()))->listen('a');
    }
}
