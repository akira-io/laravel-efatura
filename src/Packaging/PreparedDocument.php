<?php

declare(strict_types=1);

namespace Akira\Efatura\Packaging;

use Akira\Efatura\Data\DocumentData;
use Akira\Efatura\Enums\DocumentType;
use Akira\Efatura\Enums\Environment;
use Akira\Efatura\Enums\PackageKind;
use Akira\Efatura\Enums\SignatureProfile;
use Akira\Efatura\Exceptions\DefinitionException;
use Akira\Efatura\Signing\SignedXml;
use Akira\Efatura\Support\Fiscal;
use Carbon\CarbonImmutable;

final readonly class PreparedDocument
{
    public const int FORMAT = 1;

    public function __construct(
        public DocumentData $document,
        public string $iud,
        public string $unsignedXml,
        public SignedXml $signed,
        public PackagedArchive $archive,
        public bool $allocated,
    ) {}

    /**
     * @param array<array-key, mixed> $stored
     */
    public static function fromArray(array $stored): self
    {
        $read = new StoredPayload($stored);
        if ($read->int('format') !== self::FORMAT) {
            throw DefinitionException::storedPreparation('format');
        }

        $type     = DocumentType::tryFrom($read->string('documentType')) ?? throw DefinitionException::storedPreparation('documentType');
        $signed   = $read->nested('signed');
        $archive  = $read->nested('archive');
        $document = $type->dataClass()::from($read->nested('document')->all());

        return new self(
            $document,
            $read->string('iud'),
            $read->string('unsignedXml'),
            new SignedXml(
                $signed->string('xml'),
                $signed->string('id'),
                SignatureProfile::tryFrom($signed->string('profile')) ?? throw DefinitionException::storedPreparation('signed.profile'),
                Fiscal::local(CarbonImmutable::parse($signed->string('signingTime'))),
                $signed->string('certificateDigest'),
                $signed->string('issuerName'),
                $signed->string('serialNumber'),
            ),
            new PackagedArchive(
                $archive->bytes('bytes'),
                PackageKind::tryFrom($archive->string('kind')) ?? throw DefinitionException::storedPreparation('archive.kind'),
                $archive->strings('entries'),
                Environment::tryFrom($archive->int('repository')) ?? throw DefinitionException::storedPreparation('archive.repository'),
                $archive->strings('emitters'),
                $archive->bool('selfBilled'),
            ),
            $read->bool('allocated'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'format'       => self::FORMAT,
            'documentType' => $this->document->type()->value,
            'document'     => $this->document->toArray(),
            'iud'          => $this->iud,
            'unsignedXml'  => $this->unsignedXml,
            'signed'       => [
                'xml'               => $this->signed->xml,
                'id'                => $this->signed->id,
                'profile'           => $this->signed->profile->value,
                'signingTime'       => $this->signed->signingTime->toIso8601ZuluString('microsecond'),
                'certificateDigest' => $this->signed->certificateDigest,
                'issuerName'        => $this->signed->issuerName,
                'serialNumber'      => $this->signed->serialNumber,
            ],
            'archive' => [
                'bytes'      => base64_encode($this->archive->bytes),
                'kind'       => $this->archive->kind->value,
                'entries'    => $this->archive->entries,
                'repository' => $this->archive->repository->value,
                'emitters'   => $this->archive->emitters,
                'selfBilled' => $this->archive->selfBilled,
            ],
            'allocated' => $this->allocated,
        ];
    }
}
