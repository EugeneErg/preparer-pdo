<?php

declare(strict_types=1);

namespace Tests\Integration;

use LogicException;
use EugeneErg\Preparer\Schema\NamedLock;
use EugeneErg\PreparerPdo\LockNotTaken;
use EugeneErg\Preparer\Schema\DbProcedure;
use EugeneErg\Preparer\Ddl\DropProcedure;
use EugeneErg\Preparer\Ddl\CreateProcedure;
use DateTimeImmutable;
use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Ddl\CreateFunction;
use EugeneErg\Preparer\Ddl\CreateIndex;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\DropFunction;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Ddl\TruncateTable;
use EugeneErg\Preparer\Enum\IsolationLevel;
use EugeneErg\Preparer\Enum\LockMode;
use EugeneErg\Preparer\Enum\LockWait;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Exception\QueryException;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\DbFunction;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Values;
use EugeneErg\Preparer\Sql;
use EugeneErg\PreparerPdo\Connection;
use EugeneErg\PreparerPdo\RowMapper;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** The connection on a real database: the same on both. What queries give is tested by eugeneerg/preparer. */
abstract class ConnectionTestCase extends TestCase
{
    private ?PDO $pdo = null;

    private ?Connection $db = null;

    /** The variable of the environment with the DSN: PREPARER_PG_DSN, PREPARER_MYSQL_DSN. */
    abstract protected static function dsn(): string;

    protected static function connect(): PDO
    {
        $dsn = getenv(static::dsn());

        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('No database: ' . static::dsn() . ' is not set.');
        }

