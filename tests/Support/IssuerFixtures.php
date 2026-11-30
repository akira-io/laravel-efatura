<?php

declare(strict_types=1);

namespace Akira\Efatura\Tests\Support;

use Akira\Efatura\Configuration\CertificateConfig;
use Akira\Efatura\Configuration\EfaturaConfig;
use Akira\Efatura\Data\ElectronicInvoiceData;
use Akira\Efatura\Tests\Support\DocumentFixtures as F;
use Carbon\CarbonImmutable;

final class IssuerFixtures
{
    public const string FIRST = '100200300';

    public const string SECOND = '200300400';

    public const string FIRST_SERIAL = '0A01';

    public const string SECOND_SERIAL = '0B02';

    public static function signer(string $name): TestCertificate
    {
        return CertificateFixtures::issue(CertificateFixtures::key($name), $name === 'first' ? self::FIRST_SERIAL : self::SECOND_SERIAL);
    }

    /**
     * @param array<array-key, mixed> $overrides
     */
    public static function config(string $name, array $overrides = []): EfaturaConfig
    {
        CarbonImmutable::setTestNow(DocumentXmlGraphs::NOW);
        $signer = self::signer($name);
        $config = ConfigFixtures::load(array_replace_recursive([
            'environment' => 'test',
            'transmitter' => ['tax_id' => PreparationFixtures::TRANSMITTER, 'middleware_key' => str_repeat('k', 64)],
            'software'    => ['code' => 'APP', 'name' => 'Fiscal App', 'version' => '1.0'],
            'emitter'     => ['tax_id' => $name === 'first' ? self::FIRST : self::SECOND],
            'storage'     => ['disk' => $name . '-archive', 'path' => $name . '-documents'],
            'cache'       => ['store' => 'array'],
            'database'    => ['connection' => 'testing'],
            'http'        => ['retry_delay_milliseconds' => 0],
        ], $overrides));

        return self::withCertificates($config, CertificateConfig::fromContents($signer->pem, $signer->keyPem(), disk: 'unconfigured-disk'));
    }

    public static function withCertificates(EfaturaConfig $config, CertificateConfig $certificates): EfaturaConfig
    {
        return new EfaturaConfig(
            emitter: $config->emitter,
            transmitter: $config->transmitter,
            software: $config->software,
            environment: $config->environment,
            certificates: $certificates,
            storage: $config->storage,
            cache: $config->cache,
            database: $config->database,
            queue: $config->queue,
            http: $config->http,
            driver: $config->driver,
            exchangeRates: $config->exchangeRates,
            dfa: $config->dfa,
        );
    }

    public static function invoice(string $emitter): ElectronicInvoiceData
    {
        return SequenceFixtures::invoice(['serie' => 'A'], [
            'emission' => null,
            'emitter'  => ['taxId' => ['value' => $emitter, 'countryCode' => 'CV'], ...array_diff_key(F::payload()['emitter'], ['taxId' => true])],
        ]);
    }
}
