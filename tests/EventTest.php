<?php

declare(strict_types=1);

namespace Lockers\Tests;

use Lockers\Event;
use Lockers\InvalidEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EventTest extends TestCase
{
    public function testKeyOrderDoesNotChangeTheDigest(): void
    {
        $a = Event::fromArray('A1', ['seq' => 1, 'type' => 'parcel.placed', 'body' => ['parcel' => 'P', 'compartment' => 1, 'recipient' => 'x', 'extra' => ['a' => 1, 'b' => 2]]]);
        $b = Event::fromArray('A1', ['seq' => 1, 'type' => 'parcel.placed', 'body' => ['extra' => ['b' => 2, 'a' => 1], 'recipient' => 'x', 'compartment' => 1, 'parcel' => 'P']]);
        $c = Event::fromArray('A1', ['seq' => 1, 'type' => 'parcel.placed', 'body' => ['parcel' => 'P', 'compartment' => 2, 'recipient' => 'x']]);

        self::assertSame($a->digest(), $b->digest());
        self::assertNotSame($a->digest(), $c->digest());
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('malformed')]
    public function testMalformedEventsAreRefused(array $input): void
    {
        $this->expectException(InvalidEvent::class);
        Event::fromArray('A1', $input);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function malformed(): iterable
    {
        $placed = ['parcel' => 'P', 'compartment' => 1, 'recipient' => 'x'];
        yield 'empty' => [[]];
        yield 'seq zero' => [['seq' => 0, 'type' => 'parcel.placed', 'body' => $placed]];
        yield 'seq as text' => [['seq' => '1', 'type' => 'parcel.placed', 'body' => $placed]];
        yield 'unknown type' => [['seq' => 1, 'type' => 'parcel.lost', 'body' => $placed]];
        yield 'no parcel' => [['seq' => 1, 'type' => 'parcel.collected', 'body' => []]];
        yield 'long parcel code' => [['seq' => 1, 'type' => 'parcel.collected', 'body' => ['parcel' => str_repeat('x', 33)]]];
        yield 'no compartment' => [['seq' => 1, 'type' => 'parcel.placed', 'body' => ['parcel' => 'P', 'recipient' => 'x']]];
        yield 'a number that JSON can read but not write' => [['seq' => 1, 'type' => 'parcel.collected', 'body' => json_decode('{"parcel":"P","weight":1e999}', true)]];
        yield 'no recipient' => [['seq' => 1, 'type' => 'parcel.placed', 'body' => ['parcel' => 'P', 'compartment' => 1]]];
    }
}
