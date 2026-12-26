<?php

declare(strict_types=1);

namespace Lockers;

/**
 * Applies stored events, one locker at a time, strictly in the order of `seq`.
 *
 * The effect, the position and the outgoing message are committed together. A crash
 * at any point leaves either all three or none of them.
 *
 * An event that contradicts what we know is rejected and the locker continues. When our own code fails, the
 * event is kept, its locker pauses, and all other lockers continue: a defect must not stop the whole street.
 */
final class Processor
{
    /** @var list<string> lockers that had something to do when we looked last */
    private array $found = [];

    /** @var array{int, int}|null `last_seq` and `failures` of the locker we are trying, as we saw them under its lock */
    private ?array $trying = null;

    /** @param \Closure(string): void|null $checkpoint called at named points, so tests can kill the process there */
    public function __construct(private readonly Database $db, private readonly ?\Closure $checkpoint = null)
    {
    }

    /** Applies the next event of one locker. Returns false when there is nothing to do, or other workers are doing it. */
    public function step(): bool
    {
        for ($searched = false; ; $searched = true) {
            while (($locker = array_pop($this->found)) !== null) {
                try {
                    if ($this->applyNext($locker)) {
                        return true;
                    }
                } catch (\Throwable $error) {
                    // We never got as far as an event, so the locker is not to blame. The database is, and the worker stops.
                    [$lastSeq, $failures] = $this->trying ?? throw $error;
                    $this->reached('failed, not recorded');
                    // The rollback has given the locker back. If another worker or a person was faster, this is old news.
                    $this->db->run(
                        'UPDATE lockers SET failures = failures + 1, last_error = ?, retry_at = UTC_TIMESTAMP(6) + INTERVAL LEAST(POW(2, LEAST(failures, 9)), 300) SECOND WHERE id = ? AND last_seq = ? AND failures = ?',
                        [mb_substr($error->getMessage(), 0, 200), $locker, $lastSeq, $failures],
                    );

                    return true;
                }
            }
            if ($searched) {
                return false;
            }
            $this->found = $this->ready();
        }
    }

    /**
     * Some lockers whose next event has arrived. Looking for them locks nothing: a search that locks every locker it
     * passes makes the other workers believe that there is nothing to do. The answer serves many steps and gets
     * outdated, so applyNext() asks everything again under the lock. Each locker gets one turn per search, in random
     * order: workers rarely meet, and a busy locker cannot keep the others waiting.
     *
     * @return list<string>
     */
    private function ready(): array
    {
        return array_values(array_map(strval(...), $this->db->run(
            'SELECT l.id
               FROM (SELECT locker_id, MIN(seq) AS seq FROM inbox WHERE outcome IS NULL GROUP BY locker_id) waiting
               JOIN lockers l ON l.id = waiting.locker_id AND l.last_seq + 1 = waiting.seq
              WHERE l.retry_at IS NULL OR l.retry_at <= UTC_TIMESTAMP(6)
              ORDER BY RAND() LIMIT 100',
        )->fetchAll(\PDO::FETCH_COLUMN)));
    }

    private function applyNext(string $locker): bool
    {
        $this->trying = null;

        return $this->db->transaction(function () use ($locker): bool {
            // The join asks for exactly last_seq + 1, so a gap in the numbers is never passed over.
            $event = $this->db->row(
                'SELECT l.id, l.compartments, l.last_seq, l.failures, i.seq, i.type, i.body
                   FROM lockers l
                   JOIN inbox i ON i.locker_id = l.id AND i.seq = l.last_seq + 1
                  WHERE l.id = ? AND (l.retry_at IS NULL OR l.retry_at <= UTC_TIMESTAMP(6))
                    FOR UPDATE SKIP LOCKED',
                [$locker],
            );
            if ($event === null) {
                return false;
            }
            $this->trying = [(int) $event['last_seq'], (int) $event['failures']];

            /** @var array{parcel: string, compartment?: int, recipient?: string} $body */
            $body = json_decode((string) $event['body'], true, flags: JSON_THROW_ON_ERROR);
            $reason = $this->apply((string) $event['id'], (int) $event['compartments'], (string) $event['type'], $body);
            $this->reached('effect written');

            if ($reason === null) {
                $this->announce((string) $event['id'], (int) $event['seq'], (string) $event['type'], $body);
            }
            $this->db->run(
                'UPDATE inbox SET outcome = ?, reason = ? WHERE locker_id = ? AND seq = ?',
                [$reason === null ? 'applied' : 'rejected', $reason, $event['id'], $event['seq']],
            );
            $this->db->run('UPDATE lockers SET last_seq = ?, failures = 0, retry_at = NULL, last_error = NULL WHERE id = ?', [$event['seq'], $event['id']]);
            $this->reached('before commit');

            return true;
        });
    }

    /**
     * Returns null when applied, or the reason why the event contradicts what we know.
     *
     * @param array{parcel: string, compartment?: int, recipient?: string} $body
     */
    private function apply(string $locker, int $compartments, string $type, array $body): ?string
    {
        if ($type === 'parcel.placed') {
            $compartment = $body['compartment'] ?? 0;
            if ($compartment > $compartments) {
                return 'no such compartment';
            }
            try {
                $this->db->run(
                    "INSERT INTO parcels (code, locker_id, compartment, recipient, state) VALUES (?, ?, ?, ?, 'waiting')",
                    [$body['parcel'], $locker, $compartment, $body['recipient'] ?? ''],
                );
            } catch (\PDOException $error) {
                if (Database::isDuplicate($error)) {
                    return 'parcel already known, or compartment occupied';
                }
                throw $error;
            }

            return null;
        }

        $changed = $this->db->run(
            "UPDATE parcels SET state = ? WHERE code = ? AND locker_id = ? AND state = 'waiting'",
            [$type === 'parcel.collected' ? 'collected' : 'removed', $body['parcel'], $locker],
        )->rowCount();

        return $changed === 1 ? null : 'parcel is not waiting in this locker';
    }

    /** @param array{parcel: string, compartment?: int, recipient?: string} $body */
    private function announce(string $locker, int $seq, string $type, array $body): void
    {
        $topic = $type === 'parcel.placed' ? 'pickup.ready' : 'parcel.closed';
        $this->db->run(
            'INSERT INTO outbox (message_id, topic, body, available_at) VALUES (?, ?, ?, UTC_TIMESTAMP(6))',
            // The id comes from the event, so a message keeps its id however often it is sent.
            ["$locker:$seq", $topic, json_encode(['locker' => $locker, 'type' => $type] + $body, JSON_THROW_ON_ERROR)],
        );
    }

    private function reached(string $point): void
    {
        $this->checkpoint?->__invoke($point);
    }
}
