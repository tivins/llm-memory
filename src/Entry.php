<?php

declare(strict_types=1);

namespace Tivins\LlmMemory;

class Entry
{
    public function __construct(
        public int $id,
        public string $collectionId,
        public string $content,
        public ?string $kind,
        public ?array $metadata,
        public string $contentHash,
        public string $createdAt,
        public string $updatedAt,
        public ?string $deletedAt = null,
    ) {
    }
}
