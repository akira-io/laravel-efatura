<?php

declare(strict_types=1);

namespace Akira\Efatura\Configuration;

use Akira\Efatura\Concerns\RedactsSensitiveParameters;
use Akira\Efatura\Concerns\RefusesSerialization;
use Akira\Efatura\Exceptions\ConfigurationException;
use Akira\Efatura\Support\Secret;
use JsonSerializable;
use SensitiveParameter;

final readonly class CertificateConfig implements JsonSerializable
{
    use RedactsSensitiveParameters;
    use RefusesSerialization;

    private ?Secret $passphrase;

    private ?Secret $certificate;

    private ?Secret $privateKey;

    public function __construct(
        public string $disk,
        public ?string $certificatePath,
        public ?string $privateKeyPath,
        #[SensitiveParameter]
        ?string $passphrase,
        public ?string $caBundlePath = null,
        #[SensitiveParameter]
        ?string $certificate = null,
        #[SensitiveParameter]
        ?string $privateKey = null,
    ) {
        if ($certificate !== null && $certificatePath !== null) {
            throw new ConfigurationException('configuration.ambiguous_source', 'efatura.certificates.certificate_path');
        }

        if ($privateKey !== null && $privateKeyPath !== null) {
            throw new ConfigurationException('configuration.ambiguous_source', 'efatura.certificates.private_key_path');
        }

        $this->passphrase  = Secret::from($passphrase);
        $this->certificate = Secret::from($certificate);
        $this->privateKey  = Secret::from($privateKey);
    }

    public static function fromContents(
        #[SensitiveParameter]
        string $certificate,
        #[SensitiveParameter]
        ?string $privateKey = null,
        #[SensitiveParameter]
        ?string $passphrase = null,
        ?string $caBundlePath = null,
        string $disk = 'local',
    ): self {
        return new self($disk, null, null, $passphrase, $caBundlePath, $certificate, $privateKey);
    }

    public function passphrase(): ?string
    {
        return $this->passphrase?->reveal();
    }

    public function certificate(): ?string
    {
        return $this->certificate?->reveal();
    }

    public function privateKey(): ?string
    {
        return $this->privateKey?->reveal();
    }
}
