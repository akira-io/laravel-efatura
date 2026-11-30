<?php

declare(strict_types=1);

namespace Akira\Efatura;

use Akira\Efatura\Builders\DocumentBuilder;
use Akira\Efatura\Builders\EventBuilder;
use Akira\Efatura\Configuration\EfaturaConfig;
use Akira\Efatura\Contracts\ArtifactStore;
use Akira\Efatura\Contracts\Transport;
use Akira\Efatura\Data\DocumentData;
use Akira\Efatura\Data\EventData;
use Akira\Efatura\Data\SelfBillingAuthorizationRequestData;
use Akira\Efatura\Dfa\DfaData;
use Akira\Efatura\Dfa\RenderedDfa;
use Akira\Efatura\Enums\DocumentType;
use Akira\Efatura\Enums\SignatureProfile;
use Akira\Efatura\Issuance\IssuedDocument;
use Akira\Efatura\Issuance\IssuedEvent;
use Akira\Efatura\Issuance\IssuerServices;
use Akira\Efatura\Issuance\Reconciliation;
use Akira\Efatura\Packaging\PreparedDocument;
use Akira\Efatura\Packaging\PreparedEvent;
use Akira\Efatura\Readiness\ReadinessReport;
use Akira\Efatura\Sequence\SequenceScope;
use Akira\Efatura\Storage\StoredArtifact;
use Akira\Efatura\Transport\SelfBillingAuthorization;

final readonly class Issuer
{
    public function __construct(private Efatura $efatura, private IssuerServices $services) {}

    public function config(): EfaturaConfig
    {
        return $this->efatura->config();
    }

    public function invoice(): DocumentBuilder
    {
        return $this->efatura->invoice();
    }

    public function event(): EventBuilder
    {
        return $this->efatura->event();
    }

    public function transport(): Transport
    {
        return $this->services->transport();
    }

    public function artifacts(): ArtifactStore
    {
        return $this->services->artifacts();
    }

    public function sequenceScope(DocumentType $documentType, int $year, ?int $ledCode = null): SequenceScope
    {
        $config = $this->config();

        return new SequenceScope(
            (string) $config->emitter?->taxId,
            $year,
            $ledCode ?? (int) $config->emitter?->led,
            $documentType,
            $config->environment->environment,
        );
    }

    public function continueSequenceAfter(SequenceScope $scope, int $number): void
    {
        $this->services->sequences()->continueAfter($scope, $number);
    }

    public function prepare(
        DocumentData $document,
        bool $isSpecimen = false,
        SignatureProfile $profile = SignatureProfile::Enveloped,
        ?string $iud = null,
    ): PreparedDocument {
        return $this->services->prepareDocument()->handle($document, $isSpecimen, $profile, $iud);
    }

    public function submit(PreparedDocument $prepared): IssuedDocument
    {
        return $this->services->submitDocument()->handle($prepared);
    }

    public function issue(
        DocumentData $document,
        bool $isSpecimen = false,
        SignatureProfile $profile = SignatureProfile::Enveloped,
        ?string $iud = null,
    ): IssuedDocument {
        return $this->services->issueDocument()->handle($document, $isSpecimen, $profile, $iud);
    }

    public function reconcile(PreparedDocument|string $document, bool $selfBilled = false): Reconciliation
    {
        return $this->services->reconcile()->handle($document, $selfBilled);
    }

    public function prepareEvent(EventData $event, SignatureProfile $profile = SignatureProfile::Enveloped): PreparedEvent
    {
        return $this->services->prepareEvent()->handle($event, $profile);
    }

    public function submitEvent(PreparedEvent $prepared): IssuedEvent
    {
        return $this->services->submitEvent()->handle($prepared);
    }

    public function issueEvent(EventData $event, SignatureProfile $profile = SignatureProfile::Enveloped): IssuedEvent
    {
        return $this->services->issueEvent()->handle($event, $profile);
    }

    public function authorizeSelfBilling(SelfBillingAuthorizationRequestData $request): SelfBillingAuthorization
    {
        return $this->services->selfBilling()->handle($request);
    }

    public function readiness(bool $remote = false): ReadinessReport
    {
        return $this->services->readiness()->handle($remote, $this->config());
    }

    public function dfa(IssuedDocument|PreparedDocument $source, ?string $iuc = null): DfaData
    {
        return $this->services->buildDfa()->handle($source, $iuc);
    }

    public function renderDfa(DfaData $data): RenderedDfa
    {
        return $this->services->dfaRenderer()->render($data);
    }

    /**
     * @return list<StoredArtifact>
     */
    public function store(IssuedDocument $issued, ?RenderedDfa $dfa = null): array
    {
        return $this->services->storeArtifacts()->handle($issued, $dfa);
    }
}
