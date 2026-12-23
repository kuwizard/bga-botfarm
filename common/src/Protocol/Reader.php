<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

use Botfarm\Common\CodeId;
use Botfarm\Common\Time;

/**
 * Reads one JSON object (decoded to an array) field by field, checking types, and says where a
 * bad field is. Used by every {@see Dto}.
 *
 * Required fields must be present. `nullable` fields must be present but may be null. `optional`
 * fields may be absent (and then read as null) or null.
 */
final class Reader
{
    /** @param array<string, mixed> $data */
    private function __construct(
        private readonly array $data,
        private readonly string $path,
    ) {
    }

    /**
     * @param list<string> $known every key the object may have
     * @param bool $strict reject keys not in `$known`
     * @throws ProtocolException
     */
    public static function of(mixed $data, string $path, array $known, bool $strict): self
    {
        $data = self::checkObject($data, $path);
        if ($strict) {
            $unknown = array_diff(array_map('strval', array_keys($data)), $known);
            if ($unknown !== []) {
                throw new ProtocolException("{$path}: unknown key" . (count($unknown) > 1 ? 's' : '') . ' ' . implode(', ', $unknown));
            }
        }

        return new self($data, $path);
    }

    public function path(string $key): string
    {
        return "{$this->path}.{$key}";
    }

    public function int(string $key, ?int $min = null): int
    {
        return self::checkInt($this->required($key), $this->path($key), $min);
    }

    public function intOrNull(string $key, bool $optional = false, ?int $min = null): ?int
    {
        $value = $this->nullable($key, $optional);

        return $value === null ? null : self::checkInt($value, $this->path($key), $min);
    }

    /** An int is accepted too: JSON doesn't keep `12.0` apart from `12`. */
    public function float(string $key): float
    {
        return self::checkFloat($this->required($key), $this->path($key));
    }

    public function floatOrNull(string $key, bool $optional = false): ?float
    {
        $value = $this->nullable($key, $optional);

        return $value === null ? null : self::checkFloat($value, $this->path($key));
    }

    public function string(string $key, ?string $pattern = null): string
    {
        return self::checkString($this->required($key), $this->path($key), $pattern);
    }

    public function stringOrNull(string $key, bool $optional = false, ?string $pattern = null): ?string
    {
        $value = $this->nullable($key, $optional);

        return $value === null ? null : self::checkString($value, $this->path($key), $pattern);
    }

    public function bool(string $key): bool
    {
        $value = $this->required($key);
        if (!is_bool($value)) {
            throw new ProtocolException("{$this->path($key)}: expected true or false, got " . self::describe($value));
        }

        return $value;
    }

    public function boolOrNull(string $key, bool $optional = false): ?bool
    {
        return $this->nullable($key, $optional) === null ? null : $this->bool($key);
    }

    /** A UTC time as {@see Time} writes it, kept as text. */
    public function time(string $key): string
    {
        return $this->checkTime($key, $this->string($key));
    }

    public function timeOrNull(string $key, bool $optional = false): ?string
    {
        $value = $this->stringOrNull($key, $optional);

        return $value === null ? null : $this->checkTime($key, $value);
    }

    private function checkTime(string $key, string $value): string
    {
        if (!Time::isValid($value)) {
            throw new ProtocolException("{$this->path($key)}: expected a UTC time like 2026-12-05T12:01:10Z, got \"{$value}\"");
        }

        return $value;
    }

    /** A code id as {@see CodeId} writes it, kept as text. */
    public function code(string $key): string
    {
        $value = $this->string($key);
        if (!CodeId::isValid($value)) {
            throw new ProtocolException("{$this->path($key)}: expected a code id like a1b2c3d4e5+0f9e8d7c, got \"{$value}\"");
        }

        return $value;
    }

    /**
     * @template T of \BackedEnum
     * @param class-string<T> $enum
     * @return T
     */
    public function enum(string $key, string $enum): \BackedEnum
    {
        $value = $this->required($key);
        $case = is_string($value) || is_int($value) ? $enum::tryFrom($value) : null;
        if ($case === null) {
            $allowed = implode('|', array_map(fn(\BackedEnum $c) => (string) $c->value, $enum::cases()));
            throw new ProtocolException("{$this->path($key)}: expected one of {$allowed}, got " . self::describe($value));
        }

        return $case;
    }

    /**
     * A JSON object kept as it is (a result's `entry`, a command's `args`).
     *
     * @return array<string, mixed>
     */
    public function object(string $key): array
    {
        return self::checkObject($this->required($key), $this->path($key));
    }

    /** @return ?array<string, mixed> */
    public function objectOrNull(string $key, bool $optional = false): ?array
    {
        $value = $this->nullable($key, $optional);

        return $value === null ? null : self::checkObject($value, $this->path($key));
    }

    /**
     * A JSON array kept as it is (a game's `data`).
     *
     * @return list<mixed>
     */
    public function list(string $key): array
    {
        return self::checkList($this->required($key), $this->path($key));
    }

