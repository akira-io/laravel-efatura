<?php

declare(strict_types=1);

namespace Akira\Efatura;

use Akira\Efatura\Builders\DocumentBuilder;
use Akira\Efatura\Builders\EventBuilder;
use Akira\Efatura\Configuration\EfaturaConfig;
use Akira\Efatura\Contracts\Transport;
use Akira\Efatura\Enums\TransportDriver;
use Akira\Efatura\Exceptions\DefinitionException;
use Akira\Efatura\Issuance\IssuerServices;
use Akira\Efatura\Transport\TransportResolver;
use Illuminate\Container\Container as LaravelContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;
use Psr\Clock\ClockInterface;

final readonly class EfaturaManager
{
    private Efatura $efatura;

    public function __construct(
        private EfaturaConfig $config,
        private ClockInterface $clock,
        private TransportResolver $transports,
        private ?Container $container = null,
    ) {
        $this->efatura = new Efatura($config, $clock);
    }

    public function config(): EfaturaConfig
    {
        return $this->config;
    }

    public function withConfig(EfaturaConfig $config): self
    {
        return new self($config, $this->clock, $this->transports->withConfig($config), $this->container);
    }

    public function forIssuer(EfaturaConfig $config, ?Transport $transport = null): Issuer
    {
        return new Issuer(new Efatura($config, $this->clock), new IssuerServices($this->container ?? LaravelContainer::getInstance(), $config, $transport));
    }

    public function efatura(): Efatura
    {
        return $this->efatura;
    }

    public function invoice(): DocumentBuilder
    {
        return $this->efatura->invoice();
    }

    public function event(): EventBuilder
    {
        return $this->efatura->event();
    }

    public function driver(?string $name = null): Transport
    {
        $driver = $name === null ? null : TransportDriver::tryFrom(Str::lower($name)) ?? throw DefinitionException::transportDriver($name);

        return $this->transports->driver($driver);
    }
}
