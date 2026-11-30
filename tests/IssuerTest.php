<?php

declare(strict_types=1);

use Akira\Efatura\Actions\PrepareDocumentAction;
use Akira\Efatura\Builders\DocumentBuilder;
use Akira\Efatura\Builders\EventBuilder;
use Akira\Efatura\Configuration\EfaturaConfig;
use Akira\Efatura\Contracts\ArtifactStore;
use Akira\Efatura\Contracts\DfaRenderer;
use Akira\Efatura\Contracts\SequenceStore;
use Akira\Efatura\Dfa\DfaData;
use Akira\Efatura\Dfa\RenderedDfa;
use Akira\Efatura\EfaturaManager;
use Akira\Efatura\Enums\ArtifactKind;
use Akira\Efatura\Enums\DocumentType;
use Akira\Efatura\Enums\Environment;
use Akira\Efatura\Exceptions\SequenceException;
use Akira\Efatura\Exceptions\StorageException;
use Akira\Efatura\Facades\Efatura;
use Akira\Efatura\Issuer;
use Akira\Efatura\Sequence\InMemorySequenceStore;
use Akira\Efatura\Sequence\SequenceScope;
use Akira\Efatura\Storage\StoredArtifact;
use Akira\Efatura\Testing\FakeTransport;
use Akira\Efatura\Tests\Support\CertificateFixtures as C;
use Akira\Efatura\Tests\Support\IssuerFixtures as I;
use Akira\Efatura\Tests\Support\PreparationFixtures as P;
use Akira\Efatura\Tests\Support\SequenceFixtures as S;
use Akira\Efatura\Transport\MiddlewareTransport;
use Akira\Efatura\Transport\TransportResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Psr\Clock\ClockInterface;

beforeEach(function (): void {
    S::migrate();
    $this->first  = Efatura::forIssuer(I::config('first'));
    $this->second = Efatura::forIssuer(I::config('second'));
});

it('binds each issuer to its own configuration and builders', function (): void {
    expect($this->first)->toBeInstanceOf(Issuer::class)
        ->and($this->first->config()->emitter?->taxId)->toBe(I::FIRST)
        ->and($this->second->config()->emitter?->taxId)->toBe(I::SECOND)
        ->and($this->first->invoice())->toEqual(new DocumentBuilder($this->first->config(), resolve(ClockInterface::class)))
        ->and($this->second->invoice())->not->toEqual(new DocumentBuilder($this->first->config(), resolve(ClockInterface::class)))
        ->and($this->second->event())->toEqual(new EventBuilder($this->second->config(), resolve(ClockInterface::class)))
        ->and($this->first->transport())->toBeInstanceOf(MiddlewareTransport::class);
});

it('signs the documents of each issuer with its own certificate held in memory', function (): void {
    $first  = $this->first->prepare(I::invoice(I::FIRST));
    $second = $this->second->prepare(I::invoice(I::SECOND));

    expect($first->signed->serialNumber)->toBe((string) hexdec(I::FIRST_SERIAL))
        ->and($second->signed->serialNumber)->toBe((string) hexdec(I::SECOND_SERIAL))
        ->and($first->signed->certificateDigest)->toBe(base64_encode(hash('sha256', I::signer('first')->der(), true)))
        ->and($second->signed->certificateDigest)->toBe(base64_encode(hash('sha256', I::signer('second')->der(), true)));
});

it('numbers the documents of each issuer in its own sequence of the shared table', function (): void {
    $numbers = [
        $this->first->prepare(I::invoice(I::FIRST))->document->header->documentNumber,
        $this->second->prepare(I::invoice(I::SECOND))->document->header->documentNumber,
        $this->first->prepare(I::invoice(I::FIRST))->document->header->documentNumber,
    ];

    expect($numbers)->toBe([1, 1, 2])
        ->and(DB::table('efatura_sequences')->orderBy('emitter_tax_id')->pluck('current_number', 'emitter_tax_id')->all())
        ->toBe([I::FIRST => 2, I::SECOND => 1]);
});

it('reserves the numbers of an issuer in the table its configuration names', function (): void {
    DB::statement('CREATE TABLE second_sequences AS SELECT * FROM efatura_sequences WHERE 0');
    DB::statement('CREATE UNIQUE INDEX second_sequences_scope ON second_sequences (emitter_tax_id, fiscal_year, led_code, document_type_code)');
    $second = Efatura::forIssuer(I::config('second', ['database' => ['sequences_table' => 'second_sequences']]));

    $second->prepare(I::invoice(I::SECOND));

    $this->first->prepare(I::invoice(I::FIRST));

    expect(DB::table('second_sequences')->pluck('emitter_tax_id')->all())->toBe([I::SECOND])
        ->and(DB::table('efatura_sequences')->pluck('emitter_tax_id')->all())->toBe([I::FIRST]);
});

it('keeps using a sequence store the application bound', function (): void {
    $store = new InMemorySequenceStore;
    app()->instance(SequenceStore::class, $store);

    $prepared = Efatura::forIssuer(I::config('first'))->prepare(I::invoice(I::FIRST));

    expect($prepared->document->header->documentNumber)->toBe(1)
        ->and($store->next(S::scope()))->toBe(2)
        ->and(DB::table('efatura_sequences')->count())->toBe(0);
});

