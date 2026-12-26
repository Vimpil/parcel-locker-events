<?php

declare(strict_types=1);

namespace Lockers\Tests\Support;

use Lockers\Access;
use Lockers\Database;
use Lockers\Event;
use Lockers\Processor;
use Lockers\Received;
use Lockers\Receiver;
use PHPUnit\Framework\TestCase;

/** Every test runs against a real MySQL or MariaDB, because locks and unique keys are the subject. */
abstract class DatabaseTestCase extends TestCase
{
    protected Database $db;

    protected function setUp(): void
    {
        $this->db = database();
        $name = $this->value('SELECT DATABASE()');
        if (!str_ends_with((string) $name, '_test')) {
            self::fail("Refusing to empty database \"$name\": its name must end in _test. Set DB_DSN.");
        }
        $this->db->pdo->exec('DROP TABLE IF EXISTS deliveries, outbox, parcels, inbox, lockers');
        $this->db->pdo->exec((string) file_get_contents(__DIR__ . '/../../database/schema.sql'));
        // What the receiving system saw. Written outside our transactions, like a real network call.
        $this->db->pdo->exec('CREATE TABLE deliveries (n BIGINT AUTO_INCREMENT PRIMARY KEY, message_id VARCHAR(80) NOT NULL) ENGINE = InnoDB');
        foreach (['A1', 'B2'] as $locker) {
            (new Access($this->db))->register($locker, 4, "token of $locker");
        }
    }

    protected function receive(string $locker, int $seq, string $type, string $parcel, int $compartment = 1): Received
    {
        return (new Receiver($this->db))->receive(self::event($locker, $seq, $type, $parcel, $compartment));
    }

    protected static function event(string $locker, int $seq, string $type, string $parcel, int $compartment = 1): Event
    {
        $body = ['parcel' => $parcel];
        if ($type === 'parcel.placed') {
            $body += ['compartment' => $compartment, 'recipient' => 'someone@example.org'];
        }

        return Event::fromArray($locker, ['seq' => $seq, 'type' => $type, 'body' => $body]);
    }

    protected function processAll(): int
    {
        $processor = new Processor($this->db);
        for ($steps = 0; $processor->step(); ++$steps);

        return $steps;
    }

    protected function value(string $sql): string|int|float|null
    {
        $value = $this->db->run($sql)->fetchColumn();

        return $value === false ? null : $value;
    }

    /** @return array<string, string> parcel code => state */
    protected function parcels(): array
    {
        return $this->db->run('SELECT code, state FROM parcels ORDER BY code')->fetchAll(\PDO::FETCH_KEY_PAIR);
    }
}
