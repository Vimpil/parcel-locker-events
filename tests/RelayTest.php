<?php

declare(strict_types=1);

namespace Lockers\Tests;

use Lockers\Operations;
use Lockers\Relay;
use Lockers\Tests\Support\DatabaseTestCase;

final class RelayTest extends DatabaseTestCase
{
    /** @var list<string> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->receive('A1', 1, 'parcel.placed', 'P1');
        $this->processAll();
        $this->receive('B2', 1, 'parcel.placed', 'P2');
        $this->processAll();
    }

    private function relay(?\Closure $send = null, int $leaseMs = 30_000, int $maxAttempts = 8, ?\Closure $checkpoint = null): Relay
    {
        return new Relay(database(), $send ?? function (string $id): void {
            $this->sent[] = $id;
        }, $leaseMs, $maxAttempts, 0, checkpoint: $checkpoint);
    }

    public function testEachMessageIsSentOnceWhenNothingGoesWrong(): void
    {
        $relay = $this->relay();
        while ($relay->step());

        self::assertEqualsCanonicalizing(['A1:1', 'B2:1'], $this->sent);
        self::assertSame(2, $this->value("SELECT COUNT(*) FROM outbox WHERE finished = 'sent'"));
    }

    public function testAFailedMessageIsTriedAgain(): void
    {
        $failures = 2;
        $relay = $this->relay(function (string $id) use (&$failures): void {
            if ($id === 'A1:1' && $failures-- > 0) {
                throw new \RuntimeException('503');
            }
            $this->sent[] = $id;
        });
        while ($relay->step());

        self::assertEqualsCanonicalizing(['A1:1', 'B2:1'], $this->sent);
        self::assertSame(3, $this->value("SELECT attempts FROM outbox WHERE message_id = 'A1:1'"));
    }

    public function testAMessageThatAlwaysFailsIsGivenUpAndKept(): void
    {
        $relay = $this->relay(static fn () => throw new \RuntimeException('410 gone'), maxAttempts: 3);
        for ($steps = 0; $relay->step(); ++$steps);

        self::assertSame(6, $steps);
        self::assertSame(2, $this->value("SELECT COUNT(*) FROM outbox WHERE finished = 'gave_up' AND last_error = '410 gone' AND attempts = 3"));
    }

    public function testAGivenUpMessageCanBeSentAgain(): void
    {
        $failing = $this->relay(static fn () => throw new \RuntimeException('410 gone'), maxAttempts: 1);
        while ($failing->step());
        $operations = new Operations($this->db);
        self::assertSame(['A1:1', 'B2:1'], array_column($operations->givenUp(), 'message'));

        self::assertTrue($operations->resend('A1:1'));
        self::assertFalse($operations->resend('A1:1'), 'it is on its way already');
        while ($this->relay(maxAttempts: 1)->step());
        self::assertSame(['A1:1'], $this->sent);
    }

    public function testASlowFailureDoesNotTouchTheClaimOfSomebodyElse(): void
    {
        $other = database();
        $slow = $this->relay(function () use ($other): void {
            usleep(60_000);
            // The lease is over, and another relay takes the same message for 30 seconds.
            $this->interrupted((new Relay($other, static fn () => null, checkpoint: static fn () => throw new \LogicException('is still sending')))->step(...));
            throw new \RuntimeException('time limit');
        }, leaseMs: 50);
        $this->db->run("UPDATE outbox SET finished = 'sent' WHERE message_id = 'B2:1'");
        $slow->step();

        self::assertFalse($this->relay()->step(), 'a third relay would send it a third time');
        self::assertNull($this->value("SELECT last_error FROM outbox WHERE message_id = 'A1:1'"));
    }

    public function testThePauseStopsGrowing(): void
    {
        $this->db->run('UPDATE outbox SET attempts = 500');
        (new Relay($this->db, static fn () => throw new \RuntimeException('503'), maxAttempts: 1_000, longestPauseMs: 60_000))->step();

        $pause = $this->value("SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(6), available_at) FROM outbox WHERE last_error = '503'");
        self::assertGreaterThanOrEqual(28, $pause);
        self::assertLessThanOrEqual(60, $pause);
    }

    public function testNoTransactionIsOpenWhileSending(): void
    {
        $db = database();
        $open = null;
        (new Relay($db, function () use ($db, &$open): void {
            $open = $db->pdo->inTransaction();
        }))->step();

        self::assertFalse($open);
    }

    public function testAClaimedMessageIsHiddenUntilTheLeaseEnds(): void
    {
        $other = $this->relay();
        $dying = $this->relay(static fn () => null, leaseMs: 300, checkpoint: function (string $point) use ($other): void {
            if ($point === 'claimed') {
                while ($other->step());
                throw new \LogicException('stop here, as if the process had died');
            }
        });
        $this->interrupted($dying->step(...));

        self::assertSame(['B2:1'], $this->sent, 'the other worker may not take the claimed message');
        usleep(350_000);
        while ($other->step());
        self::assertSame(['B2:1', 'A1:1'], $this->sent);
    }

    public function testAMessageThatKillsEveryWorkerIsGivenUpToo(): void
    {
        $this->db->run("UPDATE outbox SET finished = 'sent' WHERE message_id = 'B2:1'");
        $dying = $this->relay(leaseMs: 0, maxAttempts: 2, checkpoint: static fn () => throw new \LogicException('killed'));
        $this->interrupted($dying->step(...));
        $this->interrupted($dying->step(...));

        self::assertTrue($this->relay(maxAttempts: 2)->step());
        self::assertSame([], $this->sent);
        self::assertSame('gave_up', $this->value("SELECT finished FROM outbox WHERE message_id = 'A1:1'"));
    }

    private function interrupted(\Closure $step): void
    {
        try {
            $step();
            self::fail('the interruption did not happen');
        } catch (\LogicException) {
        }
    }
}