    /** @return ?list<mixed> */
    public function listOrNull(string $key, bool $optional = false): ?array
    {
        $value = $this->nullable($key, $optional);

        return $value === null ? null : self::checkList($value, $this->path($key));
    }

    /** @return list<int> */
    public function intList(string $key, ?int $min = null): array
    {
        return $this->listOf($key, fn(mixed $v, string $p) => self::checkInt($v, $p, $min));
    }

    /** @return list<string> */
    public function stringList(string $key): array
    {
        return $this->listOf($key, fn(mixed $v, string $p) => self::checkString($v, $p, null));
    }

    /**
     * @template T
     * @param \Closure(mixed, string): T $item reads one element, given its path
     * @return list<T>
     */
    public function listOf(string $key, \Closure $item): array
    {
        $list = [];
        foreach (self::checkList($this->required($key), $this->path($key)) as $i => $value) {
            $list[] = $item($value, "{$this->path($key)}[{$i}]");
        }

        return $list;
    }

    /**
     * An object whose keys are data (`bundles`, `env`), each value read by `$item`.
     *
     * @template T
     * @param \Closure(mixed, string): T $item reads one value, given its path
     * @param ?string $keyPattern a regex every key must match
     * @return array<string, T>
     */
    public function mapOf(string $key, \Closure $item, ?string $keyPattern = null): array
    {
        $map = [];
        // Not checkObject(): PHP turns numeric keys ("12") into ints
        foreach (self::checkObjectKeys($this->required($key), $this->path($key)) as $k => $value) {
            $k = (string) $k;
            if ($keyPattern !== null && preg_match($keyPattern, $k) !== 1) {
                throw new ProtocolException("{$this->path($key)}: bad key \"{$k}\"");
            }
            $map[$k] = $item($value, "{$this->path($key)}.{$k}");
        }

        return $map;
    }

    /**
     * @template T of Dto
     * @param class-string<T> $class
     * @return T
     */
    public function dto(string $key, string $class): Dto
    {
        return $class::fromArray($this->required($key), $this->path($key));
    }

    /**
     * @template T of Dto
     * @param class-string<T> $class
     * @return ?T
     */
    public function dtoOrNull(string $key, string $class, bool $optional = false): ?Dto
    {
        $value = $this->nullable($key, $optional);

        return $value === null ? null : $class::fromArray($value, $this->path($key));
    }

    /**
     * @template T of Dto
     * @param class-string<T> $class
     * @return list<T>
     */
    public function dtoList(string $key, string $class): array
    {
        return $this->listOf($key, fn(mixed $v, string $p) => $class::fromArray($v, $p));
    }

    public static function checkInt(mixed $value, string $path, ?int $min = null): int
    {
        if (!is_int($value)) {
            throw new ProtocolException("{$path}: expected an integer, got " . self::describe($value));
        }
        if ($min !== null && $value < $min) {
            throw new ProtocolException("{$path}: expected at least {$min}, got {$value}");
        }

        return $value;
    }

    public static function checkFloat(mixed $value, string $path): float
    {
        if (!is_int($value) && !is_float($value)) {
            throw new ProtocolException("{$path}: expected a number, got " . self::describe($value));
        }

        return (float) $value;
    }

    public static function checkString(mixed $value, string $path, ?string $pattern): string
    {
        if (!is_string($value)) {
            throw new ProtocolException("{$path}: expected a string, got " . self::describe($value));
        }
        if ($pattern !== null && preg_match($pattern, $value) !== 1) {
            throw new ProtocolException("{$path}: \"{$value}\" doesn't match {$pattern}");
        }

        return $value;
    }

    /** @return array<string, mixed> */
    public static function checkObject(mixed $value, string $path): array
    {
        /** @var array<string, mixed> $object a JSON object's keys are strings, even those PHP made ints */
        $object = self::checkObjectKeys($value, $path);

        return $object;
    }

    /** @return array<array-key, mixed> */
    private static function checkObjectKeys(mixed $value, string $path): array
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new ProtocolException("{$path}: expected an object, got " . self::describe($value));
        }

        return $value;
    }

    /** @return list<mixed> */
    public static function checkList(mixed $value, string $path): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new ProtocolException("{$path}: expected an array, got " . self::describe($value));
        }

        return $value;
    }

    private function required(string $key): mixed
    {
        if (!array_key_exists($key, $this->data)) {
            throw new ProtocolException("{$this->path($key)}: missing");
        }
        if ($this->data[$key] === null) {
            throw new ProtocolException("{$this->path($key)}: must not be null");
        }

        return $this->data[$key];
    }

    private function nullable(string $key, bool $optional): mixed
    {
        if (!$optional && !array_key_exists($key, $this->data)) {
            throw new ProtocolException("{$this->path($key)}: missing (null is allowed)");
        }

        return $this->data[$key] ?? null;
    }

    public static function describe(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value), is_float($value) => (string) $value,
            is_string($value) => '"' . (mb_strlen($value) > 40 ? mb_substr($value, 0, 40) . '…' : $value) . '"',
            is_array($value) => $value === [] || array_is_list($value) ? 'an array' : 'an object',
            default => get_debug_type($value),
        };
    }
}
