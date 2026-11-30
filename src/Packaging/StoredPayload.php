<?php

declare(strict_types=1);

namespace Akira\Efatura\Packaging;

use Akira\Efatura\Exceptions\DefinitionException;

final readonly class StoredPayload
{
    /**
     * @param array<array-key, mixed> $values
     */
    public function __construct(private array $values, private string $prefix = '') {}

    /**
     * @return array<array-key, mixed>
     */
    public function all(): array
    {
        return $this->values;
    }

    public function nested(string $key): self
    {
        $value = $this->values[$key] ?? null;

        return \is_array($value) ? new self($value, $this->path($key) . '.') : throw DefinitionException::storedPreparation($this->path($key));
    }

    public function string(string $key): string
    {
        $value = $this->values[$key] ?? null;

        return \is_string($value) ? $value : throw DefinitionException::storedPreparation($this->path($key));
    }

    public function int(string $key): int
    {
        $value = $this->values[$key] ?? null;

        return \is_int($value) ? $value : throw DefinitionException::storedPreparation($this->path($key));
    }

    public function bool(string $key): bool
    {
        $value = $this->values[$key] ?? null;

        return \is_bool($value) ? $value : throw DefinitionException::storedPreparation($this->path($key));
    }

    public function bytes(string $key): string
    {
        $decoded = base64_decode($this->string($key), true);

        return \is_string($decoded) ? $decoded : throw DefinitionException::storedPreparation($this->path($key));
    }

    /**
     * @return list<string>
     */
    public function strings(string $key): array
    {
        $value = $this->values[$key] ?? null;
        if (! \is_array($value) || ! array_is_list($value) || array_filter($value, is_string(...)) !== $value) {
            throw DefinitionException::storedPreparation($this->path($key));
        }

        return $value;
    }

    private function path(string $key): string
    {
        return $this->prefix . $key;
    }
}
