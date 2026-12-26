<?php

declare(strict_types=1);

namespace Lockers\Tests;

use Lockers\Access;
use Lockers\Tests\Support\DatabaseTestCase;

/**
 * Several receivers and workers run as separate processes. Events arrive shuffled and repeated,
 * workers are killed at random points, and the result must equal a run in which nothing went wrong.
 */
final class CrashTest extends DatabaseTestCase
{
    private const LOCKERS = 6;
    private const EVENTS_PER_LOCKER = 60;
    private const COMPARTMENTS = 4;

    public function testTheResultIsTheSameAsWithoutAnyFailure(): void
    {
        $seed = (int) (getenv('CRASH_SEED') ?: random_int(1, 1_000_000));
        $context = "Repeat this run with CRASH_SEED=$seed";
        mt_srand($seed);

        $this->db->run('DELETE FROM lockers');
        $events = [];
        for ($i = 1; $i <= self::LOCKERS; ++$i) {
            (new Access($this->db))->register("L$i", self::COMPARTMENTS);
            array_push($events, ...self::randomHistory("L$i"));
        }
        [$parcels, $messages] = self::inOrderResult($events);

        $workers = $this->deliverAndProcess($events, $seed);

        self::assertSame(count($events), $this->value('SELECT COUNT(*) FROM inbox'), $context);
        self::assertSame($parcels, $this->parcels(), $context);
        self::assertSame(0, $this->value('SELECT COUNT(*) FROM lockers WHERE failures > 0'), $context);
        self::assertSame($messages, $this->ids('SELECT DISTINCT message_id FROM deliveries'), $context);
        self::assertSame($messages, $this->ids("SELECT message_id FROM outbox WHERE finished = 'sent'"), $context);
        self::assertGreaterThan(0, $workers['killed'], "no worker was killed, so this run proved nothing. $context");

        fwrite(STDERR, sprintf(
            "\n[crash test] seed %d: %d events, %d deliveries to the inbox, %d workers killed, %d messages, %d sent more than once\n",
            $seed, count($events), $workers['received'], $workers['killed'], count($messages),
            $this->value('SELECT COUNT(*) FROM (SELECT 1 FROM deliveries GROUP BY message_id HAVING COUNT(*) > 1) d'),
        ));
    }

    /** @return list<array{locker: string, seq: int, type: string, body: array<string, mixed>}> */
    private static function randomHistory(string $locker): array
    {
        $events = [];
        for ($seq = 1; $seq <= self::EVENTS_PER_LOCKER; ++$seq) {
            // Few codes and few compartments, so contradictions happen as well as normal use.
            $parcel = $locker . '-' . mt_rand(1, 40);
            $events[] = mt_rand(1, 10) <= 6
                ? ['locker' => $locker, 'seq' => $seq, 'type' => 'parcel.placed', 'body' => ['parcel' => $parcel, 'compartment' => mt_rand(1, self::COMPARTMENTS + 1), 'recipient' => 'x']]
                : ['locker' => $locker, 'seq' => $seq, 'type' => mt_rand(0, 1) ? 'parcel.collected' : 'parcel.removed', 'body' => ['parcel' => $parcel]];
        }

        return $events;
    }

    /**
     * The same rules in a few lines of plain PHP, without a database: what a perfect run would produce.
     *
     * @param list<array{locker: string, seq: int, type: string, body: array<string, mixed>}> $events
     *
     * @return array{array<string, string>, list<string>}
     */
    private static function inOrderResult(array $events): array
    {
        $parcels = $occupied = $messages = [];
        foreach ($events as ['locker' => $locker, 'seq' => $seq, 'type' => $type, 'body' => $body]) {
            $code = $body['parcel'];
            if ($type === 'parcel.placed') {
                $place = $locker . '#' . $body['compartment'];
                if ($body['compartment'] > self::COMPARTMENTS || isset($parcels[$code]) || in_array($place, $occupied, true)) {
                    continue;
                }
                $parcels[$code] = 'waiting';
                $occupied[$code] = $place;
            } else {
                if (($parcels[$code] ?? null) !== 'waiting') {
                    continue;
                }
                $parcels[$code] = $type === 'parcel.collected' ? 'collected' : 'removed';
                unset($occupied[$code]);
            }
            $messages[] = "$locker:$seq";
        }
        ksort($parcels, SORT_STRING);
        sort($messages, SORT_STRING);

        return [$parcels, $messages];
    }

    /**
     * @param list<array{locker: string, seq: int, type: string, body: array<string, mixed>}> $events
     *
     * @return array{received: int, killed: int}
     */
    private function deliverAndProcess(array $events, int $seed): array
    {
        $stopFile = sys_get_temp_dir() . '/lockers-stop-' . bin2hex(random_bytes(6));
        $start = static function (string $role, int $n) use ($stopFile, $seed) {
            $command = [PHP_BINARY, __DIR__ . '/Support/worker.php', $role, (string) ($seed + $n), '4', $stopFile];
            $process = proc_open($command, [['pipe', 'r'], STDERR, STDERR], $pipes);
            self::assertIsResource($process);

            return [$process, $pipes[0]];
        };

        $received = $killed = $started = 0;
        $receivers = $workers = [];
        try {
            for (; $started < 4; ++$started) {
                $workers[] = $start('work', $started)[0];
            }
            for ($i = 0; $i < 3; ++$i) {
                // Every receiver gets most of the events in its own order, together at least all of them.
                $share = array_filter($events, static fn (array $event, int $n): bool => $n % 3 === $i || mt_rand(1, 10) <= 5, ARRAY_FILTER_USE_BOTH);
                $share = array_values($share);
                for ($n = count($share) - 1; $n > 0; --$n) {
                    $other = mt_rand(0, $n);
                    [$share[$n], $share[$other]] = [$share[$other], $share[$n]];
                }
                $received += count($share);
                [$process, $input] = $start('receive', 1000 + $i);
                fwrite($input, implode("\n", array_map(static fn (array $event): string => json_encode($event, JSON_THROW_ON_ERROR), $share)) . "\n");
                fclose($input);
                $receivers[] = $process;
            }

            $deadline = microtime(true) + 25;
            while (true) {
                foreach ($workers as $i => $worker) {
                    $status = proc_get_status($worker);
                    if (!$status['running']) {
                        self::assertSame(SIGKILL, $status['termsig'], 'a worker stopped for another reason than our kill');
                        ++$killed;
                        $workers[$i] = $start('work', ++$started)[0];
                    }
                }
                $open = array_filter($receivers, static fn ($process): bool => proc_get_status($process)['running']);
                if ($open === [] && $this->value(
                    'SELECT (SELECT COUNT(*) FROM inbox WHERE outcome IS NULL) + (SELECT COUNT(*) FROM outbox WHERE finished IS NULL)',
                ) === 0) {
                    break;
                }
                self::assertLessThan($deadline, microtime(true), "not finished in time. CRASH_SEED=$seed");
                usleep(10_000);
            }
        } finally {
            touch($stopFile);
            foreach ([...$workers, ...$receivers] as $process) {
                proc_close($process);
            }
            unlink($stopFile);
        }

        return ['received' => $received, 'killed' => $killed];
    }

    /** @return list<string> */
    private function ids(string $sql): array
    {
        $ids = array_map(strval(...), $this->db->run($sql)->fetchAll(\PDO::FETCH_COLUMN));
        sort($ids, SORT_STRING);

        return $ids;
    }
}
