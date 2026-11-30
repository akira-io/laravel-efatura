# Document numbers and sequences

This page covers how the package reserves the number of a document, where the
counters live, and what happens to a number when issuance fails after the
reservation. Preparation, which calls the reservation, is described in
[builders and configuration](04-builders.md#preparation).

## Scope

Manual 11 numbers documents without gaps per emitter NIF, year, LED and
document type (DN-SEQ, p.34), restarts at 1 every year since 2022 (DN-FY1,
p.34), and treats (NIF, year, LED, type, number) as unique (ID-UK2, p.33). The
series is not part of the scope and not part of the IUD.

The package also keys each counter by repository (`Environment`: production,
homologation or test). Documents issued in test or homologation never consume
production numbers, so a company that moves to production starts at 1 there
without gaps.

`Sequence\SequenceScope` holds that key: the emitter NIF (never the
transmitter's), the year, the LED code, the `DocumentType` and the
`Environment`. `SequenceScope::forDocument(DocumentData $document, Environment
$environment)` reads the first four from a validated document:
`emitter.taxId.value`, the year of `header.issueDate` in Cabo Verde time,
`header.ledCode` and `type()`. `key()` joins them as
`environment:nif:year:led:type`, for instance `1:100200300:2026:1:1`. An invoice issued at `00:30 UTC` on 1 January is
still numbered in the previous year, because it was issued on 31 December in
Cabo Verde. A scope built by hand with a NIF that is not a Cabo Verde NIF, a
year outside 2021 to 2099 or a LED outside 1 to 99999 fails with
`DefinitionException` (`definition.sequence_scope`): scopes are built from
validated data, so this is a programming error and not input validation.

## Reserving a number

`Contracts\SequenceStore::next(SequenceScope $scope): int` returns the next
number of the scope, starting at 1. The container binds it to
`Sequence\DatabaseSequenceStore`, which runs one short transaction on the
connection `efatura.database.connection` (null inherits `database.default`)
and the table `efatura.database.sequences_table`:

1. insert the scope row with `current_number = 0`, ignoring the conflict when
   it already exists;
2. increment `current_number` for the scope and set `updated_at`;
3. read `current_number` back and return it.

The write comes first, so the database serializes concurrent reservations of
the same scope on the row (or, in SQLite, on the file). No `SELECT ... FOR
UPDATE` is used: it does not lock a row that does not exist yet, and it is a
no-op in SQLite, where it would hand out the same number twice. The same
statements run on SQLite, MySQL and PostgreSQL.

The counter is an unsigned big integer. A reservation that would go past
999 999 999 (`Fiscal::MAX_DOCUMENT_NUMBER`, the `stDocumentNumber` bound) fails
with `SequenceException` `sequence.exhausted`, and the transaction rolls back,
so the stored value stays at 999 999 999.

## Continuing a numbering

`SequenceStore::continueAfter(SequenceScope $scope, int $number): void` sets the
last number used in a scope, so the next reservation returns `$number + 1`. Use
it once, before the first document, to carry on the numbering of the system the
package replaces. It runs like `next()`: one short transaction that writes the
scope row before reading it, refused inside a transaction of its connection
(`sequence.inside_transaction`).

The table remembers the number last set this way (`seeded_number`). Until the
scope reserves a number after it, `continueAfter()` accepts any number in range,
so a mistyped seed is corrected by calling it again. Once a number has been
reserved, the counter is locked: the number it already holds changes nothing, so
a retried setup is safe; a lower one fails with `SequenceException`
`sequence.lowered` (`currentNumber` and `number` in `context`), because it would
hand out numbers already issued; a higher one fails with `sequence.already_used`
(same `context`), because skipping ahead would leave a gap in a numbering that
has to be continuous. A number below 0 or above 999 999 999 fails with
`sequence.out_of_range`. Exceptions of
the store carry the scope as `environment`, `emitterTaxId`, `fiscalYear`,
`ledCode` and `documentTypeCode` in `context`.

### Contention and outages

The store retries a reservation the database reports as a deadlock, a lock
timeout or `database is locked`, up to `DatabaseSequenceStore::ATTEMPTS` (5)
times. Any other database failure, or a
lock that outlasts the attempts, fails with `SequenceException`
`sequence.unavailable`, with `retryable` set to true, the scope (emitter NIF,
fiscal year, LED and document type code) in `context` and the database
exception as `previous`. The message is the code, never the SQL. A failed
reservation rolls back, so it neither consumes nor skips a number.

A database that fails while it commits the reservation (the connection drops
during `COMMIT`, for instance) also gives `sequence.unavailable`, but the
package cannot tell whether the number was stored. When it was, the retry
receives the next number and the first one is a gap: close it with an UDN event
as described below.

### Transactions of the caller

`next()` refuses to run while its connection is already inside a transaction,
with `SequenceException` `sequence.inside_transaction` (`retryable` false, the
scope in `context`). Inside the caller's transaction the reservation would only
be a savepoint: a failure after it would roll the counter back while the
caller still holds the number, and the next document would reuse it, which the
authority refuses as a broken sequence (DN-SEQ). Reserve, and prepare, before
opening a transaction on the sequence connection, or keep the sequences on a
connection of their own (`efatura.database.connection`); a transaction on
another connection does not matter. `PrepareDocumentAction` fails the same way,
before it reserves anything.

### SQLite

SQLite has one writer per database file. A connection that finds the file
locked waits up to its `busy_timeout` (in milliseconds, set on the connection in
`config/database.php`), polling rather than queueing, so under heavy contention
one process can be passed over for the whole timeout. Set a `busy_timeout`
(5000 is a reasonable start) on any SQLite connection that several workers use
for numbering; without one, PDO waits 60 seconds. For many processes issuing
documents at once, prefer MySQL or PostgreSQL, where the reservation only locks
the row of its scope.

The test suite runs eight processes that reserve 50 numbers each from one SQLite
file and expects exactly the numbers 1 to 400, without repeats or gaps.

## The migration

The table is created by a publishable migration, never run from the package:

```sh
php artisan efatura:install
# or
php artisan vendor:publish --tag=efatura-migrations
```

`efatura:install` copies `create_efatura_sequences_table` into
`database/migrations` unless a migration with that name is already there. The
migration reads `efatura.database.connection` and
`efatura.database.sequences_table` when it runs, so set them first. The table
has `environment` (the repository code), `emitter_tax_id` (`char(9)`),
`fiscal_year`, `led_code`, `document_type_code`, `current_number` and
`seeded_number` (both default 0) and timestamps, with the five scope columns as its primary key. Then run `php artisan migrate`.

Rolling the migration back drops the table only while it is empty. A table that
still holds counters makes the rollback fail with `DefinitionException`
(`definition.sequences_in_use`) and stays as it is, because dropping it would
restart every scope at 1 and hand out numbers already issued. Drop it by hand
when the counters are no longer needed.

### Upgrading an older table

A table created before counters were kept per repository has no `environment`
and no `seeded_number` column; `vendor:publish` skips the migration already there, every reservation
fails with `sequence.unavailable`, and readiness reports
`readiness.sequences_table_outdated`. Never drop and recreate it: the counters
would restart at 1. Move them into a new table instead, in a migration of the
application, giving the existing rows the repository code they were issued
against (1 production, 2 homologation, 3 test):

```php
$schema = Schema::connection(config('efatura.database.connection'));
$table  = config('efatura.database.sequences_table');
$schema->rename($table, $table . '_previous');

$schema->create($table, function (Blueprint $table): void {
    $table->unsignedTinyInteger('environment');
    $table->char('emitter_tax_id', 9);
    $table->unsignedSmallInteger('fiscal_year');
    $table->unsignedInteger('led_code');
    $table->unsignedSmallInteger('document_type_code');
    $table->unsignedBigInteger('current_number')->default(0);
    $table->unsignedBigInteger('seeded_number')->default(0);
    $table->timestamps();
    $table->primary(['environment', 'emitter_tax_id', 'fiscal_year', 'led_code', 'document_type_code']);
});

$database = DB::connection(config('efatura.database.connection'));
$database->table($table)->insertUsing(
    ['environment', 'emitter_tax_id', 'fiscal_year', 'led_code', 'document_type_code', 'current_number', 'created_at', 'updated_at'],
    $database->table($table . '_previous')
        ->selectRaw('1, emitter_tax_id, fiscal_year, led_code, document_type_code, current_number, created_at, updated_at'),
);

$schema->drop($table . '_previous');
```

The copied counters keep `seeded_number` at 0, so every counter above 0 stays
locked, including one seeded before the upgrade that has not issued yet; seed
those again only by editing `seeded_number` to match `current_number` first. Run it with no issuance in flight. A table that already has
`environment` only needs the `seeded_number` column added with default 0. An
application with few scopes can instead create the new table and seed each scope
with `continueAfter()`.

## Gaps, UDN and resuming

A reserved number is consumed. `PrepareDocumentAction` loads the signing
credentials before it reserves, so a wrong certificate configuration never
consumes a number; any failure after the reservation (XML, schema, signature,
packaging, or an error that is not a package exception at all) throws
`PreparationException`
(`preparation.failed_after_allocation`) with the `documentNumber`, the `iud`
and the scope in `context`. The next call receives the next number. Close the
gap with an UDN event for that number (see [identifiers, XML and schema
validation](05-xml.md)), or resume the same document.

To resume, set `header.documentNumber` to the reserved number and prepare the
document again: a document that already carries a number reserves nothing and
does not read the counter. The same applies to numbers allocated outside the
package. The authority checks DN-SEQ later, so the package does not compare
given numbers with the counter.

Pass the IUD the document already received as well, so the resumed document
keeps it: `PrepareDocumentAction::handle($document, iud: $iud)` (and
`NumberDocumentAction::handle($document, $repository, $iud)`) reuses its random
code, and fails validation on `iud` (`The iud does not identify this
document.`) when the IUD is not one of this document: another number, date,
emitter, LED, type or repository, or a document without a number. An IUD that
is not an IUD fails on `iud` with the usual IUD message. Without the IUD a
resumed document gets a new random code and therefore a new IUD, which is only
right when the first IUD never left the process.

### Rejected or unknown

A number is spent differently by the two answers that are not an authorization
(see [issuance](10-issuance.md#outcomes)). A rejected document was validated and
refused, and the platform stored nothing: correct it and resume with the same
number and IUD, or close the number with an UDN event if the document is
abandoned. An unknown outcome (`transport.outcome_unknown`) may have been
authorized: never issue an UDN for it and never prepare it again; reconcile it by
IUD with `ReconcileDocumentAction` and resend the same `PreparedDocument` only when
the platform does not hold it.

## Tests

`Sequence\InMemorySequenceStore` implements the contract in memory with the same
scope, exhaustion and continuation rules, plus `current()` to read a
counter. Bind it in a test container:

```php
$this->app->instance(SequenceStore::class, new InMemorySequenceStore);
```

It is not shared between processes or requests; never use it to issue real
documents.

Reservations refuse to run inside a transaction on the sequence connection
(`sequence.inside_transaction`). A test suite that wraps each test in a
transaction (`RefreshDatabase`, `DatabaseTransactions`) on that connection
therefore needs one of two setups: bind `InMemorySequenceStore` as above, or
point `efatura.database.connection` at a connection outside
`$connectionsToTransact`, backed by a file or a server database migrated on that
connection. An in-memory SQLite connection is a separate database per
connection and does not see the migrated table.

---

Previous: [Identifiers, XML and schema validation](05-xml.md) · [Index](00-index.md) · Next: [Signing](07-signing.md)