it('keeps using an artifact store and a dfa renderer the application bound', function (): void {
    $store = new class implements ArtifactStore
    {
        public function put(string $iud, ArtifactKind $kind, string $contents): StoredArtifact
        {
            return new StoredArtifact($iud, $kind, 'bound', 'bound/' . $iud, strlen($contents), '');
        }

        public function get(StoredArtifact $artifact): string
        {
            return '';
        }
    };
    $renderer = new class implements DfaRenderer
    {
        public function render(DfaData $data): RenderedDfa
        {
            throw new RuntimeException('bound renderer');
        }
    };
    app()->instance(ArtifactStore::class, $store);
    app()->instance(DfaRenderer::class, $renderer);

    $issuer = Efatura::forIssuer(I::config('first'), resolve(FakeTransport::class));
    $dfa    = $issuer->dfa($issuer->issue(I::invoice(I::FIRST)));

    expect($issuer->artifacts())->toBe($store)
        ->and(fn (): RenderedDfa => $issuer->renderDfa($dfa))->toThrow(RuntimeException::class, 'bound renderer');
});

it('stores the artifacts of each issuer on its own disk and path', function (): void {
    Storage::fake('first-archive');
    Storage::fake('second-archive');
    $fake   = resolve(FakeTransport::class);
    $first  = Efatura::forIssuer(I::config('first'), $fake);
    $second = Efatura::forIssuer(I::config('second'), $fake);

    $firstPrepared  = $first->prepare(I::invoice(I::FIRST));
    $secondPrepared = $second->prepare(I::invoice(I::SECOND));
    $fake->accept($firstPrepared->iud)->accept($secondPrepared->iud);
    $firstStored  = $first->store($first->submit($firstPrepared));
    $secondStored = $second->store($second->submit($secondPrepared));

    expect(collect($firstStored)->pluck('disk')->unique()->all())->toBe(['first-archive'])
        ->and(collect($secondStored)->pluck('disk')->unique()->all())->toBe(['second-archive'])
        ->and($firstStored[0]->path)->toStartWith('first-documents/3/' . I::FIRST . '/')
        ->and($secondStored[0]->path)->toStartWith('second-documents/3/' . I::SECOND . '/')
        ->and(Storage::disk('first-archive')->allFiles())->toHaveCount(3)
        ->and(Storage::disk('second-archive')->allFiles())->toHaveCount(3)
        ->and($first->artifacts()->get($firstStored[0]))->toBe($firstPrepared->signed->xml)
        ->and(fn (): string => $second->artifacts()->get($firstStored[0]))->toThrow(StorageException::class)
        ->and($fake->submitted())->toHaveCount(2)
        ->and(collect($firstStored)->pluck('kind')->all())->toBe([ArtifactKind::SignedXml, ArtifactKind::Archive, ArtifactKind::Response]);
});

it('leaves the singleton configuration and actions untouched', function (): void {
    P::configure();
    $singleton = resolve(EfaturaConfig::class);

    $this->first->prepare(I::invoice(I::FIRST));
    $prepared = resolve(PrepareDocumentAction::class)->handle(P::invoice());

    expect(resolve(EfaturaConfig::class))->toBe($singleton)
        ->and($singleton->certificates->certificatePath)->toBe('signer.crt')
        ->and($prepared->signed->serialNumber)->toBe((string) hexdec(C::SHORT_SERIAL))
        ->and($prepared->document->emitter->taxId?->value)->toBe('100200300');
});

it('builds an issuer from a manager made without a container', function (): void {
    $manager = new EfaturaManager(resolve(EfaturaConfig::class), resolve(ClockInterface::class), resolve(TransportResolver::class));

    expect($manager->forIssuer(I::config('second'))->prepare(I::invoice(I::SECOND))->signed->serialNumber)->toBe((string) hexdec(I::SECOND_SERIAL));
});

it('seeds and numbers a production issuer apart from its test counters', function (): void {
    $production = Efatura::forIssuer(I::config('first', ['environment' => 'production', 'emitter' => ['led' => 1]]), resolve(FakeTransport::class));
    $scope      = $production->sequenceScope(DocumentType::Invoice, 2026);
    $production->continueSequenceAfter($scope, 0);
    $production->continueSequenceAfter($scope, 70);

    expect($scope->key())->toBe('1:' . I::FIRST . ':2026:1:1')
        ->and($production->prepare(I::invoice(I::FIRST))->document->header->documentNumber)->toBe(71)
        ->and($this->first->prepare(I::invoice(I::FIRST))->document->header->documentNumber)->toBe(1);
});

it('seeds the sequence of each issuer in its own scope', function (): void {
    $second = Efatura::forIssuer(I::config('second', ['emitter' => ['led' => 1]]));
    $scope  = $second->sequenceScope(DocumentType::Invoice, 2026);
    $second->continueSequenceAfter($scope, 300);

    expect($scope)->toEqual(new SequenceScope(I::SECOND, 2026, 1, DocumentType::Invoice, Environment::Test))
        ->and($this->first->sequenceScope(DocumentType::Receipt, 2027, 4)->key())->toBe('3:' . I::FIRST . ':2027:4:4')
        ->and($second->prepare(I::invoice(I::SECOND))->document->header->documentNumber)->toBe(301)
        ->and($this->first->prepare(I::invoice(I::FIRST))->document->header->documentNumber)->toBe(1)
        ->and(fn () => $second->continueSequenceAfter($scope, 299))->toThrow(SequenceException::class, 'sequence.lowered');
});
