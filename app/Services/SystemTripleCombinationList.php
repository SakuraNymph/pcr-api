<?php

namespace App\Services;

use ArrayAccess;
use Countable;
use IteratorAggregate;
use Traversable;

/**
 * 惰性解码公共三刀组合，避免一次性把数十万条关联数组载入内存。
 *
 * @implements ArrayAccess<int, array<string, mixed>>
 * @implements IteratorAggregate<int, array<string, mixed>>
 */
final class SystemTripleCombinationList implements ArrayAccess, Countable, IteratorAggregate
{
    private string $buffer;

    private int $count;

    public function __construct(string $buffer, int $count)
    {
        $this->buffer = $buffer;
        $this->count = $count;
    }

    public static function fromRecords(array $records): self
    {
        $buffer = '';

        foreach ($records as $record) {
            $teamIds = array_values(array_map(
                'intval',
                $record['team_ids']
            ));
            $buffer .= pack(
                'V4vvv',
                $teamIds[0],
                $teamIds[1],
                $teamIds[2],
                (int) $record['score_tenths'],
                (int) $record['boss_mask'],
                (int) $record['physical_count'],
                (int) $record['magic_count']
            );
        }

        return new self($buffer, count($records));
    }

    public static function fromCompressedBase64(mixed $encoded): ?self
    {
        if (! is_string($encoded) || $encoded === '') {
            return null;
        }

        $compressed = base64_decode($encoded, true);
        $buffer = $compressed === false ? false : @gzuncompress($compressed);

        if (
            $buffer === false
            || strlen($buffer) % 22 !== 0
        ) {
            return null;
        }

        return new self($buffer, intdiv(strlen($buffer), 22));
    }

    public function compressedBase64(): string
    {
        return base64_encode((string) gzcompress($this->buffer, 6));
    }

    /**
     * @return array{compressed: string}
     */
    public function __serialize(): array
    {
        return ['compressed' => $this->compressedBase64()];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function __unserialize(array $data): void
    {
        $compressed = base64_decode(
            (string) ($data['compressed'] ?? ''),
            true
        );
        $buffer = $compressed === false
            ? false
            : @gzuncompress($compressed);

        $this->buffer = $buffer !== false ? $buffer : '';
        $this->count = intdiv(strlen($this->buffer), 22);
    }

    public function getIterator(): Traversable
    {
        for ($index = 0; $index < $this->count; $index++) {
            yield $index => $this[$index];
        }
    }

    public function count(): int
    {
        return $this->count;
    }

    public function offsetExists(mixed $offset): bool
    {
        return is_int($offset)
            && $offset >= 0
            && $offset < $this->count;
    }

    public function offsetGet(mixed $offset): ?array
    {
        if (! $this->offsetExists($offset)) {
            return null;
        }

        $unpacked = unpack(
            'Vfirst/Vsecond/Vthird/Vscore/vboss/vphysical/vmagic',
            $this->buffer,
            $offset * 22
        );

        if (! is_array($unpacked)) {
            return null;
        }

        return [
            'team_ids' => [
                (int) $unpacked['first'],
                (int) $unpacked['second'],
                (int) $unpacked['third'],
            ],
            'score_tenths' => (int) $unpacked['score'],
            'boss_mask' => (int) $unpacked['boss'],
            'physical_count' => (int) $unpacked['physical'],
            'magic_count' => (int) $unpacked['magic'],
        ];
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new \LogicException('Immutable combination list.');
    }

    public function offsetUnset(mixed $offset): void
    {
        throw new \LogicException('Immutable combination list.');
    }
}
