<?php

declare(strict_types=1);

namespace EugeneErg\PreparerPdo;

use EugeneErg\PreparerPdo\Execution\MySqlExecution;
use EugeneErg\PreparerPdo\Execution\PostgresExecution;
use EugeneErg\PreparerPdo\Execution\StandardExecution;
use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Compiler\Compiler;
use EugeneErg\Preparer\Enum\IsolationLevel;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\Function\Greater;
use EugeneErg\Preparer\Expression\Param;
use EugeneErg\Preparer\Exception\QueryException;
use EugeneErg\Preparer\Plan\Plan;
use EugeneErg\Preparer\Plan\Transaction;
use EugeneErg\Preparer\Query\Explain;
use EugeneErg\Preparer\Query\Listen;
use EugeneErg\Preparer\Query\LockTable;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Query\Unlisten;
use EugeneErg\Preparer\Schema\NamedLock;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Query\Statement;
use EugeneErg\Preparer\Schema\SchemaReader;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;
use LogicException;
use PDO;
use PDOException;

/**
 * Runs statements of eugeneerg/preparer on a PDO connection. The dialect and its version come from the connection itself.
 *
 *     $db = new Connection($pdo);
 *     $rows = $db->fetchAll($query);                 // rows with PHP types
 *     $orders = $db->fetchAll($query, class: Order::class); // objects, with a RowMapper
 *     $count = $db->execute($update);                // affected rows
 *
 * Values not bound yet (:name left open) are given in $bind.
 */
final class Connection
{
    private readonly Compiler $compiler;

    private readonly StandardExecution $execution;

    private readonly Session $session;

    /** listen() is not over. */
    private bool $listening = false;

    public function __construct(
        PDO $pdo,
        ?Compiler $compiler = null,
        private readonly ?RowMapper $mapper = null,
    ) {
        [$this->compiler, $this->execution] = self::of($pdo, $compiler);
        $this->session = new Session($pdo, $this->execution);
    }

    /** The schema as the database has it: tables(), table('users') as a Table, schemas(). */
    public function schema(): SchemaReader
    {
        return new SchemaReader($this->session->send(...), $this->compiler->schema());
    }

    /** For the state the connection is in now: a query may be written otherwise in an open transaction (docs/search.md of preparer). */
    public function compile(Statement $statement): CompiledQuery
    {
        return $this->compiler->plan($statement)->compile($this->session->send(...), $this->inTransaction());
    }

    /**
     * @template T of object
     * @param array<string, int|float|string|bool|\BackedEnum|\DateTimeInterface|\DateInterval|list<mixed>|null> $bind values for :name parameters left open
     * @param class-string<T>|null $class
     * @return ($class is null ? list<array<string, mixed>> : list<T>)
     */
    public function fetchAll(Statement|CompiledQuery $statement, array $bind = [], ?string $class = null): array
    {
        $rows = $this->session->perform($this->plan($statement), $bind)->rows();

        return $class === null ? $rows : array_map(fn (array $row): object => $this->map($row, $class), $rows);
    }

    /**
     * The rows one by one, from one snapshot of the database, not all in memory at once. Until it is read to its end (or the loop is left), the connection is the
     * cursor's: another query through it is an error, not lost rows.
     *
     * @template T of object
     * @param array<string, int|float|string|bool|\BackedEnum|\DateTimeInterface|\DateInterval|list<mixed>|null> $bind
     * @param class-string<T>|null $class
     * @return ($class is null ? \Generator<int, array<string, mixed>> : \Generator<int, T>)
     */
    public function cursor(Statement|CompiledQuery $statement, array $bind = [], ?string $class = null, int $batch = 1000): \Generator
    {
        if (!$statement instanceof SelectQuery && !$statement instanceof CompiledQuery) {
            throw new LogicException('A cursor reads a SELECT.');
        }

        $compiled = ($statement instanceof CompiledQuery ? $statement : $this->compile($statement))->ready($bind, $this->inTransaction());

        foreach ($this->execution->stream($this->session, $compiled, $this->compiler->schema(), $batch) as $row) {
            yield $class === null ? $row : $this->map($row, $class);
        }
    }

