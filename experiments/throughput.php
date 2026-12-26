<?php

declare(strict_types=1);

/*
 * How many events per second do the workers apply, and what do lockers cost that have nothing to report?
 *
 *     DB_DSN='mysql:host=127.0.0.1;port=3306;dbname=lockers_test' php experiments/throughput.php
 *
 * It empties the database, whose name must end in _test. The numbers depend on the disk: each event is one commit.
 */

use Lockers\Access;
use Lockers\Event;
use Lockers\Processor;
use Lockers\Receiver;

require __DIR__ . '/../bootstrap.php';

const EVENTS = 3_000;
const BUSY_LOCKERS = 100;

if (($argv[1] ?? '') === 'worker') {
    $processor = new Processor(database());
    while (microtime(true) < (float) $argv[2]);
    $db = database();
    do {
        while ($processor->step());
    } while ($db->row('SELECT 1 FROM inbox WHERE outcome IS NULL LIMIT 1') !== null);
    echo json_encode(microtime(true));
    exit;
}

$db = database();
if (!str_ends_with((string) $db->run('SELECT DATABASE()')->fetchColumn(), '_test')) {
    fwrite(STDERR, "The name of the database must end in _test.\n");
    exit(2);
}
$setting = $db->row('SELECT VERSION() AS version, @@innodb_flush_log_at_trx_commit AS flush');
printf("%s, innodb_flush_log_at_trx_commit = %s, %d events from %d lockers\n\n", $setting['version'] ?? '', $setting['flush'] ?? '', EVENTS, BUSY_LOCKERS);
echo "| Registered lockers | Workers | Received per second (one sender) | Applied per second |\n|---:|---:|---:|---:|\n";

foreach ([[100, 1], [100, 2], [100, 4], [10_000, 1], [10_000, 4]] as [$lockers, $workers]) {
    $db->pdo->exec('DROP TABLE IF EXISTS deliveries, outbox, parcels, inbox, lockers');
    $db->pdo->exec((string) file_get_contents(__DIR__ . '/../database/schema.sql'));
    $db->pdo->beginTransaction();
    for ($i = 0; $i < $lockers; ++$i) {
        $db->run("INSERT INTO lockers (id, compartments, token_hash) VALUES (?, 100, '')", [sprintf('L%05d', $i)]);
    }
    $db->pdo->commit();
    $db->run('ANALYZE TABLE lockers')->fetchAll();

    $receiver = new Receiver($db);
    $start = microtime(true);
    for ($n = 0; $n < EVENTS; ++$n) {
        // The busy lockers are spread over all of them. Each parcel is placed and then collected.
        $locker = intdiv($lockers, BUSY_LOCKERS) * ($n % BUSY_LOCKERS);
        $seq = intdiv($n, BUSY_LOCKERS) + 1;
        $body = ['parcel' => "P$locker-" . intdiv($seq + 1, 2)] + ($seq % 2 ? ['compartment' => 1, 'recipient' => 'x'] : []);
        $receiver->receive(Event::fromArray(sprintf('L%05d', $locker), ['seq' => $seq, 'type' => $seq % 2 ? 'parcel.placed' : 'parcel.collected', 'body' => $body]));
    }
    $received = EVENTS / (microtime(true) - $start);

    $start = microtime(true) + 0.3;
    $running = [];
    for ($i = 0; $i < $workers; ++$i) {
        $process = proc_open([PHP_BINARY, __FILE__, 'worker', (string) $start], [1 => ['pipe', 'w']], $pipes);
        $running[] = [is_resource($process) ? $process : throw new RuntimeException('Cannot start a worker'), $pipes[1]];
    }
    $end = $start;
    foreach ($running as [$process, $output]) {
        $end = max($end, (float) stream_get_contents($output));
        proc_close($process);
    }
    $left = $db->run('SELECT COUNT(*) FROM inbox WHERE outcome IS NULL')->fetchColumn();
    $rejected = $db->run("SELECT COUNT(*) FROM inbox WHERE outcome = 'rejected'")->fetchColumn();
    if ($left !== 0 || $rejected !== 0) {
        fwrite(STDERR, "$left events left, $rejected rejected: this measurement is not valid.\n");
        exit(1);
    }
    printf("| %s | %d | %s | %s |\n", number_format($lockers), $workers, number_format($received), number_format(EVENTS / ($end - $start)));
}
