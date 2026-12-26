<?php

declare(strict_types=1);

namespace Lockers\Tests;

use Lockers\Access;
use Lockers\Database;
use Lockers\Operations;
use Lockers\Processor;
use Lockers\Received;
use Lockers\Tests\Support\DatabaseTestCase;
use PHPUnit\Framework\Attributes\TestWith;

final class ProcessingTest extends DatabaseTestCase
{
    public function testARepeatIsRecognizedAndAppliedOnce(): void
    {
        self::assertSame(Received::New, $this->receive('A1', 1, 'parcel.placed', 'P1'));
        self::assertSame(Received::Repeat, $this->receive('A1', 1, 'parcel.placed', 'P1'));
        self::assertSame(1, $this->processAll());
        self::assertSame(Received::Repeat, $this->receive('A1', 1, 'parcel.placed', 'P1'), 'also after it was applied');
        self::assertSame(0, $this->processAll());

        self::assertSame(['P1' => 'waiting'], $this->parcels());
        self::assertSame(1, $this->value('SELECT COUNT(*) FROM outbox'));
    }

    public function testTheSameNumberWithOtherContentIsAConflictAndChangesNothing(): void
    {
        $this->receive('A1', 1, 'parcel.placed', 'P1');

        self::assertSame(Received::Conflict, $this->receive('A1', 1, 'parcel.placed', 'P2'));
        $this->processAll();
        self::assertSame(['P1' => 'waiting'], $this->parcels());
    }

    public function testNumbersBelongToALocker(): void
    {
        self::assertSame(Received::New, $this->receive('A1', 1, 'parcel.placed', 'P1'));
        self::assertSame(Received::New, $this->receive('B2', 1, 'parcel.placed', 'P2'));
        self::assertSame(Received::UnknownLocker, $this->receive('ZZ', 1, 'parcel.placed', 'P3'));
    }

