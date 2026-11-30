<?php

declare(strict_types=1);

use Akira\Efatura\Contracts\SequenceStore;
use Akira\Efatura\Enums\Environment;
use Akira\Efatura\Exceptions\DefinitionException;
use Akira\Efatura\Exceptions\SequenceException;
use Akira\Efatura\Sequence\DatabaseSequenceStore;
use Akira\Efatura\Sequence\SequenceScope;
use Akira\Efatura\Tests\Support\SequenceFixtures as S;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    CarbonImmutable::setTestNow('2026-10-02T12:00:00-01:00');
    config()->set('database.connections.ledger', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
});

it('is the sequence store the container resolves', function (): void {
    expect(resolve(SequenceStore::class))->toBeInstanceOf(DatabaseSequenceStore::class);
});

it('counts each scope on its own from one', function (SequenceScope $otherScope): void {
    S::migrate();
    $store = resolve(SequenceStore::class);

    expect($store->next(S::scope()))->toBe(1)
        ->and($store->next(S::scope()))->toBe(2)
        ->and($store->next($otherScope))->toBe(1)
        ->and($store->next(S::scope()))->toBe(3)
        ->and(DB::table('efatura_sequences')->count())->toBe(2);
})->with(fn (): array => S::otherScopes());

it('stores the scope, the last number and the reservation time', function (): void {
    S::migrate();
    resolve(SequenceStore::class)->next(S::scope());
    CarbonImmutable::setTestNow('2026-10-02T12:05:00-01:00');
    resolve(SequenceStore::class)->next(S::scope());

    expect((array) DB::table('efatura_sequences')->first())->toBe([
        'environment'        => 3,
        'emitter_tax_id'     => '100200300',
        'fiscal_year'        => 2026,
        'led_code'           => 1,
        'document_type_code' => 1,
        'current_number'     => 2,
        'seeded_number'      => 0,
        'created_at'         => '2026-10-02 12:00:00',
        'updated_at'         => '2026-10-02 12:05:00',
    ]);
});

it('reserves on the configured connection and table', function (): void {
    S::useConnection('ledger', 'fiscal_counters');

    expect(resolve(SequenceStore::class)->next(S::scope()))->toBe(1)
        ->and(DB::connection('ledger')->table('fiscal_counters')->value('current_number'))->toBe(1)
        ->and(Schema::connection('testing')->hasTable('fiscal_counters'))->toBeFalse();
});

it('inherits the default database connection when none is configured', function (): void {
    config()->set('database.default', 'ledger');
    S::useConnection(null);

    expect(resolve(SequenceStore::class)->next(S::scope()))->toBe(1)
        ->and(DB::connection('ledger')->table('efatura_sequences')->value('current_number'))->toBe(1)
        ->and(Schema::connection('testing')->hasTable('efatura_sequences'))->toBeFalse();
});

it('allocates the last fiscal number and then refuses the scope without consuming it', function (): void {
    S::migrate();
    $store = resolve(SequenceStore::class);
    $store->continueAfter(S::scope(), 999_999_998);

    expect($store->next(S::scope()))->toBe(999_999_999)
        ->and(fn (): int => $store->next(S::scope()))->toThrow(SequenceException::class, 'sequence.exhausted')
        ->and(DB::table('efatura_sequences')->value('current_number'))->toBe(999_999_999);
});

it('reports a missing table as a retryable outage without the sql', function (): void {
    expect(fn (): int => resolve(SequenceStore::class)->next(S::scope()))->toThrow(function (SequenceException $exception): void {
        expect($exception->errorCode)->toBe('sequence.unavailable')
            ->and($exception->getMessage())->toBe('sequence.unavailable')
            ->and($exception->retryable)->toBeTrue()
            ->and($exception->getPrevious())->toBeInstanceOf(QueryException::class)
            ->and($exception->context)->toBe(['environment' => 3, 'emitterTaxId' => '100200300', 'fiscalYear' => 2026, 'ledCode' => 1, 'documentTypeCode' => 1]);
    });
});

it('refuses to reserve inside a transaction of its connection', function (): void {
    S::migrate();
    $store = resolve(SequenceStore::class);

    expect(fn (): int => DB::transaction(fn (): int => $store->next(S::scope())))->toThrow(function (SequenceException $exception): void {
        expect($exception->errorCode)->toBe('sequence.inside_transaction')
            ->and($exception->getMessage())->toBe('sequence.inside_transaction')
            ->and($exception->retryable)->toBeFalse()
            ->and($exception->getPrevious())->toBeNull()
            ->and($exception->context)->toBe(['environment' => 3, 'emitterTaxId' => '100200300', 'fiscalYear' => 2026, 'ledCode' => 1, 'documentTypeCode' => 1]);
    })->and(DB::table('efatura_sequences')->count())->toBe(0)
        ->and($store->next(S::scope()))->toBe(1);
});