    /**
     * The rows one by one, in portions of $size by a unique, NOT NULL key of the query: WHERE key > the
     * last one ORDER BY key LIMIT $size, again and again. No long transaction and the connection is free
     * between portions — but it is not one snapshot: rows changed meanwhile may come or go.
     *
     * @template T of object
     * @param array<string, int|float|string|bool|\BackedEnum|\DateTimeInterface|\DateInterval|list<mixed>|null> $bind
     * @param class-string<T>|null $class
     * @return ($class is null ? \Generator<int, array<string, mixed>> : \Generator<int, T>)
     */
    public function chunks(SelectQuery $query, AbstractType $by, int $size = 1000, array $bind = [], ?string $class = null): \Generator
    {
        $field = $by->expression;
        $column = $field instanceof Field && $field->source instanceof Table
            ? ($field->source->getColumns()[$field->name] ?? null)
            : null;

        if ($column === null || $column->nullable || !($column->primaryKey || $column->unique)) {
            throw new LogicException('chunks() goes by a unique NOT NULL column of a described table; for anything else use cursor().');
        }

        if ($query->getSelect() === []) {
            throw new LogicException('chunks() of a query that selects nothing.');
        }

        $key = 'preparer_key';
        $page = static function (bool $first) use ($query, $by, $size, $key): SelectQuery {
            // the rows of the query; what it takes of them is taken out by the compiler (objects, not aliases)
            $outer = (new Rows(limit: $size))->from($query->query->getListed())->orderBy($by);
            $outer = $first ? $outer : $outer->where(new BooleanType(new Greater($by->expression, new Param($key))));

            return $query->also($key, $by, $outer);
        };
        $first = $this->compile($page(true));
        $next = $this->compile($page(false));
        $last = null;

        do {
            $rows = $this->fetchAll($last === null ? $first : $next, $last === null ? $bind : [...$bind, $key => $last]);

            foreach ($rows as $row) {
                $last = $row[$key];
                unset($row[$key]);
                yield $class === null ? $row : $this->map($row, $class);
            }
        } while (count($rows) === $size);
    }

    /**
     * The first row, or null.
     *
     * @template T of object
     * @param array<string, int|float|string|bool|\BackedEnum|\DateTimeInterface|\DateInterval|list<mixed>|null> $bind
     * @param class-string<T>|null $class
     * @return ($class is null ? array<string, mixed>|null : T|null)
     */
    public function fetchOne(Statement|CompiledQuery $statement, array $bind = [], ?string $class = null): array|object|null
    {
        return $this->fetchAll($statement, $bind, $class)[0] ?? null;
    }

    /**
     * The first column of the first row, of its PHP type; null without rows.
     *
     * @param array<string, int|float|string|bool|\BackedEnum|\DateTimeInterface|\DateInterval|list<mixed>|null> $bind
     */
    public function fetchValue(Statement|CompiledQuery $statement, array $bind = []): mixed
    {
        $row = $this->fetchOne($statement, $bind);

        return $row === null ? null : (array_values($row)[0] ?? null);
    }

    /**
     * INSERT / UPDATE / DELETE: the number of affected rows.
     *
     * @param array<string, int|float|string|bool|\BackedEnum|\DateTimeInterface|\DateInterval|list<mixed>|null> $bind
     */
    public function execute(Statement|CompiledQuery $statement, array $bind = []): int
    {
        return $this->session->perform($this->plan($statement), $bind)->count;
    }

    private function plan(Statement|CompiledQuery $statement): Plan
    {
        if ($statement instanceof LockTable) {
            $this->execution->checkLockTable($this->session->isolation());
        }

        return $this->compiler->plan($statement);
    }

    /**
     * How the database is going to do the query, in its own words (docs/explain.md of preparer).
     *
     * @param bool $analyze run it, to know the time too: a change is made then
     * @param array<string, int|float|string|bool|\BackedEnum|\DateTimeInterface|\DateInterval|list<mixed>|null> $bind
     */
    public function explain(Statement $query, bool $analyze = false, array $bind = []): string
    {
        $plan = $this->fetchValue(new Explain($query, $analyze), $bind);

        return is_string($plan) ? $plan : throw new LogicException('A plan is a text.');
    }

    /**
     * Runs $work while no one else has the lock, and gives it back whatever comes of the work.
     *
     * @template T
     * @param callable(self): T $work
     * @param int|null $wait seconds for the lock to become free: 0 — none, null — as long as it takes
     * @return T
     * @throws LockNotTaken
     */
    public function withLock(NamedLock $lock, callable $work, ?int $wait = null): mixed
    {
        if ($this->inTransaction()) {
            throw new LogicException('withLock() inside a transaction would give the lock back before COMMIT: the next would begin not seeing what is done. Open the transaction inside of it.');
        }

        if ($this->fetchValue(new SelectQuery(['taken' => $lock->take($wait)])) !== true) {
            throw new LockNotTaken($lock, $wait ?? 0);
        }

        try {
            $result = $work($this);
        } catch (\Throwable $e) {
            try {
                $this->execute(new SelectQuery(['released' => $lock->release()]));
            } catch (\Throwable) {
                // what went wrong first; with the connection gone the lock is free by itself
            }

            throw $e;
        }

        $this->execute(new SelectQuery(['released' => $lock->release()]));

        return $result;
    }

