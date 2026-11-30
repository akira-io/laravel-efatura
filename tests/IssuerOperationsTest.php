<?php

declare(strict_types=1);

use Akira\Efatura\Enums\ArtifactKind;
use Akira\Efatura\Enums\EmissionMode;
use Akira\Efatura\Facades\Efatura;
use Akira\Efatura\Testing\FakeTransport;
use Akira\Efatura\Tests\Support\IssuerFixtures as I;
use Akira\Efatura\Tests\Support\PreparationFixtures as P;
use Akira\Efatura\Tests\Support\SelfBillingFixtures as S;
use Akira\Efatura\Tests\Support\SequenceFixtures;
use Akira\Efatura\Transport\SelfBillingAuthorization;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function (): void {
    SequenceFixtures::migrate();
    $this->fake = resolve(FakeTransport::class);
});

it('builds, renders and stores the dfa of each issuer with its own settings', function (): void {
    Storage::fake('first-archive');
    $cache  = sys_get_temp_dir() . '/efatura-issuer-dfa-' . Str::uuid()->toString();
    $issuer = Efatura::forIssuer(I::config('first', ['dfa' => ['base_url' => 'https://first.efatura.cv/dfe/view', 'cache_path' => $cache]]), $this->fake);

    try {
        $issued   = $issuer->issue(I::invoice(I::FIRST));
        $dfa      = $issuer->dfa($issued);
        $rendered = $issuer->renderDfa($dfa);
        $stored   = $issuer->store($issued, $rendered);

        expect($issued->authorized())->toBeTrue()
            ->and($dfa->mode)->toBe(EmissionMode::Online)
            ->and($dfa->qrPayload)->toBe('https://first.efatura.cv/dfe/view/' . $issued->prepared->iud)
            ->and($rendered->iud)->toBe($issued->prepared->iud)
            ->and(is_dir($cache . '/fonts'))->toBeTrue()
            ->and(collect($stored)->pluck('kind')->all())->toBe([ArtifactKind::SignedXml, ArtifactKind::Archive, ArtifactKind::Response, ArtifactKind::Dfa])
            ->and(Storage::disk('first-archive')->allFiles())->toHaveCount(4);
    } finally {
        new Filesystem()->deleteDirectory($cache);
    }
});

it('prepares, submits and issues the events of each issuer with its own certificate', function (): void {
    $first  = Efatura::forIssuer(I::config('first'), $this->fake);
    $second = Efatura::forIssuer(I::config('second', ['transmitter' => ['tax_id' => '900800700']]), $this->fake);

    $prepared = $first->prepareEvent(P::event());
    $issued   = $second->issueEvent(P::event());
    $answered = $first->submitEvent($prepared);

    expect($prepared->signed->serialNumber)->toBe((string) hexdec(I::FIRST_SERIAL))
        ->and($prepared->event->emission?->transmitterTaxId->value)->toBe(P::TRANSMITTER)
        ->and($issued->prepared->signed->serialNumber)->toBe((string) hexdec(I::SECOND_SERIAL))
        ->and($issued->prepared->event->emission?->transmitterTaxId->value)->toBe('900800700')
        ->and($issued->authorized())->toBeTrue()
        ->and($answered->authorized())->toBeTrue()
        ->and($this->fake->submitted())->toHaveCount(2);
});

it('asks the transport of the issuer for a self-billing authorization', function (): void {
    $granted = new SelfBillingAuthorization(S::AUTHORIZATION_ID, 3600, S::iud(), 'AUTOFATURA', 7, 42);
    $issuer  = Efatura::forIssuer(I::config('first'), $this->fake->grantSelfBilling($granted));

    expect($issuer->authorizeSelfBilling(S::request()))->toBe($granted)
        ->and($this->fake->selfBillingRequests())->toHaveCount(1);
});

it('reconciles a prepared document through the transport of the issuer', function (): void {
    $issuer   = Efatura::forIssuer(I::config('second'), $this->fake);
    $prepared = $issuer->prepare(I::invoice(I::SECOND));

    expect($issuer->reconcile($prepared)->authorized())->toBeFalse()
        ->and($this->fake->lookedUp())->toBe([$prepared->iud]);
});
