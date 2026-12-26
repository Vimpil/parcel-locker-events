<?php

declare(strict_types=1);

namespace Lockers;

/** One thing a locker reports. `seq` counts up by one inside each locker and never restarts. */
final readonly class Event
{
    public const TYPES = ['parcel.placed', 'parcel.collected', 'parcel.removed'];

    /** @param array<string, mixed> $body */
    private function __construct(
        public string $lockerId,
        public int $seq,
        public string $type,
        public string $parcel,
        public array $body,
    ) {
    }

    /** @param array<string, mixed> $input */
    public static function fromArray(string $lockerId, array $input): self
    {
        $seq = $input['seq'] ?? null;
        $type = $input['type'] ?? null;
        $body = $input['body'] ?? null;

        if (!is_int($seq) || $seq < 1 || $seq > 4_294_967_295) {
            throw new InvalidEvent('seq must be a positive integer');
        }
        if (!is_string($type) || !in_array($type, self::TYPES, true)) {
            throw new InvalidEvent('unknown type');
        }
        if (!is_array($body) || !self::isText($body['parcel'] ?? null, 32)) {
            throw new InvalidEvent('body.parcel is required');
        }
        if ($type === 'parcel.placed') {
            if (!is_int($body['compartment'] ?? null) || $body['compartment'] < 1 || $body['compartment'] > 65_535) {
                throw new InvalidEvent('body.compartment must be a positive integer');
            }
            if (!self::isText($body['recipient'] ?? null, 100)) {
                throw new InvalidEvent('body.recipient is required');
            }
        }

        try {
            // JSON can carry numbers that PHP reads but cannot write again, for example 1e999.
            json_encode($body, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new InvalidEvent('body contains a value that cannot be stored');
        }

        return new self($lockerId, $seq, $type, $body['parcel'], $body);
    }

    /** The same facts give the same digest, whatever the order of the JSON keys. */
    public function digest(): string
    {
        $body = $this->body;
        self::sort($body);

        return hash('sha256', $this->type . "\n" . json_encode($body, JSON_THROW_ON_ERROR), true);
    }

    /** @phpstan-assert-if-true non-empty-string $value */
    private static function isText(mixed $value, int $max): bool
    {
        return is_string($value) && $value !== '' && mb_check_encoding($value, 'UTF-8') && mb_strlen($value) <= $max;
    }

    /** @param array<mixed> $value */
    private static function sort(array &$value): void
    {
        if (!array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as &$item) {
            if (is_array($item)) {
                self::sort($item);
            }
        }
    }
}
