<?php

declare(strict_types=1);

namespace Akira\Efatura\Sequence;

use Akira\Efatura\Data\DocumentData;
use Akira\Efatura\Enums\DocumentType;
use Akira\Efatura\Enums\Environment;
use Akira\Efatura\Exceptions\DefinitionException;
use Akira\Efatura\Exceptions\SequenceException;
use Akira\Efatura\Support\Fiscal;
use Akira\Efatura\Support\FiscalRules;
use Carbon\CarbonImmutable;

final readonly class SequenceScope
{
    public function __construct(
        public string $emitterTaxId,
        public int $year,
        public int $ledCode,
        public DocumentType $documentType,
        public Environment $environment,
    ) {
        if (! FiscalRules::isCvTaxId($emitterTaxId) || ! self::isFiscalYear($year) || ! FiscalRules::isLedCode($ledCode)) {
            throw DefinitionException::sequenceScope();
        }
    }

    public static function forDocument(DocumentData $document, Environment $environment): self
    {
        return new self(
            (string) $document->emitter->taxId?->value,
            Fiscal::local($document->header->issueDate)->year,
            $document->header->ledCode,
            $document->type(),
            $environment,
        );
    }

    public function key(): string
    {
        return implode(':', [$this->environment->code(), $this->emitterTaxId, $this->year, $this->ledCode, $this->documentType->code()]);
    }

    public function allocated(int $number): int
    {
        if ($number > Fiscal::MAX_DOCUMENT_NUMBER) {
            throw SequenceException::exhausted($this);
        }

        return $number;
    }

    public function continues(int $current, int $seeded, int $number): bool
    {
        if ($number < 0 || $number > Fiscal::MAX_DOCUMENT_NUMBER) {
            throw SequenceException::outOfRange($this, $number);
        }

        if ($current === $seeded) {
            return true;
        }

        if ($number === $current) {
            return false;
        }

        throw $number < $current
            ? SequenceException::lowered($this, $current, $number)
            : SequenceException::alreadyUsed($this, $current, $number);
    }

    /**
     * @return array<string, int|string>
     */
    public function context(): array
    {
        return [
            'environment'      => $this->environment->code(),
            'emitterTaxId'     => $this->emitterTaxId,
            'fiscalYear'       => $this->year,
            'ledCode'          => $this->ledCode,
            'documentTypeCode' => $this->documentType->code(),
        ];
    }

    private static function isFiscalYear(int $year): bool
    {
        return Fiscal::parse((string) $year, 'Y') instanceof CarbonImmutable && $year < CarbonImmutable::parse(Fiscal::IDENTIFIER_DATE_LIMIT)->year;
    }
}
