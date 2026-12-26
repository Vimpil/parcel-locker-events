<?php

declare(strict_types=1);

namespace Lockers;

/** Every locker has its own token. The database only knows its hash, so a copy of the database opens nothing. */
final readonly class Access
{
    public function __construct(private Database $db)
    {
    }

    /** Adds a locker, or gives an existing one a new token. The token is shown once and cannot be read again. */
    public function register(string $locker, int $compartments, #[\SensitiveParameter] ?string $token = null): string
    {
        // 256 random bits need no slow password hash: nobody can guess them.
        $token ??= bin2hex(random_bytes(32));
        $this->db->run(
            'INSERT INTO lockers (id, compartments, token_hash) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE compartments = VALUES(compartments), token_hash = VALUES(token_hash)',
            [$locker, $compartments, hash('sha256', $token, true)],
        );

        return $token;
    }

    /** Says the same for an unknown locker and a wrong token, so nobody can find out which lockers exist. */
    public function allows(string $locker, #[\SensitiveParameter] string $token): bool
    {
        $row = $this->db->row('SELECT token_hash FROM lockers WHERE id = ?', [$locker]);

        return hash_equals((string) ($row['token_hash'] ?? str_repeat("\0", 32)), hash('sha256', $token, true));
    }
}
