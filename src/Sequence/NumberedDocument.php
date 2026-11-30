<?php

declare(strict_types=1);

namespace Akira\Efatura\Sequence;

use Akira\Efatura\Data\DocumentData;
use Akira\Efatura\Enums\Environment;

final readonly class NumberedDocument
{
    public function __construct(
        public DocumentData $document,
        public string $iud,
        public bool $allocated,
        public Environment $repository,
    ) {}

    /**
     * @return array<string, int|string|null>
     */
    public function context(): array
    {
        return [
            'documentNumber' => $this->document->header->documentNumber,
            'iud'            => $this->iud,
            ...SequenceScope::forDocument($this->document, $this->repository)->context(),
        ];
    }
}
