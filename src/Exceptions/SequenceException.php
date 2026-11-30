<?php

declare(strict_types=1);

namespace Akira\Efatura\Exceptions;

use Akira\Efatura\Sequence\SequenceScope;
use Throwable;

final class SequenceException extends EfaturaException
{
    /**
     * @param array<string, int> $extra
     */
    private function __construct(string $errorCode, SequenceScope $scope, ?Throwable $previous = null, bool $retryable = false, array $extra = [])
    {
        parent::__construct($errorCode, $errorCode, context: [...$scope->context(), ...$extra], previous: $previous, retryable: $retryable);
    }

    public static function exhausted(SequenceScope $scope): self
    {
        return new self('sequence.exhausted', $scope);
    }

    public static function insideTransaction(SequenceScope $scope): self
    {
        return new self('sequence.inside_transaction', $scope);
    }

    public static function unavailable(SequenceScope $scope, ?Throwable $previous = null): self
    {
        return new self('sequence.unavailable', $scope, $previous, retryable: true);
    }

    public static function outOfRange(SequenceScope $scope, int $number): self
    {
        return new self('sequence.out_of_range', $scope, extra: ['number' => $number]);
    }

    public static function lowered(SequenceScope $scope, int $current, int $number): self
    {
        return new self('sequence.lowered', $scope, extra: ['currentNumber' => $current, 'number' => $number]);
    }

    public static function alreadyUsed(SequenceScope $scope, int $current, int $number): self
    {
        return new self('sequence.already_used', $scope, extra: ['currentNumber' => $current, 'number' => $number]);
    }
}
