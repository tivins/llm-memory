<?php

declare(strict_types=1);

namespace Tivins\LlmMemory\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tivins\LlmMemory\Entry;
use Tivins\LlmMemory\RecallResult;

final class DtoTest extends TestCase
{
    #[Test]
    public function entryToArrayIncludesCoreFields(): void
    {
        $entry = new Entry(
            id: 42,
            collectionId: 'user:1',
            content: 'Marie is allergic to peanuts.',
            kind: 'fact',
            metadata: ['source' => 'conversation'],
            contentHash: 'abc123',
            createdAt: '2026-06-21 10:00:00+00',
            updatedAt: '2026-06-21 10:00:00+00',
        );

        self::assertSame([
            'id' => 42,
            'content' => 'Marie is allergic to peanuts.',
            'kind' => 'fact',
            'created_at' => '2026-06-21 10:00:00+00',
            'metadata' => ['source' => 'conversation'],
        ], $entry->toArray());
    }

    #[Test]
    public function recallResultToArrayIncludesDistanceAndOptionalRerankScore(): void
    {
        $entry = new Entry(
            id: 7,
            collectionId: 'user:1',
            content: 'Prefers tea over coffee.',
            kind: null,
            metadata: null,
            contentHash: 'def456',
            createdAt: '2026-06-21 11:00:00+00',
            updatedAt: '2026-06-21 11:00:00+00',
        );

        $withoutRerank = new RecallResult(entry: $entry, annDistance: 0.123456);
        self::assertSame([
            'id' => 7,
            'content' => 'Prefers tea over coffee.',
            'kind' => null,
            'created_at' => '2026-06-21 11:00:00+00',
            'metadata' => null,
            'relevance_distance' => 0.1235,
        ], $withoutRerank->toArray());

        $withRerank = new RecallResult(entry: $entry, annDistance: 0.5, rerankScore: 0.987654);
        self::assertSame([
            'id' => 7,
            'content' => 'Prefers tea over coffee.',
            'kind' => null,
            'created_at' => '2026-06-21 11:00:00+00',
            'metadata' => null,
            'relevance_distance' => 0.5,
            'rerank_score' => 0.9877,
        ], $withRerank->toArray());
    }
}