it('reserves while another connection holds a transaction', function (): void {
    S::useConnection('ledger');
    $store = resolve(SequenceStore::class);

    expect(DB::connection('testing')->transaction(fn (): int => $store->next(S::scope())))->toBe(1);
});

it('keeps the sequence table when it is rolled back with counters in it', function (): void {
    S::migrate();
    resolve(SequenceStore::class)->next(S::scope());

    expect(fn () => S::rollback())->toThrow(DefinitionException::class, 'The efatura_sequences table still holds fiscal sequence counters and is not dropped.')
        ->and(DB::table('efatura_sequences')->value('current_number'))->toBe(1);
});

it('drops the sequence table when it is rolled back empty', function (): void {
    S::migrate();
    S::rollback();

    expect(Schema::hasTable('efatura_sequences'))->toBeFalse();
});

it('continues a scope after the last number of the previous system', function (): void {
    S::migrate();
    $store = resolve(SequenceStore::class);
    $store->continueAfter(S::scope(), 120);
    $store->continueAfter(S::scope(), 120);

    expect($store->next(S::scope()))->toBe(121)
        ->and($store->next(S::scope(environment: Environment::Production)))->toBe(1)
        ->and(DB::table('efatura_sequences')->orderBy('environment')->pluck('current_number', 'environment')->all())->toBe([1 => 1, 3 => 121]);
});

it('refuses to lower a used counter and keeps it', function (): void {
    S::migrate();
    $store = resolve(SequenceStore::class);
    $store->next(S::scope());
    $store->next(S::scope());

    expect(fn () => $store->continueAfter(S::scope(), 1))->toThrow(function (SequenceException $exception): void {
        expect($exception->errorCode)->toBe('sequence.lowered')
            ->and($exception->retryable)->toBeFalse()
            ->and($exception->context)->toBe([
                'environment'   => 3, 'emitterTaxId' => '100200300', 'fiscalYear' => 2026, 'ledCode' => 1, 'documentTypeCode' => 1,
                'currentNumber' => 2, 'number' => 1,
            ]);
    })->and(DB::table('efatura_sequences')->value('current_number'))->toBe(2);
});

it('refuses to move a used counter forward, which would leave a gap', function (): void {
    S::migrate();
    $store = resolve(SequenceStore::class);
    $store->next(S::scope());

    expect(fn () => $store->continueAfter(S::scope(), 40))->toThrow(function (SequenceException $exception): void {
        expect($exception->errorCode)->toBe('sequence.already_used')
            ->and($exception->retryable)->toBeFalse()
            ->and($exception->context)->toMatchArray(['currentNumber' => 1, 'number' => 40]);
    })->and(DB::table('efatura_sequences')->value('current_number'))->toBe(1);
});

it('corrects a mistaken seed until the counter reserves a number', function (): void {
    S::migrate();
    $store = resolve(SequenceStore::class);
    $store->continueAfter(S::scope(), 1804);
    $store->continueAfter(S::scope(), 1840);
    $store->continueAfter(S::scope(), 1830);

    expect($store->next(S::scope()))->toBe(1831)
        ->and(fn () => $store->continueAfter(S::scope(), 1840))->toThrow(SequenceException::class, 'sequence.already_used');
});

it('keeps a used counter locked when given the number it already holds', function (): void {
    S::migrate();
    $store = resolve(SequenceStore::class);
    $store->next(S::scope());
    $store->next(S::scope());
    $store->continueAfter(S::scope(), 2);

    expect(fn () => $store->continueAfter(S::scope(), 10))->toThrow(SequenceException::class, 'sequence.already_used')
        ->and(DB::table('efatura_sequences')->first(['current_number', 'seeded_number']))->toEqual((object) ['current_number' => 2, 'seeded_number' => 0]);
});

it('accepts zero as the starting point of an unused counter', function (): void {
    S::migrate();
    $store = resolve(SequenceStore::class);
    $store->continueAfter(S::scope(), 0);

    expect($store->next(S::scope()))->toBe(1);
});

it('refuses a starting number outside the fiscal range', function (): void {
    S::migrate();

    expect(fn () => resolve(SequenceStore::class)->continueAfter(S::scope(), -1))->toThrow(SequenceException::class, 'sequence.out_of_range')
        ->and(DB::table('efatura_sequences')->count())->toBe(0);
});

it('refuses to seed inside a transaction of its connection', function (): void {
    S::migrate();

    $store = resolve(SequenceStore::class);

    expect(fn (): mixed => DB::transaction(fn (): mixed => $store->continueAfter(S::scope(), 3)))
        ->toThrow(SequenceException::class, 'sequence.inside_transaction')
        ->and(DB::table('efatura_sequences')->count())->toBe(0);
});