    public function testLateEventsAreAppliedInTheirOriginalOrder(): void
    {
        $this->receive('A1', 3, 'parcel.placed', 'P2');
        $this->receive('A1', 2, 'parcel.collected', 'P1');
        self::assertSame(0, $this->processAll(), 'nothing may happen before event 1 is here');

        $this->receive('A1', 1, 'parcel.placed', 'P1');
        self::assertSame(3, $this->processAll());

        self::assertSame(['P1' => 'collected', 'P2' => 'waiting'], $this->parcels());
        self::assertSame(['A1:1', 'A1:2', 'A1:3'], $this->db->run('SELECT message_id FROM outbox ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testAGapStopsOneLockerAndIsReported(): void
    {
        $this->receive('A1', 2, 'parcel.collected', 'P1');
        $this->receive('A1', 3, 'parcel.placed', 'P3');
        $this->receive('B2', 1, 'parcel.placed', 'P2');

        self::assertSame(1, $this->processAll());
        self::assertSame(['P2' => 'waiting'], $this->parcels());

        $gaps = (new Operations($this->db))->gaps();
        self::assertCount(1, $gaps);
        self::assertSame(['locker' => 'A1', 'missing' => 1, 'waiting' => 2], array_slice($gaps[0], 0, 3));
    }

    public function testAContradictionIsRecordedAndDoesNotBlockLaterEvents(): void
    {
        $this->receive('A1', 1, 'parcel.placed', 'P1', 1);
        $this->receive('A1', 2, 'parcel.placed', 'P2', 1);
        $this->receive('A1', 3, 'parcel.collected', 'P9');
        $this->receive('A1', 4, 'parcel.placed', 'P3', 99);
        $this->receive('A1', 5, 'parcel.collected', 'P1');
        $this->receive('A1', 6, 'parcel.placed', 'P2', 1);
        $this->processAll();

        self::assertSame(['P1' => 'collected', 'P2' => 'waiting'], $this->parcels());
        self::assertSame(
            [2 => 'parcel already known, or compartment occupied', 3 => 'parcel is not waiting in this locker', 4 => 'no such compartment'],
            $this->db->run("SELECT seq, reason FROM inbox WHERE outcome = 'rejected' ORDER BY seq")->fetchAll(\PDO::FETCH_KEY_PAIR),
        );
        self::assertSame(3, $this->value('SELECT COUNT(*) FROM outbox'), 'rejected events announce nothing');
    }

    public function testTheEffectTheAnnouncementAndThePositionAreCommittedTogether(): void
    {
        $this->receive('A1', 1, 'parcel.placed', 'P1');
        $processor = new Processor($this->db, function (string $point): void {
            if ($point === 'before commit') {
                throw new \RuntimeException('power cut');
            }
        });

        self::assertTrue($processor->step());

        self::assertSame([], $this->parcels());
        self::assertSame(0, $this->value('SELECT COUNT(*) FROM outbox'));
        self::assertSame(0, $this->value("SELECT last_seq FROM lockers WHERE id = 'A1'"));

        self::assertSame(0, $this->processAll(), 'the locker pauses first');
        $this->db->run('UPDATE lockers SET retry_at = UTC_TIMESTAMP(6)');
        self::assertSame(1, $this->processAll());
        self::assertSame(['P1' => 'waiting'], $this->parcels());
        self::assertSame([], (new Operations($this->db))->failing());
    }

    public function testADefectStopsOneLockerAndNotTheStreet(): void
    {
        $this->receive('A1', 1, 'parcel.placed', 'P1');
        $this->receive('A1', 2, 'parcel.placed', 'P2', 2);
        $this->receive('B2', 1, 'parcel.placed', 'P3');
        // Stands for an event that our code cannot handle, for example after a faulty release.
        $this->db->run("UPDATE inbox SET body = '{\"parcel\": null, \"compartment\": 1}' WHERE locker_id = 'A1' AND seq = 1");
        $this->processAll();

        self::assertSame(['P3' => 'waiting'], $this->parcels());
        $failing = (new Operations($this->db))->failing();
        self::assertSame(['A1', 1, 1], [$failing[0]['locker'], $failing[0]['seq'], $failing[0]['failures']]);
        self::assertStringContainsString('code', $failing[0]['error']);
        self::assertEqualsWithDelta(2, $this->value("SELECT TIMESTAMPDIFF(MICROSECOND, UTC_TIMESTAMP(6), retry_at) / 1000000 FROM lockers WHERE id = 'A1'"), 1);

        // A person decides to go on without it.
        (new Operations($this->db))->skip('A1', 1, 'body was damaged');
        $this->processAll();
        self::assertSame(['P2' => 'waiting', 'P3' => 'waiting'], $this->parcels());
        self::assertSame('skipped: body was damaged', $this->value("SELECT reason FROM inbox WHERE locker_id = 'A1' AND seq = 1"));
    }

    /** One failure every five minutes makes hundreds in a day, and 2 to the power of that is too much for the database. */
    public function testALockerThatFailsForDaysStillPausesAndLeavesTheOthersAlone(): void
    {
        $this->receive('A1', 1, 'parcel.placed', 'P1');
        $this->receive('B2', 1, 'parcel.placed', 'P2');
        $this->db->run("UPDATE inbox SET body = '{\"parcel\": null, \"compartment\": 1}' WHERE locker_id = 'A1'");
        $this->db->run("UPDATE lockers SET failures = 5000 WHERE id = 'A1'");
        $this->processAll();

        self::assertSame(['P2' => 'waiting'], $this->parcels());
        self::assertSame(5001, $this->value("SELECT failures FROM lockers WHERE id = 'A1'"));
        self::assertEqualsWithDelta(300, $this->value("SELECT TIMESTAMPDIFF(MICROSECOND, UTC_TIMESTAMP(6), retry_at) / 1000000 FROM lockers WHERE id = 'A1'"), 2);
    }

    /**
     * The failed attempt has given the locker back, and its pause is not written yet. Whoever comes now sees a locker
     * that looks ready. What the first worker writes afterwards must not touch what happened in between.
     */
    #[TestWith(['nobody', 0, 1])]
    #[TestWith(['a worker that fails too', 0, 1])]
    #[TestWith(['a worker that succeeds', 1, 0])]
    #[TestWith(['a person who skips the event', 1, 0])]
    public function testAFailureIsCountedOnceAndOnlyForTheEventThatFailed(string $who, int $lastSeq, int $failures): void
    {
        $this->receive('A1', 1, 'parcel.placed', 'P1');
        $between = match ($who) {
            'nobody' => static fn () => null,
            'a worker that fails too' => fn () => $this->failing(database())->step(),
            'a worker that succeeds' => static fn () => (new Processor(database()))->step(),
            default => static fn () => (new Operations(database()))->skip('A1', 1, 'body was damaged'),
        };
        self::assertTrue($this->failing($this->db, $between)->step());

        $locker = $this->db->row("SELECT last_seq, failures, retry_at IS NOT NULL AS paused, last_error FROM lockers WHERE id = 'A1'");
        self::assertSame(['last_seq' => $lastSeq, 'failures' => $failures, 'paused' => $failures, 'last_error' => $failures === 1 ? 'defect' : null], $locker);
        self::assertCount($failures, (new Operations($this->db))->failing(), 'nobody is sent to a healthy locker');
    }

    /** @param \Closure(): mixed|null $between runs after the rollback and before the failure is recorded */
    private function failing(Database $db, ?\Closure $between = null): Processor
    {
        return new Processor($db, static function (string $point) use ($between): void {
            match ($point) {
                'effect written' => throw new \RuntimeException('defect'),
                'failed, not recorded' => $between?->__invoke(),
                default => null,
            };
        });
    }

    public function testAMissingEventCanBeSkippedAndDoesNotReturn(): void
    {
        $this->receive('A1', 2, 'parcel.placed', 'P2');
        $operations = new Operations($this->db);
        foreach ([['A1', 2], ['ZZ', 1]] as [$locker, $seq]) {
            try {
                $operations->skip($locker, $seq, 'typing error');
                self::fail('only the event that is waited for can be skipped');
            } catch (\DomainException) {
            }
        }
        $operations->skip('A1', 1, 'the locker was replaced');
        $this->processAll();

        self::assertSame(['P2' => 'waiting'], $this->parcels());
        self::assertSame([], $operations->gaps());
        self::assertSame(Received::Conflict, $this->receive('A1', 1, 'parcel.placed', 'P1'), 'too late, it would be out of order');
    }

    public function testParcelCodesAreComparedExactly(): void
    {
        foreach (['KX-1', 'kx-1', 'ß', 'ss'] as $i => $code) {
            $this->receive('A1', $i + 1, 'parcel.placed', $code, $i + 1);
        }
        $this->processAll();
        self::assertCount(4, $this->parcels());
    }

    public function testTwoWorkersNeverHoldTheSameLocker(): void
    {
        $this->receive('A1', 1, 'parcel.placed', 'P1');
        $this->receive('A1', 2, 'parcel.collected', 'P1');
        $connection = database();
        $connection->run('SET SESSION innodb_lock_wait_timeout = 1');
        $other = new Processor($connection);
        $otherDidSomething = null;

        // While the first worker is inside its transaction, a second one looks for work.
        (new Processor($this->db, function (string $point) use ($other, &$otherDidSomething): void {
            if ($point === 'effect written') {
                $otherDidSomething = $other->step();
            }
        }))->step();

        self::assertFalse($otherDidSomething);
        self::assertSame(1, $this->processAll());
        self::assertSame(['P1' => 'collected'], $this->parcels());
    }

    public function testAWorkerLocksOnlyTheLockerItIsWorkingFor(): void
    {
        (new Access($this->db))->register('C3', 4);
        $this->receive('B2', 1, 'parcel.placed', 'P1');
        $observer = database();
        $free = null;
        (new Processor($this->db, function (string $point) use ($observer, &$free): void {
            $free ??= $observer->run('SELECT id FROM lockers ORDER BY id FOR UPDATE SKIP LOCKED')->fetchAll(\PDO::FETCH_COLUMN);
        }))->step();

        self::assertSame(['A1', 'C3'], $free, 'lockers without events must stay free, or other workers find nothing to do');
    }

    public function testABusyLockerDoesNotKeepTheOthersWaiting(): void
    {
        for ($seq = 1; $seq <= 10; ++$seq) {
            $this->receive('A1', $seq, 'parcel.collected', 'unknown');
        }
        $this->receive('B2', 1, 'parcel.placed', 'P1');
        $processor = new Processor($this->db);
        $processor->step();
        $processor->step();

        self::assertSame([1, 1], $this->db->run('SELECT last_seq FROM lockers ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testAWorkerLeavesAloneWhatWasPausedAfterItsSearch(): void
    {
        $this->receive('A1', 1, 'parcel.placed', 'P1');
        $this->receive('B2', 1, 'parcel.placed', 'P2');
        $processor = new Processor($this->db);
        $processor->step();
        $this->db->run('UPDATE lockers SET retry_at = UTC_TIMESTAMP(6) + INTERVAL 1 HOUR');

        self::assertFalse($processor->step());
        self::assertCount(1, $this->parcels());
    }
}
