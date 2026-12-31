<?php

namespace Noop\Moloni\On;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Noop\Moloni\Enums\FailureType;
use Noop\Moloni\Exceptions\MoloniException;
use Noop\Moloni\Support\Message;

/**
 * Reads an object Moloni ON answered with. A missing or unreadable value throws instead of
 * defaulting: an amount read as 0 would be wrong in silence.
 */
final readonly class Row
{
    /** @var array<array-key, mixed> */
    private array $values;

    public function __construct(mixed $values, private string $operation)
    {
        $this->values = is_array($values) ? $values : throw self::unreadable($operation);
    }

    public function has(string $key): bool
    {
        return ($this->values[$key] ?? null) !== null;
    }

    public function int(string $key): int
    {
        return $this->nullableInt($key) ?? throw self::unreadable($this->operation);
    }

    public function nullableInt(string $key): ?int
    {
        $value = $this->values[$key] ?? null;

        return $value === null || is_int($value) ? $value : throw self::unreadable($this->operation);
    }

    public function string(string $key): string
    {
        return $this->nullableString($key) ?? throw self::unreadable($this->operation);
    }

    public function nullableString(string $key): ?string
    {
        $value = $this->values[$key] ?? null;

        return $value === null || is_string($value) ? $value : throw self::unreadable($this->operation);
    }

    public function bool(string $key): bool
    {
        $value = $this->values[$key] ?? null;

        return is_bool($value) ? $value : throw self::unreadable($this->operation);
    }

    public function float(string $key): float
    {
        $value = $this->values[$key] ?? null;

        return is_int($value) || is_float($value) ? (float) $value : throw self::unreadable($this->operation);
    }

    /**
     * An amount in euros as cents, rounded half up.
     */
    public function cents(string $key): int
    {
        return $this->decimal($key)->toScale(2, RoundingMode::HalfUp)->getUnscaledValue()->toInt();
    }

    public function nullableCents(string $key): ?int
    {
        return $this->has($key) ? $this->cents($key) : null;
    }

    /**
     * A unit price, at the 5 decimals Moloni ON stores.
     */
    public function price(string $key): string
    {
        return (string) $this->decimal($key)->toScale(5, RoundingMode::HalfUp);
    }

    public function row(string $key): self
    {
        return new self($this->values[$key] ?? null, $this->operation);
    }

    /**
     * @return list<self>
     */
    public function rows(string $key): array
    {
        $rows = $this->values[$key] ?? null;

        return is_array($rows)
            ? array_map(fn (mixed $row) => new self($row, $this->operation), array_values($rows))
            : throw self::unreadable($this->operation);
    }

    private function decimal(string $key): BigDecimal
    {
        return BigDecimal::of(var_export($this->float($key), true));
    }

    private static function unreadable(string $operation): MoloniException
    {
        return new MoloniException(Message::get('Moloni returned an unexpected response for :endpoint.', ['endpoint' => $operation]), FailureType::Transient);
    }
}
