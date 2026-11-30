<?php

declare(strict_types=1);

use Akira\Efatura\Enums\Environment;
use Akira\Efatura\Enums\SignatureProfile;
use Akira\Efatura\Exceptions\DefinitionException;
use Akira\Efatura\Facades\Efatura;
use Akira\Efatura\Packaging\PackagedArchive;
use Akira\Efatura\Packaging\PreparedDocument;
use Akira\Efatura\Signing\SignedXml;
use Akira\Efatura\Support\Fiscal;
use Akira\Efatura\Testing\FakeTransport;
use Akira\Efatura\Tests\Support\IssuerFixtures as I;
use Akira\Efatura\Tests\Support\SequenceFixtures;
use Carbon\CarbonImmutable;

beforeEach(function (): void {
    SequenceFixtures::migrate();
    $this->fake     = resolve(FakeTransport::class);
    $this->issuer   = Efatura::forIssuer(I::config('first'), $this->fake);
    $this->prepared = $this->issuer->prepare(I::invoice(I::FIRST));
});

it('restores a prepared document from its json form with the same bytes', function (): void {
    $stored   = json_encode($this->prepared->toArray(), JSON_THROW_ON_ERROR);
    $restored = PreparedDocument::fromArray(json_decode($stored, true, flags: JSON_THROW_ON_ERROR));

    expect($restored->signed)->toEqual($this->prepared->signed)
        ->and($restored->archive)->toEqual($this->prepared->archive)
        ->and($restored->document->toArray())->toBe($this->prepared->document->toArray())
        ->and([$restored->iud, $restored->unsignedXml, $restored->allocated])->toBe([$this->prepared->iud, $this->prepared->unsignedXml, true])
        ->and($restored->archive->bytes)->toBe($this->prepared->archive->bytes)
        ->and($restored->signed->xml)->toBe($this->prepared->signed->xml)
        ->and($restored->toArray())->toBe($this->prepared->toArray());
});

it('restores the signing time on the cabo verde clock with its microseconds', function (): void {
    $signed   = new SignedXml('<x/>', 'id', SignatureProfile::Enveloped, CarbonImmutable::parse('2026-03-01 23:30:15.123456', Fiscal::TIMEZONE), 'digest', 'issuer', '1');
    $prepared = new PreparedDocument($this->prepared->document, $this->prepared->iud, '<u/>', $signed, $this->prepared->archive, true);
    $restored = PreparedDocument::fromArray($prepared->toArray())->signed->signingTime;

    expect($restored->format('Y-m-d H:i:s.u'))->toBe('2026-03-01 23:30:15.123456')
        ->and($restored->getTimezone()->getName())->toBe(Fiscal::TIMEZONE)
        ->and($prepared->toArray()['signed']['signingTime'])->toBe('2026-03-02T00:30:15.123456Z');
});

it('keeps a self-billed archive and a preparation that reserved no number', function (): void {
    $archive  = $this->prepared->archive;
    $prepared = new PreparedDocument(
        $this->prepared->document,
        $this->prepared->iud,
        $this->prepared->unsignedXml,
        $this->prepared->signed,
        new PackagedArchive($archive->bytes, $archive->kind, $archive->entries, Environment::Production, $archive->emitters, true),
        false,
    );
    $restored = PreparedDocument::fromArray($prepared->toArray());

    expect([$restored->allocated, $restored->archive->selfBilled, $restored->archive->repository])->toBe([false, true, Environment::Production]);
});

it('submits and reconciles a restored document in another process', function (): void {
    $restored = PreparedDocument::fromArray(json_decode(json_encode($this->prepared->toArray(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR));
    $later    = Efatura::forIssuer(I::config('first'), $this->fake->accept($restored->iud));

    expect($later->submit($restored)->authorized())->toBeTrue()
        ->and($this->fake->submitted()[0]->bytes)->toBe($this->prepared->archive->bytes)
        ->and($later->reconcile($restored)->iud)->toBe($this->prepared->iud)
        ->and($this->fake->lookedUp())->toBe([$this->prepared->iud]);
});

it('names the field of a stored prepared document it cannot restore', function (Closure $damage, string $field): void {
    $stored = $damage($this->prepared->toArray());

    expect(fn (): PreparedDocument => PreparedDocument::fromArray($stored))
        ->toThrow(DefinitionException::class, sprintf('The stored prepared document has no valid %s.', $field));
})->with([
    'another format'        => [fn (array $stored): array => [...$stored, 'format' => 2], 'format'],
    'unknown document type' => [fn (array $stored): array => [...$stored, 'documentType' => 'XXX'], 'documentType'],
    'missing iud'           => [fn (array $stored): array => array_diff_key($stored, ['iud' => true]), 'iud'],
    'missing signed'        => [fn (array $stored): array => [...$stored, 'signed' => 'x'], 'signed'],
    'unknown profile'       => [fn (array $stored): array => [...$stored, 'signed' => [...$stored['signed'], 'profile' => 'x']], 'signed.profile'],
    'bytes not base64'      => [fn (array $stored): array => [...$stored, 'archive' => [...$stored['archive'], 'bytes' => '%%']], 'archive.bytes'],
    'unknown kind'          => [fn (array $stored): array => [...$stored, 'archive' => [...$stored['archive'], 'kind' => 'x']], 'archive.kind'],
    'unknown repository'    => [fn (array $stored): array => [...$stored, 'archive' => [...$stored['archive'], 'repository' => 9]], 'archive.repository'],
    'entries not strings'   => [fn (array $stored): array => [...$stored, 'archive' => [...$stored['archive'], 'entries' => [1]]], 'archive.entries'],
    'entries not a list'    => [fn (array $stored): array => [...$stored, 'archive' => [...$stored['archive'], 'entries' => ['a' => 'b']]], 'archive.entries'],
    'self billed not bool'  => [fn (array $stored): array => [...$stored, 'archive' => [...$stored['archive'], 'selfBilled' => 1]], 'archive.selfBilled'],
]);
