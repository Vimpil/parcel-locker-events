<?php

declare(strict_types=1);

namespace Lockers;

/** Stores an event and nothing else, so the locker gets its answer quickly and can stop repeating. */
final readonly class Receiver
{
    public function __construct(private Database $db)
    {
    }

    public function receive(Event $event): Received
    {
        try {
            // Insert first and look later. Looking first would leave a moment in which two copies both see nothing.
            $this->db->run(
                'INSERT INTO inbox (locker_id, seq, type, body, digest, received_at) VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(6))',
                [$event->lockerId, $event->seq, $event->type, json_encode($event->body, JSON_THROW_ON_ERROR), $event->digest()],
            );

            return Received::New;
        } catch (\PDOException $error) {
            if (Database::isMissingParent($error)) {
                return Received::UnknownLocker;
            }
            if (!Database::isDuplicate($error)) {
                throw $error;
            }
        }

        $stored = $this->db->row('SELECT digest FROM inbox WHERE locker_id = ? AND seq = ?', [$event->lockerId, $event->seq]);

        return $stored !== null && hash_equals((string) $stored['digest'], $event->digest()) ? Received::Repeat : Received::Conflict;
    }
}
