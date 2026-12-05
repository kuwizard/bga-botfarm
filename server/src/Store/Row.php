<?php

declare(strict_types=1);

namespace Botfarm\Server\Store;

use Botfarm\Common\Json;
use Botfarm\Common\Time;

/**
 * Reads one fetched row column by column, checking types. A mismatch means the database was
 * written by something other than these repositories, so it throws instead of guessing.
 */
final class Row
{
    /** @param array<string, mixed> $row */
    public function __construct(
        private readonly array $row,
        private readonly string $table,
    ) {
    }

    public function int(string $column): int
    {
        $value = $this->get($column);

        return is_int($value) ? $value : throw $this->bad($column, 'an integer', $value);
    }

    public function intOrNull(string $column): ?int
    {
        return $this->get($column) === null ? null : $this->int($column);
    }

    /** A REAL column; SQLite hands back an integer when the value has no fraction. */
    public function float(string $column): float
    {
        $value = $this->get($column);

        return is_int($value) || is_float($value) ? (float) $value : throw $this->bad($column, 'a number', $value);
    }

    public function floatOrNull(string $column): ?float
    {
        return $this->get($column) === null ? null : $this->float($column);
    }

    public function bool(string $column): bool
    {
        $value = $this->get($column);

        return $value === 0 || $value === 1 ? $value === 1 : throw $this->bad($column, '0 or 1', $value);
    }

    public function string(string $column): string
    {
        $value = $this->get($column);

        return is_string($value) ? $value : throw $this->bad($column, 'text', $value);
    }

    public function stringOrNull(string $column): ?string
    {
        return $this->get($column) === null ? null : $this->string($column);
    }

    public function time(string $column): \DateTimeImmutable
    {
        $value = $this->string($column);
        try {
            return Time::parse($value);
        } catch (\InvalidArgumentException) {
            throw $this->bad($column, 'a UTC time', $value);
        }
    }

    public function timeOrNull(string $column): ?\DateTimeImmutable
    {
        return $this->get($column) === null ? null : $this->time($column);
    }

    /** @return array<string, mixed> */
    public function object(string $column): array
    {
        try {
            return Json::decodeObject($this->string($column), "{$this->table}.{$column}");
        } catch (\JsonException $e) {
            throw new StoreException($e->getMessage(), 0, $e);
        }
    }

    /** @return ?array<string, mixed> */
    public function objectOrNull(string $column): ?array
    {
        return $this->get($column) === null ? null : $this->object($column);
    }

    /** @return list<mixed> */
    public function list(string $column): array
    {
        try {
            $value = Json::decode($this->string($column), "{$this->table}.{$column}");
        } catch (\JsonException $e) {
            throw new StoreException($e->getMessage(), 0, $e);
        }

        return is_array($value) && array_is_list($value) ? $value : throw $this->bad($column, 'a JSON list', $this->row[$column]);
    }

    /** @return ?list<mixed> */
    public function listOrNull(string $column): ?array
    {
        return $this->get($column) === null ? null : $this->list($column);
    }

    /**
     * @template E of \BackedEnum
     * @param class-string<E> $enum
     * @return E
     */
    public function enum(string $column, string $enum): \BackedEnum
    {
        $value = $this->string($column);

        return $enum::tryFrom($value) ?? throw $this->bad($column, "a {$enum}", $value);
    }

    /**
     * @template E of \BackedEnum
     * @param class-string<E> $enum
     * @return ?E
     */
    public function enumOrNull(string $column, string $enum): ?\BackedEnum
    {
        return $this->get($column) === null ? null : $this->enum($column, $enum);
    }

    private function get(string $column): mixed
    {
        if (!array_key_exists($column, $this->row)) {
            throw new StoreException("{$this->table}.{$column}: no such column in the row");
        }

        return $this->row[$column];
    }

    private function bad(string $column, string $expected, mixed $value): StoreException
    {
        return new StoreException("{$this->table}.{$column}: expected {$expected}, got " . get_debug_type($value) . ' ' . var_export($value, true));
    }
}
