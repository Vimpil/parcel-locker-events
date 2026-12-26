<?php

declare(strict_types=1);

namespace Lockers;

/**
 * Sends outbox messages at least once.
 *
 * Claiming and sending are separate steps, so no transaction stays open during a network call.
 * A claim is a lease: if the process dies, the message becomes available again by itself.
 */
final readonly class Relay
{
    /**
     * @param \Closure(string $messageId, string $topic, string $body): void $send throws when the message was not accepted
     * @param \Closure(string): void|null $checkpoint
     */
    public function __construct(
        private Database $db,
        private \Closure $send,
        private int $leaseMs = 30_000,
        private int $maxAttempts = 8,
        private int $retryBaseMs = 1_000,
        private int $longestPauseMs = 3_600_000,
        private ?\Closure $checkpoint = null,
    ) {
    }

    /** Handles one message. Returns false when none is due. */
    public function step(): bool
    {
        $message = $this->claim();
        if ($message === null) {
            return false;
        }
        $attempt = (int) $message['attempts'] + 1;
        if ($attempt > $this->maxAttempts) {
            // Only possible when earlier attempts died without reporting. Such a message may be what kills us.
            $this->failed((int) $message['id'], $attempt, 'every attempt ended without an answer');

            return true;
        }
        $this->reached('claimed');

        try {
            ($this->send)((string) $message['message_id'], (string) $message['topic'], (string) $message['body']);
        } catch (\Throwable $error) {
            $this->failed((int) $message['id'], $attempt, $error->getMessage());

            return true;
        }
        // A crash here means the message is sent again. The receiver recognizes it by message_id.
        $this->reached('sent, not recorded');
        $this->db->run("UPDATE outbox SET finished = 'sent', last_error = NULL WHERE id = ?", [$message['id']]);

        return true;
    }

    /** @return array<string, scalar|null>|null */
    private function claim(): ?array
    {
        return $this->db->transaction(function (): ?array {
            $message = $this->db->row(
                'SELECT id, message_id, topic, body, attempts
                   FROM outbox
                  WHERE finished IS NULL AND available_at <= UTC_TIMESTAMP(6)
                  ORDER BY available_at, id
                  LIMIT 1
                    FOR UPDATE SKIP LOCKED',
            );
            if ($message !== null) {
                $this->db->run(
                    'UPDATE outbox SET attempts = attempts + 1, available_at = UTC_TIMESTAMP(6) + INTERVAL ? MICROSECOND WHERE id = ?',
                    [$this->leaseMs * 1000, $message['id']],
                );
            }

            return $message;
        });
    }

    private function failed(int $id, int $attempt, string $error): void
    {
        $error = mb_substr($error, 0, 200);
        if ($attempt >= $this->maxAttempts) {
            $this->db->run("UPDATE outbox SET finished = 'gave_up', last_error = ? WHERE id = ? AND attempts = ? AND finished IS NULL", [$error, $id, $attempt]);

            return;
        }
        // Doubling pauses, with a random part so that messages which failed together do not return together.
        $pause = min($this->retryBaseMs * 2 ** min($attempt - 1, 20), $this->longestPauseMs);
        $this->db->run(
            // Only if the claim is still ours. When we were slower than the lease, somebody else is sending now.
            'UPDATE outbox SET last_error = ?, available_at = UTC_TIMESTAMP(6) + INTERVAL ? MICROSECOND WHERE id = ? AND attempts = ? AND finished IS NULL',
            [$error, random_int(intdiv($pause, 2), $pause) * 1000, $id, $attempt],
        );
    }

    private function reached(string $point): void
    {
        $this->checkpoint?->__invoke($point);
    }
}
