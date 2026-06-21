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

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $item = $this->entry->toArray();
        $item['relevance_distance'] = round($this->annDistance, 4);

        if ($this->rerankScore !== null) {
            $item['rerank_score'] = round($this->rerankScore, 4);
        }

        return $item;
    }
}