        $pdo = new PDO($dsn);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        return $pdo;
    }

    protected function setUp(): void
    {
        $this->pdo = self::connect();
        $this->db = new Connection($this->pdo);
        $staff = self::staff();
        $this->db()->execute(new DropTable([$staff], ifExists: true));
        $this->db()->execute(new CreateTable($staff));
        $this->db()->execute(new InsertQuery($staff, new Values(
            ['name' => 'Boss', 'team' => 'a', 'salary' => 50],
            ['name' => 'Dev', 'team' => 'a', 'salary' => 30],
            ['name' => 'Jr', 'team' => 'a', 'salary' => 10],
            ['name' => 'Ops', 'team' => 'b', 'salary' => 30],
            ['name' => 'QA', 'team' => 'b', 'salary' => 20],
        )));
    }

    protected function tearDown(): void
    {
        $this->db?->execute(new DropTable([self::staff()], ifExists: true));
        $this->db?->execute(new DropFunction('pdo_plus', ifExists: true));
    }

    /**
     * @return Table<array{id: Column<\EugeneErg\Preparer\Type\NumericType>, name: Column<\EugeneErg\Preparer\Type\StringType>,
     *     team: Column<\EugeneErg\Preparer\Type\StringType>,
     *     salary: Column<\EugeneErg\Preparer\Type\NumericType>}>
     */
    private static function staff(): Table
    {
        return new Table('pdo_staff', columns: [
            'id' => Column::integer()->identity()->primaryKey(), // ids 1…5 in the order of setUp()
            'name' => Column::varchar(20)->notNull()->unique(),
            'team' => Column::varchar(5)->notNull(),
            'salary' => Column::integer()->notNull(),
        ]);
    }

    #[TestDox('Bytes come back as they were, by a cursor too; not said to be bytes, they are refused rather than cut')]
    public function testBytes(): void
    {
        $files = new Table('pdo_files', columns: ['id' => Column::integer()->primaryKey(), 'body' => Column::bytes()]);
        $body = implode('', array_map('chr', range(0, 255)));
        $this->db()->execute(new DropTable([$files], ifExists: true));
        $this->db()->execute(new CreateTable($files));

        try {
            $this->db()->execute((new Rows())->insert($files, ['id' => 1, 'body' => $body]));
            $q = new SelectQuery(['body' => $files->body], (new Rows())->from($files));
            self::assertSame($body, $this->db()->fetchValue($q));
            self::assertSame([['body' => $body]], iterator_to_array($this->db()->cursor($q), false));

            if ($this->db()->family() === 'postgres') {
                $this->expectException(\LogicException::class);
                $this->expectExceptionMessage('NUL');
            }

            $this->db()->execute((new Rows())->insert(new Table('pdo_files'), ['id' => 2, 'body' => $body]));
            self::assertSame($body, $this->db()->fetchValue(Sql::select('SELECT body FROM pdo_files WHERE id = 2')));
        } finally {
            $this->db()->execute(new DropTable([$files]));
        }
    }

    #[TestDox('cursor(): rows one by one from one snapshot; leaving the loop frees the connection; a query inside is an error')]
    public function testCursor(): void
    {
        $staff = self::staff();
        $q = new SelectQuery(['name' => $staff->name, 'salary' => $staff->salary], (new Rows())->from($staff)->where($staff->salary->greater(Sql::param('min', SqlType::Integer)))->orderBy($staff->id));
        $rows = iterator_to_array($this->db()->cursor($q, ['min' => 15], batch: 2), false);
        self::assertSame([['name' => 'Boss', 'salary' => 50], ['name' => 'Dev', 'salary' => 30], ['name' => 'Ops', 'salary' => 30], ['name' => 'QA', 'salary' => 20]], $rows);

        foreach ($this->db()->cursor($q, ['min' => 0], batch: 2) as $row) {
            break;
        }

        self::assertFalse($this->db()->inTransaction());
        self::assertCount(5, $this->db()->fetchAll($q, ['min' => 0]));

        // inside a transaction of one's own the cursor reads in it
        $this->db()->transaction(function () use ($q): void {
            self::assertCount(5, iterator_to_array($this->db()->cursor($q, ['min' => 0], batch: 3), false));
            self::assertTrue($this->db()->inTransaction());
        });

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('not read to its end');

        foreach ($this->db()->cursor($q, ['min' => 0]) as $row) {
            $this->db()->fetchAll($q, ['min' => 0]);
        }
    }

    #[TestDox('cursor() keeps memory flat where fetchAll() holds every row')]
    public function testCursorMemory(): void
    {
        $staff = self::staff();
        $rows = new Values(...array_map(
            static fn (int $i): array => ['name' => 'p' . $i, 'team' => str_repeat('x', 5), 'salary' => $i],
            range(1, 3000),
        ));
        $this->db()->execute(new InsertQuery($staff, $rows));
        $q = new SelectQuery(['name' => $staff->name, 'salary' => $staff->salary, 'id' => $staff->id], (new Rows())->from($staff));
        gc_collect_cycles();
        $base = memory_get_usage();
        $most = 0;
        $count = 0;

        foreach ($this->db()->cursor($q, batch: 100) as $row) {
            $most = max($most, memory_get_usage() - $base);
            $count++;
        }

        $all = $this->db()->fetchAll($q);
        $held = memory_get_usage() - $base;
        self::assertSame(3005, $count);
        self::assertCount(3005, $all);
        self::assertLessThan($held / 4, $most);
    }

    #[TestDox('chunks(): portions by a unique key, no long transaction; any other column is refused')]
    public function testChunks(): void
    {
        $staff = self::staff();
        $q = new SelectQuery(['name' => $staff->name, 'salary' => $staff->salary], (new Rows())->from($staff)->where($staff->team->equals(Sql::param('team'))));
        $seen = [];

        foreach ($this->db()->chunks($q, $staff->id, 1, ['team' => 'a']) as $row) {
            self::assertFalse($this->db()->inTransaction());
            $this->db()->fetchAll($q, ['team' => 'b']); // the connection is free between portions
            $seen[] = $row;
        }

        self::assertSame([['name' => 'Boss', 'salary' => 50], ['name' => 'Dev', 'salary' => 30], ['name' => 'Jr', 'salary' => 10]], $seen);

        $this->expectException(\LogicException::class);
        iterator_to_array($this->db()->chunks($q, $staff->salary, 2, ['team' => 'a']));
    }

    #[TestDox('Arrays inside a row stay by portions and by a cursor; a list of values is bound to IN')]
    public function testNested(): void
    {
        $staff = self::staff();
        $q = (new Rows())->from($staff)->where($staff->name->in(Sql::param('names')))->orderBy($staff->id)->select(['person' => ['name' => $staff->name], 'team' => $staff->team]);
        $expected = [['person' => ['name' => 'Boss'], 'team' => 'a'], ['person' => ['name' => 'Jr'], 'team' => 'a']];
        $bind = ['names' => ['Boss', 'Jr']];

        self::assertSame($expected, $this->db()->fetchAll($q, $bind));
        self::assertSame($expected, iterator_to_array($this->db()->chunks($q, $staff->id, 1, $bind), false));
        self::assertSame($expected, iterator_to_array($this->db()->cursor($q, $bind), false));
    }

    #[TestDox('Transactions: a failed inner one rolls back only itself; FOR UPDATE SKIP LOCKED')]
    public function testTransactions(): void
    {
        $staff = self::staff();
        $hire = static fn (int $id): InsertQuery => (new Rows())->insert($staff, ['id' => $id, 'name' => 'n' . $id, 'team' => 't', 'salary' => 1]);

        $this->db()->transaction(function (Connection $db) use ($hire): void {
            $db->execute($hire(20));

            try {
                $db->transaction(static function (Connection $db) use ($hire): void {
                    $db->execute($hire(21));

                    throw new RuntimeException('inner');
                });
            } catch (RuntimeException) {
            }

            $db->transaction(static fn (Connection $db): int => $db->execute($hire(22)));
        }, IsolationLevel::RepeatableRead);

        try {
            $this->db()->transaction(static function (Connection $db) use ($hire): void {
                $db->execute($hire(23));

                throw new RuntimeException('outer');
            });
        } catch (RuntimeException) {
        }

        $staff = self::staff();
        $queue = new SelectQuery(['id' => $staff->id], (new Rows())->from($staff)->where($staff->team->equals('t'))
            ->orderBy($staff->id)->lock(LockMode::Update, LockWait::SkipLocked, $staff));

        self::assertSame([['id' => 20], ['id' => 22]], $this->db()->transaction(static fn (Connection $db): array => $db->fetchAll($queue)));
        self::assertFalse($this->db()->inTransaction());
    }

    #[TestDox('What the plan needs whole is a transaction of its own; inside one it is a savepoint')]
    public function testAtomic(): void
    {
        $staff = self::staff();
        $two = static fn (string $name): SelectQuery => (new Rows())->from($rows = new Values(['n' => 'X'], ['n' => $name]))
            ->insert($staff, ['name' => $rows->getString('n'), 'team' => 't', 'salary' => 1])->select(['id' => $staff->id]);

        self::assertCount(2, $this->db()->fetchAll($two('Y')));
        self::assertFalse($this->db()->inTransaction());
        $this->db()->execute(Sql::delete("DELETE FROM {$staff} WHERE team = 't'"));

        // it fails and is caught: what was before it in the transaction stays
        $this->db()->transaction(function (Connection $db) use ($staff, $two): void {
            $db->execute(Sql::update("UPDATE {$staff} SET salary = 51 WHERE name = 'Boss'"));

            try {
                $db->transaction(static fn (Connection $db): array => $db->fetchAll($two('Dev')));
                self::fail('The name is taken.');
            } catch (QueryException) {
            }
        });

        self::assertSame(51, $this->db()->fetchValue(Sql::select("SELECT salary FROM {$staff} WHERE name = 'Boss'")));
        self::assertCount(5, $this->db()->fetchAll(Sql::select("SELECT id FROM {$staff}")));
    }

    #[TestDox('A procedure: its row, nothing of it left after an error, inside a transaction too')]
    public function testProcedure(): void
    {
        $db = $this->db();
        $half = new DbProcedure('preparer_half', ['a' => Column::integer(), 'c' => Column::text()], ['b' => Column::decimal(5, 2), 'c' => Column::text()], static function ($a, $b): void {
            $b->set($a->b, $a->a->divide(2));
            $b->set($a->c, $a->c->concat('!'));
            $b->if($a->a->less(0), static fn () => $b->fail('Negative'));
        });
        $db->execute(new CreateProcedure($half, orReplace: true));

        try {
            self::assertEquals(['b' => '2.50', 'c' => 'ё!'], $db->fetchOne($half(5, 'ё')));
            self::assertEquals(['b' => '3.00', 'c' => 'x!'], $db->transaction(static fn (Connection $db): ?array => $db->fetchOne($half(6, 'x'))));
            self::assertFalse($db->inTransaction());

            try {
                $db->fetchOne($half(-1, 'x'));
                self::fail('No error.');
            } catch (QueryException $e) {
                self::assertStringContainsString('Negative', $e->getMessage());
            }

            self::assertFalse($db->inTransaction());
        } finally {
            $db->execute(new DropProcedure($half));
        }
    }

    #[TestDox('Rows as objects through a RowMapper')]
    public function testMapper(): void
    {
        $staff = self::staff();
        $mapper = new class implements RowMapper {
            public function map(array $row, string $class): object
            {
                return new $class(...$row);
            }
        };
        $db = new Connection($this->pdo(), mapper: $mapper);
        $query = Sql::select("SELECT name, salary FROM {$staff} WHERE team = 'b' ORDER BY id");
        $people = [new Person('Ops', 30), new Person('QA', 20)];

        self::assertEquals($people, $db->fetchAll($query, class: Person::class));
        self::assertEquals($people[0], $db->fetchOne($query, class: Person::class));
        self::assertEquals($people, iterator_to_array($db->cursor($query, class: Person::class), false));

        $this->expectException(\LogicException::class);
        $this->db()->fetchAll($query, class: Person::class);
    }

    #[TestDox('A float given to a parameter is sent with all its digits')]
    public function testLongFloat(): void
    {
        $query = \EugeneErg\Preparer\Sql::select('SELECT CAST(:total AS numeric(20, 2)) AS total');
        self::assertSame('1234567890123.45', $this->db()->fetchOne($query, ['total' => 1234567890123.45])['total'] ?? null);
    }

    #[TestDox('Values of PHP types, of a table that is not described too; a value given at the end; the schema')]
    public function testValues(): void
    {
        $now = new DateTimeImmutable('2026-02-03 04:05:06');
        self::assertEquals(
            ['i' => 1, 'n' => '2.50', 'b' => true, 's' => 'x', 'd' => $now, 'e' => null],
            $this->db()->fetchOne(Sql::select("SELECT 1 AS i, CAST(2.5 AS numeric(4, 2)) AS n, TRUE AS b, 'x' AS s, TIMESTAMP '2026-02-03 04:05:06' AS d, NULL AS e")),
        );
        self::assertSame(['name' => 'Boss', 'salary' => 50], $this->db()->fetchOne(Sql::select('SELECT name, salary FROM pdo_staff WHERE id = :id'), ['id' => 1]));
        self::assertSame(['id', 'name', 'team', 'salary'], array_keys($this->db()->schema()->table('pdo_staff')?->getColumns() ?? []));
        self::assertNull($this->db()->fetchOne(Sql::select('SELECT name FROM pdo_staff WHERE id = 99')));
    }

    #[TestDox('The plan of a query is a text; the query is not run')]
    public function testExplain(): void
    {
        $staff = self::staff();
        self::assertStringContainsStringIgnoringCase('cost', $this->db()->explain(Sql::select('SELECT name FROM pdo_staff WHERE salary > :than'), bind: ['than' => 20]));
        self::assertStringContainsString('actual time', $this->db()->explain(new SelectQuery(['name' => $staff->name], $staff), analyze: true));
        $this->db()->explain(Sql::statement('DELETE FROM pdo_staff'));
        self::assertSame(5, $this->db()->fetchValue(Sql::select('SELECT COUNT(*) AS n FROM pdo_staff')));
    }

    #[TestDox('A lock of a name: another does not get it; it is given back after the work, after a failure too')]
    public function testWithLock(): void
    {
        $lock = new NamedLock('report');
        $other = new Connection(self::connect());
        $free = static fn (): string => $other->withLock($lock, static fn (): string => 'taken', wait: 0);

        self::assertSame('done', $this->db()->withLock($lock, function (Connection $db) use ($free): string {
            self::assertSame($this->db(), $db);

            try {
                $free();
                self::fail('Taken by two.');
            } catch (LockNotTaken $e) {
                self::assertSame('report', $e->lock->name);
            }

            return 'done';
        }));
        self::assertSame('taken', $free());

        try {
            $this->db()->withLock($lock, self::fails(...));
            self::fail('It has not failed.');
        } catch (RuntimeException $e) {
            self::assertSame('of the work', $e->getMessage());
        }

        self::assertSame('taken', $free());

        try {
            // a transaction failed and left open: what is thrown is still of the work
            $this->db()->withLock($lock, static function (Connection $db): void {
                $db->begin();
                $db->execute(Sql::statement('DELETE FROM nowhere'));
            });
            self::fail('It has not failed.');
        } catch (QueryException $e) {
            self::assertStringContainsString('nowhere', $e->getMessage());
            $this->db()->rollBack();
        }

        $this->expectException(LogicException::class);
        $this->db()->transaction(fn (Connection $db) => $db->withLock($lock, static fn () => null));
    }

    #[TestDox('What the database refuses is a QueryException, with the SQL and the state')]
    public function testError(): void
    {
        try {
            $this->db()->execute(Sql::insert("INSERT INTO pdo_staff (name, team, salary) VALUES ('Boss', 'a', 1)"));
            self::fail('The name is taken.');
        } catch (QueryException $e) {
            self::assertContains($e->sqlState(), ['23505', '23000']);
            self::assertStringContainsString('INSERT INTO', $e->getMessage());
        }
    }

    #[TestDox('DDL and transactions: what may be in one; several statements for one, with prepared statements of the server too')]
    public function testDdl(): void
    {
        $my = $this->db()->family() === 'mysql';
        $truncate = new TruncateTable(self::staff());
        self::assertSame([!$my, true], [$this->db()->isTransactional($truncate), $this->db()->isAtomic($truncate)]);

        try {
            $this->db()->transaction(static function (Connection $db) use ($truncate): void {
                $db->execute($truncate);

                throw new RuntimeException('undo');
            });
        } catch (\LogicException) {
            self::assertTrue($my);
        } catch (RuntimeException) {
            self::assertFalse($my);
        }

        self::assertCount(5, $this->db()->fetchAll(Sql::select('SELECT id FROM pdo_staff')));

        foreach ([true, false] as $i => $emulated) {
            $this->pdo()->setAttribute(PDO::ATTR_EMULATE_PREPARES, $emulated);
            $plus = new DbFunction('pdo_plus', ['n' => Column::integer()], Column::integer(), static fn ($a) => $a->n->plus($i + 1));
            $this->db()->execute(new CreateFunction($plus, orReplace: true));
            self::assertSame($i + 2, $this->db()->fetchValue(Sql::select("SELECT {$plus}(1) AS x")));
        }
    }

    #[TestDox('CREATE INDEX CONCURRENTLY that fails leaves nothing; what a lost connection has left is taken away by the next try')]
    public function testConcurrently(): void
    {
        $staff = self::staff();
        $index = new CreateIndex('pdo_team', $staff, [$staff->team], unique: true, concurrently: true);

        try {
            $this->db()->execute($index);
            self::fail('Teams repeat.');
        } catch (QueryException) {
        }

        self::assertSame([], $this->db()->schema()->brokenIndexes('pdo_staff'));
        self::assertTrue($this->db()->isAtomic($index));

        if ($this->db()->family() === 'postgres') {
            try {
                $this->db()->execute(new CompiledQuery('CREATE UNIQUE INDEX CONCURRENTLY pdo_team ON pdo_staff (team)'));
            } catch (QueryException) {
            }

            self::assertSame(['pdo_team'], $this->db()->schema()->brokenIndexes('pdo_staff'));
        }

        $this->db()->execute(Sql::statement('DELETE FROM pdo_staff WHERE id NOT IN (1, 4)'));
        $this->db()->execute($index);
        self::assertSame([], $this->db()->schema()->brokenIndexes('pdo_staff'));
        $this->expectException(QueryException::class);
        $this->db()->execute(Sql::insert("INSERT INTO pdo_staff (name, team, salary) VALUES ('New', 'a', 1)"));
    }

    protected function db(): Connection
    {
        return $this->db ?? throw new \LogicException('No connection.');
    }

    protected function pdo(): PDO
    {
        return $this->pdo ?? throw new \LogicException('No connection.');
    }

    private static function fails(): string
    {
        throw new RuntimeException('of the work');
    }
}