    /**
     * Messages of other connections as they come, new Notify('orders.paid', '5') (docs/notify.md of preparer). PostgreSQL's.
     *
     *     foreach ($db->listen('orders.paid', wait: 30) as $message) { … $message->text … }
     *
     * It listens from this call on, till the loop is over or left. The connection is free for queries meanwhile.
     *
     * @param string|non-empty-list<string> $channels
     * @param float|null $wait seconds without a message after which the loop is over; null — it waits on
     * @return \Generator<int, Message>
     */
    public function listen(string|array $channels, ?float $wait = null): \Generator
    {
        if ($this->inTransaction()) {
            throw new LogicException('Messages do not come inside a transaction: listen outside of it.');
        }

        if ($this->listening) {
            throw new LogicException('This connection listens already: give all the channels at once, listen([\'a\', \'b\']).');
        }

        $channels = is_array($channels) ? $channels : [$channels];

        foreach ($channels as $channel) {
            $this->execute(new Listen($channel));
        }

        return $this->heard($channels, $wait);
    }

    /**
     * @param list<string> $channels
     * @return \Generator<int, Message>
     */
    private function heard(array $channels, ?float $wait): \Generator
    {
        $this->listening = true;

        try {
            for ($since = microtime(true); ; ) {
                $left = $wait === null ? 1.0 : $since + $wait - microtime(true);
                // a second at a time: signals to the process are handled in between
                $message = $this->execution->hear($this->session->pdo, max(0.0, min(1.0, $left)));

                if ($message !== null) {
                    yield $message;
                    $since = microtime(true);
                } elseif ($left <= 0) {
                    return;
                }
            }
        } finally {
            $this->listening = false;

            try {
                foreach ($channels as $channel) {
                    $this->execute(new Unlisten($channel));
                }

                while ($this->execution->hear($this->session->pdo, 0.0) !== null) {
                    // those that came and were not taken are not for the next listen()
                }
            } catch (QueryException|PDOException) {
                // the connection is gone, or its transaction has failed
            }
        }
    }

    /**
     * Runs $work in a transaction: committed when it returns, rolled back when it throws.
     * Inside another transaction it is a savepoint: its own failure rolls back only its own changes.
     *
     * $attempts: the whole transaction is run again (up to that many times in all) when the database
     * aborts it to resolve a conflict — a serialization failure or a deadlock (SQLSTATE 40001, 40P01).
     * Only for the outermost one: a savepoint cannot be retried alone, the outer transaction is gone.
     *
     * @template T
     * @param callable(self): T $work
     * @return T
     */
    public function transaction(
        callable $work,
        ?IsolationLevel $isolation = null,
        bool $readOnly = false,
        int $attempts = 1,
    ): mixed {
        return $this->session->transaction(fn (): mixed => $work($this), $isolation, $readOnly, $attempts);
    }

    /** Opens a transaction, or a savepoint inside the one already open. Prefer transaction(). */
    public function begin(?IsolationLevel $isolation = null, bool $readOnly = false): void
    {
        $this->session->begin($isolation, $readOnly);
    }

    public function commit(): void
    {
        $this->session->commit();
    }

    public function rollBack(): void
    {
        $this->session->rollBack();
    }

    /** Which database it is, as RawDdl and the bodies of CreateFunction name it: 'postgres', 'mysql'. */
    public function family(): string
    {
        return $this->compiler->schema()->family();
    }

    /**
     * Whether the statement can be a part of a transaction, undone with it. Not in MySQL for DDL and rights: they commit
     * what is open, and execute() refuses them there. Not in PostgreSQL for CREATE INDEX CONCURRENTLY and databases.
     */
    public function isTransactional(Statement $statement): bool
    {
        return $this->compiler->plan($statement)->transaction !== Transaction::Outside;
    }

    /**
     * Whether after an error nothing of the statement is left, so that it can be run again. Not so where it can stop
     * halfway: DDL that takes several statements in MySQL. What is cleaned up here is not left, as the broken index of
     * CREATE INDEX CONCURRENTLY.
     */
    public function isAtomic(Statement $statement): bool
    {
        return $this->compiler->plan($statement)->isAtomic($this->session->send(...));
    }

    public function inTransaction(): bool
    {
        return $this->session->inTransaction();
    }

    /**
     * @template T of object
     * @param array<string, mixed> $row
     * @param class-string<T> $class
     * @return T
     */
    private function map(array $row, string $class): object
    {
        if ($this->mapper === null) {
            throw new LogicException('Rows as objects need a RowMapper, e.g. eugeneerg/preparer-assert.');
        }

        return $this->mapper->map($row, $class);
    }

    /**
     * The one place that asks which database it is.
     *
     * @return array{Compiler, StandardExecution}
     */
    private static function of(PDO $pdo, ?Compiler $compiler): array
    {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        // a compiler given remembers what it has read of the database: a copy, as another connection may be to another
        return match (true) {
            $driver === 'pgsql' => [$compiler === null ? PostgresExecution::compiler($pdo) : clone $compiler, new PostgresExecution()],
            $driver === 'mysql' => [$compiler === null ? MySqlExecution::compiler($pdo) : clone $compiler, new MySqlExecution()],
            $compiler !== null => [clone $compiler, new StandardExecution()],
            default => throw new LogicException(sprintf('No compiler for PDO driver "%s".', is_string($driver) ? $driver : '?')),
        };
    }
}
