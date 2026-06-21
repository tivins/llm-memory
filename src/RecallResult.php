<?php

declare(strict_types=1);

namespace Tivins\LlmMemory;

class RecallResult
{
    public function __construct(
        public Entry $entry,
        public float $annDistance,
        public ?float $rerankScore = null,
    ) {
    }
}
