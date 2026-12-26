<?php

declare(strict_types=1);

/*
 * One real process for CrashTest. It either receives a list of events (stdin, one JSON per line)
 * or processes and sends until a stop file appears.
 * At every checkpoint it kills itself with SIGKILL with the given probability: no cleanup code runs.
 */

use Lockers\Event;
use Lockers\Processor;
use Lockers\Received;
use Lockers\Receiver;
use Lockers\Relay;

require __DIR__ . '/../../bootstrap.php';

[, $role, $seed, $killPercent, $stopFile] = $_SERVER['argv'];
mt_srand((int) $seed);
$db = database();

if ($role === 'receive') {
    $receiver = new Receiver($db);
    while (($line = fgets(STDIN)) !== false) {
        $input = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        $answer = $receiver->receive(Event::fromArray($input['locker'], $input));
        if (!in_array($answer, [Received::New, Received::Repeat], true)) {
            fwrite(STDERR, "unexpected answer {$answer->name}\n");
            exit(1);
        }
    }
    exit(0);
}

$maybeDie = static function () use ($killPercent): void {
    if (mt_rand(1, 100) <= (int) $killPercent) {
        posix_kill(posix_getpid(), SIGKILL);
    }
};
$processor = new Processor($db, $maybeDie);
$remote = database();
$relay = new Relay($db, static function (string $id) use ($remote): void {
    if (mt_rand(1, 10) === 1) {
        throw new RuntimeException('simulated network error');
    }
    $remote->run('INSERT INTO deliveries (message_id) VALUES (?)', [$id]);
}, leaseMs: 200, maxAttempts: 1000, retryBaseMs: 20, checkpoint: $maybeDie);

while (!file_exists($stopFile)) {
    $busy = $processor->step();
    $busy = $relay->step() || $busy;
    if (!$busy) {
        usleep(5_000);
    }
}
