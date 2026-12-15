<?php

namespace App\Support;

use LogicException;
use Stringable;

/**
 * Holds a secret (an API key) so it cannot leak by accident: it is redacted
 * in var_dump/print_r, string casts and JSON, and refuses serialization, so
 * it can never end up in a queued job payload, cache entry or log context.
 * Call reveal() only at the point of use (an HTTP header).
 */
final class SecretValue implements \JsonSerializable, Stringable
{
    public function __construct(
        #[\SensitiveParameter] private readonly string $value,
    ) {}

    public function reveal(): string
    {
        return $this->value;
    }

    public function isEmpty(): bool
    {
        return $this->value === '';
    }

    public function __toString(): string
    {
        return '[redacted]';
    }

    public function jsonSerialize(): string
    {
        return '[redacted]';
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['value' => '[redacted]'];
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException('Secrets cannot be serialized.');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function __unserialize(array $data): void
    {
        throw new LogicException('Secrets cannot be unserialized.');
    }
}
