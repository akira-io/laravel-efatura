<?php

declare(strict_types=1);

use Akira\Efatura\Exceptions\DefinitionException;
use Akira\Efatura\Facades\Efatura;
use Akira\Efatura\Packaging\PreparedDocument;
use Akira\Efatura\Testing\FakeTransport;
use Akira\Efatura\Tests\Support\IssuerFixtures as I;
use Akira\Efatura\Tests\Support\SequenceFixtures;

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
