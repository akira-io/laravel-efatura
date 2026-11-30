<?php

declare(strict_types=1);

use Akira\Efatura\Enums\Environment;
use Akira\Efatura\Exceptions\SequenceException;
use Akira\Efatura\Sequence\InMemorySequenceStore;
use Akira\Efatura\Sequence\SequenceScope;
use Akira\Efatura\Tests\Support\SequenceFixtures as S;

it('counts each scope on its own from one', function (SequenceScope $otherScope): void {
    $store = new InMemorySequenceStore;

    expect($store->next(S::scope()))->toBe(1)
        ->and($store->next(S::scope()))->toBe(2)
        ->and($store->next($otherScope))->toBe(1)
        ->and($store->next(S::scope()))->toBe(3)
        ->and($store->current($otherScope))->toBe(1);
})->with(fn (): array => S::otherScopes());

it('reports zero for a scope it never numbered', function (): void {
    expect(new InMemorySequenceStore()->current(S::scope()))->toBe(0);
});

it('allocates the last fiscal number and then refuses the scope', function (): void {
    $store = new InMemorySequenceStore;
    $store->continueAfter(S::scope(), 999_999_998);

    expect($store->next(S::scope()))->toBe(999_999_999)
        ->and(fn (): int => $store->next(S::scope()))->toThrow(SequenceException::class, 'sequence.exhausted')
        ->and($store->current(S::scope()))->toBe(999_999_999);
});

it('names the exhausted scope without marking it retryable', function (): void {
    $store = new InMemorySequenceStore;
    $store->continueAfter(S::scope(), 999_999_999);

    expect(fn (): int => $store->next(S::scope()))->toThrow(function (SequenceException $exception): void {
        expect($exception->errorCode)->toBe('sequence.exhausted')
            ->and($exception->retryable)->toBeFalse()
            ->and($exception->getPrevious())->toBeNull()
            ->and($exception->context)->toBe(['environment' => 3, 'emitterTaxId' => '100200300', 'fiscalYear' => 2026, 'ledCode' => 1, 'documentTypeCode' => 1]);
    });
});

it('continues a scope after a number reserved elsewhere', function (): void {
    $store = new InMemorySequenceStore;
    $store->continueAfter(S::scope(), 41);
    $store->continueAfter(S::scope(), 41);

    expect($store->next(S::scope()))->toBe(42)
        ->and($store->current(S::scope(environment: Environment::Production)))->toBe(0);
});

it('corrects a seed in either direction until a number is reserved', function (): void {
    $store = new InMemorySequenceStore;
    $store->continueAfter(S::scope(), 1804);
    $store->continueAfter(S::scope(), 1840);
    $store->continueAfter(S::scope(), 1830);

    expect($store->next(S::scope()))->toBe(1831);
});

it('refuses to move a used counter or leave the fiscal range', function (int $number, string $code): void {
    $store = new InMemorySequenceStore;
    $store->continueAfter(S::scope(), 5);
    $store->next(S::scope());
    $store->continueAfter(S::scope(), 6);

    expect(fn () => $store->continueAfter(S::scope(), $number))->toThrow(SequenceException::class, $code)
        ->and($store->current(S::scope()))->toBe(6);
})->with([
    'lower'          => [5, 'sequence.lowered'],
    'higher'         => [7, 'sequence.already_used'],
    'negative'       => [-1, 'sequence.out_of_range'],
    'past the bound' => [1_000_000_000, 'sequence.out_of_range'],
]);
