<?php

declare(strict_types=1);

namespace Lockers;

/**
 * What a person has to know and can do. The rest repairs itself; these three things do not:
 * an event that never arrives, an event our code cannot process, and a message nobody accepts.
 */
final readonly class Operations
{
    public function __construct(private Database $db)
    {
    }

    /**
     * Lockers that wait for a missing event. Normal for a moment, a problem after a while.
     *
     * @return list<array{locker: string, missing: int, waiting: int, seconds: int}>
     */
    public function gaps(): array
    {
        $rows = $this->db->run(
            'SELECT l.id, l.last_seq + 1 AS missing, COUNT(*) AS waiting,
                    TIMESTAMPDIFF(SECOND, MIN(i.received_at), UTC_TIMESTAMP(6)) AS seconds
               FROM lockers l
               JOIN inbox i ON i.locker_id = l.id AND i.seq > l.last_seq
              WHERE NOT EXISTS (SELECT 1 FROM inbox n WHERE n.locker_id = l.id AND n.seq = l.last_seq + 1)
              GROUP BY l.id, l.last_seq
              ORDER BY seconds DESC, l.id',
        )->fetchAll();

        return array_map(static fn (array $row): array => [
            'locker' => (string) $row['id'],
            'missing' => (int) $row['missing'],
            'waiting' => (int) $row['waiting'],
            'seconds' => (int) $row['seconds'],
        ], array_values($rows));
    }

    /** @return list<array{locker: string, seq: int, failures: int, error: string}> */
    public function failing(): array
    {
        $rows = $this->db->run('SELECT id, last_seq + 1 AS seq, failures, last_error FROM lockers WHERE failures > 0 ORDER BY id')->fetchAll();

        return array_map(static fn (array $row): array => [
            'locker' => (string) $row['id'],
            'seq' => (int) $row['seq'],
            'failures' => (int) $row['failures'],
            'error' => (string) $row['last_error'],
        ], array_values($rows));
    }

    /** @return list<array{message: string, attempts: int, error: string}> */
    public function givenUp(): array
    {
        $rows = $this->db->run("SELECT message_id, attempts, last_error FROM outbox WHERE finished = 'gave_up' ORDER BY id")->fetchAll();

        return array_map(static fn (array $row): array => [
            'message' => (string) $row['message_id'],
            'attempts' => (int) $row['attempts'],
            'error' => (string) $row['last_error'],
        ], array_values($rows));
    }

    /**
     * Continues without the event this locker is waiting for or failing at. The decision is recorded in the inbox,
     * so a late arrival of the real event is refused as a conflict instead of being applied out of order.
     */
    public function skip(string $locker, int $seq, string $reason): void
    {
        $this->db->transaction(function () use ($locker, $seq, $reason): void {
            $next = $this->db->row('SELECT last_seq + 1 AS seq FROM lockers WHERE id = ? FOR UPDATE', [$locker]);
            // Naming the number protects against skipping one event too many when two people do it at once.
            if ($next === null || (int) $next['seq'] !== $seq) {
                throw new \DomainException($next === null ? 'Unknown locker' : "The next event of $locker is {$next['seq']}, not $seq");
            }
            $reason = mb_substr("skipped: $reason", 0, 200);
            $this->db->run(
                "INSERT INTO inbox (locker_id, seq, type, body, digest, received_at, outcome, reason)
                 VALUES (?, ?, 'skipped', '{}', '', UTC_TIMESTAMP(6), 'rejected', ?)
                 ON DUPLICATE KEY UPDATE outcome = 'rejected', reason = ?",
                [$locker, $seq, $reason, $reason],
            );
            $this->db->run('UPDATE lockers SET last_seq = ?, failures = 0, retry_at = NULL, last_error = NULL WHERE id = ?', [$seq, $locker]);
        });
    }

    /** Gives a message that was given up all its attempts again. */
    public function resend(string $messageId): bool
    {
        return $this->db->run(
            "UPDATE outbox SET finished = NULL, attempts = 0, available_at = UTC_TIMESTAMP(6) WHERE message_id = ? AND finished = 'gave_up'",
            [$messageId],
        )->rowCount() === 1;
    }
}
