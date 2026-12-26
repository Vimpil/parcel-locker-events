<?php

declare(strict_types=1);

namespace Lockers;

use PDO;
use PDOException;
use PDOStatement;

/** The little that is needed on top of PDO: prepared queries and transactions that retry a deadlock. */
final class Database
{
    private const DUPLICATE_KEY = 1062;
    private const MISSING_PARENT = 1452;
    private const DEADLOCK = 1213;
    private const LOCK_TIMEOUT = 1205;

    public function __construct(public readonly PDO $pdo)
    {
    }

    public static function connect(string $dsn, string $user, #[\SensitiveParameter] string $password): self
    {
        $pdo = new PDO($dsn, $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        // READ COMMITTED takes no gap locks, which SKIP LOCKED readers would otherwise trip over.
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');

        return new self($pdo);
    }

    /** @param list<scalar|null> $values */
    public function run(string $sql, array $values = []): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($values);

        return $statement;
    }

    /**
     * @param list<scalar|null> $values
     *
     * @return array<string, scalar|null>|null
     */
    public function row(string $sql, array $values = []): ?array
    {
        return $this->run($sql, $values)->fetch() ?: null;
    }

    /**
     * Runs $work in a transaction. If the database picks it as the victim of a deadlock,
     * everything was rolled back, so it is safe to run again.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function transaction(callable $work, int $tries = 5): mixed
    {
        while (true) {
            $this->pdo->beginTransaction();
            try {
                $result = $work();
                $this->pdo->commit();

                return $result;
            } catch (\Throwable $error) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                if (--$tries === 0 || !self::is($error, self::DEADLOCK, self::LOCK_TIMEOUT)) {
                    throw $error;
                }
                usleep(random_int(1_000, 20_000));
            }
        }
    }

    public static function isDuplicate(\Throwable $error): bool
    {
        return self::is($error, self::DUPLICATE_KEY);
    }

    public static function isMissingParent(\Throwable $error): bool
    {
        return self::is($error, self::MISSING_PARENT);
    }

    private static function is(\Throwable $error, int ...$codes): bool
    {
        return $error instanceof PDOException && in_array($error->errorInfo[1] ?? null, $codes, true);
    }
}
