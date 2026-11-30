<?php

declare(strict_types=1);

namespace Akira\Efatura\Issuance;

use Akira\Efatura\Actions\BuildDfaDataAction;
use Akira\Efatura\Actions\CheckReadinessAction;
use Akira\Efatura\Actions\IssueDocumentAction;
use Akira\Efatura\Actions\IssueEventAction;
use Akira\Efatura\Actions\NumberDocumentAction;
use Akira\Efatura\Actions\PrepareDocumentAction;
use Akira\Efatura\Actions\PrepareEventAction;
use Akira\Efatura\Actions\ReconcileDocumentAction;
use Akira\Efatura\Actions\RequestSelfBillingAuthorizationAction;
use Akira\Efatura\Actions\ResolveEmissionContextAction;
use Akira\Efatura\Actions\StoreIssuedArtifactsAction;
use Akira\Efatura\Actions\SubmitArchiveAction;
use Akira\Efatura\Actions\SubmitPreparedDocumentAction;
use Akira\Efatura\Actions\SubmitPreparedEventAction;
use Akira\Efatura\Configuration\EfaturaConfig;
use Akira\Efatura\Contracts\ArtifactStore;
use Akira\Efatura\Contracts\DfaRenderer;
use Akira\Efatura\Contracts\SequenceStore;
use Akira\Efatura\Contracts\Transport;
use Akira\Efatura\Dfa\DompdfDfaRenderer;
use Akira\Efatura\Dfa\DompdfOptions;
use Akira\Efatura\Sequence\DatabaseSequenceStore;
use Akira\Efatura\Storage\FilesystemArtifactStore;
use Akira\Efatura\Transport\TransportResolver;
use Closure;
use Illuminate\Contracts\Container\Container;

final readonly class IssuerServices
{
    public function __construct(private Container $container, private EfaturaConfig $config, private ?Transport $transport = null) {}

    public function prepareDocument(): PrepareDocumentAction
    {
        return $this->container->make(PrepareDocumentAction::class, [
            'config'          => $this->config,
            'resolveEmission' => $this->resolveEmission(),
            'numberDocument'  => $this->container->make(NumberDocumentAction::class, ['sequences' => $this->sequences()]),
        ]);
    }

    public function submitDocument(): SubmitPreparedDocumentAction
    {
        return $this->container->make(SubmitPreparedDocumentAction::class, ['submitArchive' => $this->submitArchive()]);
    }

    public function issueDocument(): IssueDocumentAction
    {
        return $this->container->make(IssueDocumentAction::class, ['prepareDocument' => $this->prepareDocument(), 'submitDocument' => $this->submitDocument()]);
    }

    public function prepareEvent(): PrepareEventAction
    {
        return $this->container->make(PrepareEventAction::class, ['config' => $this->config, 'resolveEmission' => $this->resolveEmission()]);
    }

    public function submitEvent(): SubmitPreparedEventAction
    {
        return $this->container->make(SubmitPreparedEventAction::class, ['submitArchive' => $this->submitArchive()]);
    }

    public function issueEvent(): IssueEventAction
    {
        return $this->container->make(IssueEventAction::class, ['prepareEvent' => $this->prepareEvent(), 'submitEvent' => $this->submitEvent()]);
    }

    public function reconcile(): ReconcileDocumentAction
    {
        return $this->container->make(ReconcileDocumentAction::class, ['transport' => $this->transport()]);
    }

    public function selfBilling(): RequestSelfBillingAuthorizationAction
    {
        return $this->container->make(RequestSelfBillingAuthorizationAction::class, ['transport' => $this->transport()]);
    }

    public function readiness(): CheckReadinessAction
    {
        return $this->container->make(CheckReadinessAction::class);
    }

    public function buildDfa(): BuildDfaDataAction
    {
        return $this->container->make(BuildDfaDataAction::class, ['config' => $this->config]);
    }

    public function dfaRenderer(): DfaRenderer
    {
        $service = $this->container->make(DfaRenderer::class);

        return $this->scoped($service, DompdfDfaRenderer::class, fn (): DompdfDfaRenderer => $this->container->make(
            DompdfDfaRenderer::class,
            ['options' => $this->container->make(DompdfOptions::class, ['config' => $this->config])],
        ));
    }

    public function storeArtifacts(): StoreIssuedArtifactsAction
    {
        return $this->container->make(StoreIssuedArtifactsAction::class, ['store' => $this->artifacts()]);
    }

    public function artifacts(): ArtifactStore
    {
        $service = $this->container->make(ArtifactStore::class);

        return $this->scoped($service, FilesystemArtifactStore::class, fn (): FilesystemArtifactStore => $this->container->make(
            FilesystemArtifactStore::class,
            ['config' => $this->config->storage, 'cache' => $this->config->cache],
        ));
    }

    public function sequences(): SequenceStore
    {
        $service = $this->container->make(SequenceStore::class);

        return $this->scoped($service, DatabaseSequenceStore::class, fn (): DatabaseSequenceStore => $this->container->make(
            DatabaseSequenceStore::class,
            ['config' => $this->config->database],
        ));
    }

    public function transport(): Transport
    {
        return $this->transport ?? $this->container->make(TransportResolver::class)->withConfig($this->config)->driver();
    }

    /**
     * @template T of object
     *
     * @param  T            $service
     * @param  class-string $default
     * @param  Closure(): T $scoped
     * @return T
     */
    private function scoped(object $service, string $default, Closure $scoped): object
    {
        return $service instanceof $default ? $scoped() : $service;
    }

    private function resolveEmission(): ResolveEmissionContextAction
    {
        return $this->container->make(ResolveEmissionContextAction::class, ['config' => $this->config]);
    }

    private function submitArchive(): SubmitArchiveAction
    {
        return $this->container->make(SubmitArchiveAction::class, ['transport' => $this->transport(), 'config' => $this->config]);
    }
}
