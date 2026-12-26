<?php

declare(strict_types=1);

/*
 * Tests that never fail prove nothing. This script removes one safeguard at a time in a temporary
 * copy of the project and checks that the test suite notices each of them.
 *
 * "php tests/sabotage.php 2/3" does the second third, so that several databases can share the work.
 */

// Name => [file, what to replace (once in the file), replacement]
$changes = [
    'announce outside the transaction' => ['src/Processor.php', "\$this->reached('before commit');", "\$this->db->pdo->commit(); \$this->reached('before commit'); \$this->db->pdo->beginTransaction();"],
    'process without locking the locker' => ['src/Processor.php', 'FOR UPDATE SKIP LOCKED', ''],
    'ignore gaps in the numbering' => ['src/Processor.php', [' AND l.last_seq + 1 = waiting.seq', 'i.seq = l.last_seq + 1'], ['', 'i.seq > l.last_seq']],
    'treat every repeat as identical' => ['src/Receiver.php', 'hash_equals((string) $stored[\'digest\'], $event->digest())', 'true'],
    'claim messages without a lease' => ['src/Relay.php', '[$this->leaseMs * 1000, $message[', '[0, $message['],
    'record as sent before sending' => ['src/Relay.php', "\$this->reached('claimed');", "\$this->db->run(\"UPDATE outbox SET finished = 'sent' WHERE id = ?\", [\$message['id']]); \$this->reached('claimed');"],
    'never give up' => ['src/Relay.php', 'if ($attempt >= $this->maxAttempts) {', 'if ($attempt >= 50) {'],
    'allow two parcels in a compartment' => ['database/schema.sql', 'UNIQUE KEY one_parcel_per_compartment (occupies)', 'KEY one_parcel_per_compartment (occupies)'],
    'a worker locks more than its own locker' => ['src/Processor.php', ['JOIN inbox i ON i.locker_id = l.id', 'WHERE l.id = ? AND ('], ['STRAIGHT_JOIN inbox i ON i.locker_id = l.id', 'WHERE l.id >= ? AND (']],
    'a busy locker keeps the others waiting' => ['src/Processor.php', 'ORDER BY RAND() LIMIT 100', 'ORDER BY l.id LIMIT 1'],
    'trust an old search' => ['src/Processor.php', 'l.id = ? AND (l.retry_at IS NULL OR l.retry_at <= UTC_TIMESTAMP(6))', 'l.id = ?'],
    'a locker with a defect does not pause' => ['src/Processor.php', '(POW(2, LEAST(failures, 9)), 300)', '(0, 300)'],
    'a locker that fails for days stops the worker' => ['src/Processor.php', 'LEAST(failures, 9)', 'failures'],
    'a late failure is written over what happened since' => ['src/Processor.php', [' AND last_seq = ? AND failures = ?', ', $locker, $lastSeq, $failures]'], ['', ', $locker]']],
    'a failure is counted for the wrong event' => ['src/Processor.php', [' AND last_seq = ? AND failures = ?', ', $locker, $lastSeq, $failures]'], [' AND failures = ?', ', $locker, $failures]']],
    'a failure from an old claim changes the new one' => ['src/Relay.php', "WHERE id = ? AND attempts = ? AND finished IS NULL',\n            [\$error, random_int(intdiv(\$pause, 2), \$pause) * 1000, \$id, \$attempt]", "WHERE id = ? AND finished IS NULL',\n            [\$error, random_int(intdiv(\$pause, 2), \$pause) * 1000, \$id]"],
    'pauses grow without end' => ['src/Relay.php', 'min($this->retryBaseMs * 2 ** min($attempt - 1, 20), $this->longestPauseMs)', '$this->retryBaseMs * 2 ** ($attempt - 1)'],
    'answer 200 when the database is down' => ['public/index.php', "http_response_code(503);\nset_exception_handler", 'set_exception_handler'],
    'accept events with any token' => ['public/index.php', "if (!(new Access(\$db))->allows(\$match[1], (string) \$token)) {", 'if (false) {'],
    'mistake KX-1 for kx-1' => ['database/schema.sql', "    code        VARCHAR(32)       NOT NULL PRIMARY KEY", "    code        VARCHAR(32) COLLATE utf8mb4_general_ci NOT NULL PRIMARY KEY"],
    'skip an event that nobody named' => ['src/Operations.php', "(int) \$next['seq'] !== \$seq", 'false'],
];

[$part, $parts] = array_map(intval(...), explode('/', $argv[1] ?? '1/1'));
$names = array_keys($changes);
$changes = array_filter($changes, static fn (string $name): bool => array_search($name, $names, true) % $parts === $part - 1, ARRAY_FILTER_USE_KEY);
$root = dirname(__DIR__);
$copy = sys_get_temp_dir() . '/lockers-sabotage-' . bin2hex(random_bytes(6));
mkdir($copy);
passthru(sprintf('cd %s && cp -R bootstrap.php phpunit.xml.dist public src tests database vendor %s', escapeshellarg($root), escapeshellarg($copy)), $status);
if ($status !== 0) {
    exit(1);
}

$run = static function () use ($copy): ?string {
    // Without a safeguard some tests wait for a lock or for a result that never comes. Hanging counts as failing.
    exec('cd ' . escapeshellarg($copy) . ' && timeout 60 ' . escapeshellarg(PHP_BINARY) . ' vendor/bin/phpunit --order-by=defects,duration --stop-on-defect 2>&1', $output, $status);
    preg_match('/^1\) \S+::(\w+)/m', implode("\n", $output), $by);

    return $status === 0 ? null : $by[1] ?? 'time limit';
};

$missed = 0;
try {
    if (($by = $run()) !== null) {
        echo "The unchanged tests fail ($by). Fix that first.\n";
        exit(1);
    }
    foreach ($changes as $name => [$file, $from, $to]) {
        $original = (string) file_get_contents("$copy/$file");
        if (array_filter((array) $from, static fn (string $part): bool => substr_count($original, $part) !== 1) !== []) {
            echo "OUTDATED  $name: the code to change was not found once in $file\n";
            ++$missed;
            continue;
        }
        file_put_contents("$copy/$file", str_replace($from, $to, $original));
        $by = $run();
        file_put_contents("$copy/$file", $original);
        $missed += $by === null ? 1 : 0;
        echo $by === null ? "NOT NOTICED  $name\n" : "noticed  $name\n         by $by\n";
    }
} finally {
    exec('rm -rf ' . escapeshellarg($copy));
}
echo $missed === 0 ? 'All ' . count($changes) . " were noticed.\n" : "$missed problems.\n";
exit($missed === 0 ? 0 : 1);
