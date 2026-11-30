<?php

declare(strict_types=1);

namespace Akira\Efatura\Sequence;

use Akira\Efatura\Configuration\DatabaseConfig;
use Akira\Efatura\Contracts\SequenceStore;
use Akira\Efatura\Exceptions\SequenceException;
use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use PDOException;
use Psr\Clock\ClockInterface;

final readonly class DatabaseSequenceStore implements SequenceStore
{
    public const int ATTEMPTS = 5;

    public function __construct(
        private ConnectionResolverInterface $connections,
        private DatabaseConfig $config,
        private ClockInterface $clock,
    ) {}

    public function next(SequenceScope $scope): int
    {
        return $this->atomically($scope, function (ConnectionInterface $connection) use ($scope): int {
            $this->claim($connection, $scope)->increment('current_number');

            return $scope->allocated($this->current($connection, $scope));
        });
    }

    public function continueAfter(SequenceScope $scope, int $number): void
    {
        $this->atomically($scope, function (ConnectionInterface $connection) use ($scope, $number): int {
            $this->claim($connection, $scope)->update(['current_number' => $scope->continued($this->current($connection, $scope), $number)]);

            return $number;
        });
    }

    /**
     * @param Closure(ConnectionInterface): int $work
     */
    private function atomically(SequenceScope $scope, Closure $work): int
    {
        $connection = $this->connections->connection($this->config->connection);
        if ($connection->transactionLevel() > 0) {
            throw SequenceException::insideTransaction($scope);
        }

        try {
            return $connection->transaction(static fn (): int => $work($connection), self::ATTEMPTS);
        } catch (PDOException $pdoException) {
            throw SequenceException::unavailable($scope, $pdoException);
        }
    }

    private function claim(ConnectionInterface $connection, SequenceScope $scope): Builder
    {
        $now   = $this->clock->now();
        $table = $connection->table($this->config->sequencesTable);
        $table->clone()->insertOrIgnore([...$this->key($scope), 'current_number' => 0, 'created_at' => $now, 'updated_at' => $now]);
        $table->clone()->where($this->key($scope))->update(['updated_at' => $now]);

        return $table->where($this->key($scope));
    }

    private function current(ConnectionInterface $connection, SequenceScope $scope): int
    {
        $number = $connection->table($this->config->sequencesTable)->where($this->key($scope))->value('current_number');

        return is_numeric($number) ? (int) $number : throw SequenceException::unavailable($scope);
    }

    /**
     * @return array<string, int|string>
     */
    private function key(SequenceScope $scope): array
    {
        return [
            'environment'        => $scope->environment->code(),
            'emitter_tax_id'     => $scope->emitterTaxId,
            'fiscal_year'        => $scope->year,
            'led_code'           => $scope->ledCode,
            'document_type_code' => $scope->documentType->code(),
        ];
    }
}
