<?php

declare(strict_types=1);

namespace Tivins\LlmMemory\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tivins\LlmLib\Embedding;
use Tivins\LlmLib\EmbeddingResponse;
use Tivins\LlmLib\RerankResponse;
use Tivins\LlmLib\RerankResult;
use Tivins\LlmLib\Tests\Support\StubLLM;
use Tivins\LlmLib\Usage;
use Tivins\LlmMemory\MemoryStore;
use Tivins\Pdow\Database;

final class MemoryStoreTest extends TestCase
{
    private const int EMBED_DIM = 4;

    private Database $db;
    private MemoryStore $memory;
    private string $collection;

    protected function setUp(): void
    {
        \Tivins\PhpCore\DotEnv::tryLoadFile(__DIR__ . '/../.env.default');
        \Tivins\PhpCore\DotEnv::tryLoadFile(__DIR__ . '/../.env', overwrite: true);

        $dbName = $_ENV['DB_NAME'] ?? 'memory_project';
        $dbUser = $_ENV['DB_USER'] ?? 'postgres';
        $dbPass = $_ENV['DB_PASS'] ?? '';

        try {
            $this->db = Database::connect(
                "pgsql:host=127.0.0.1;port=5432;dbname={$dbName}",
                $dbUser,
                $dbPass,
            );
            $this->db->query('SELECT 1');
        } catch (\Throwable) {
            self::markTestSkipped('PostgreSQL not available: ' . $dbName);
        }

        $this->collection = 'test:' . uniqid('', true);
        $embedder = new StubLLM();
        $this->memory = new MemoryStore($this->db, $embedder);
        $this->memory->migrate();
        $this->memory->ensureCollection($this->collection, 'stub', self::EMBED_DIM);
    }

    protected function tearDown(): void
    {
        if (isset($this->memory)) {
            $this->memory->forgetCollection($this->collection);
        }
    }

    #[Test]
    public function rememberStoresEntryAndGetByIdFindsIt(): void
    {
        $embedder = $this->embedderWith(['Marie is allergic to peanuts.']);
        $memory = new MemoryStore($this->db, $embedder);

        $entry = $memory->remember($this->collection, 'Marie is allergic to peanuts.', kind: 'fact');

        self::assertSame('Marie is allergic to peanuts.', $entry->content);
        self::assertSame('fact', $entry->kind);
        self::assertSame($this->collection, $entry->collectionId);

        $fetched = $memory->getById($entry->id);
        self::assertNotNull($fetched);
        self::assertSame($entry->id, $fetched->id);
        self::assertNull($memory->getById(999_999_999));
    }

    #[Test]
    public function listEntriesReturnsLatestEntriesInAscendingIdOrder(): void
    {
        $texts = ['first memory', 'second memory', 'third memory'];
        $embedder = $this->embedderWith($texts);
        $memory = new MemoryStore($this->db, $embedder);

        foreach ($texts as $text) {
            $memory->remember($this->collection, $text);
        }

        $entries = $memory->listEntries($this->collection, limit: 2);
        self::assertCount(2, $entries);
        self::assertSame('second memory', $entries[0]->content);
        self::assertSame('third memory', $entries[1]->content);
        self::assertLessThan($entries[1]->id, $entries[0]->id);
    }

    #[Test]
    public function listEntriesSupportsIdRange(): void
    {
        $texts = ['alpha', 'beta', 'gamma'];
        $embedder = $this->embedderWith($texts);
        $memory = new MemoryStore($this->db, $embedder);

        $ids = [];
        foreach ($texts as $text) {
            $ids[] = $memory->remember($this->collection, $text)->id;
        }

        $entries = $memory->listEntries($this->collection, idFrom: $ids[0], idTo: $ids[1]);
        self::assertCount(2, $entries);
        self::assertSame(['alpha', 'beta'], array_map(fn ($e) => $e->content, $entries));
    }

    #[Test]
    public function forgetInCollectionOnlyDeletesWithinCollection(): void
    {
        $otherCollection = $this->collection . ':other';
        $this->memory->ensureCollection($otherCollection, 'stub', self::EMBED_DIM);

        $embedder = $this->embedderWith(['shared fact', 'other fact']);
        $memory = new MemoryStore($this->db, $embedder);

        $entry = $memory->remember($this->collection, 'shared fact');
        $memory->remember($otherCollection, 'other fact');

        self::assertTrue($memory->forgetInCollection($this->collection, $entry->id));
        self::assertFalse($memory->forgetInCollection($this->collection, $entry->id));
        self::assertFalse($memory->forgetInCollection($this->collection, 999_999_999));
        self::assertSame(0, $memory->count($this->collection));
        self::assertSame(1, $memory->count($otherCollection));

        $memory->forgetCollection($otherCollection);
    }

    #[Test]
    public function recallReturnsAnnResultsWithoutReranker(): void
    {
        $embedder = $this->embedderWith(['Marie loves hiking.', 'Marie loves hiking.']);
        $memory = new MemoryStore($this->db, $embedder);

        $memory->remember($this->collection, 'Marie loves hiking.');
        $results = $memory->recall($this->collection, 'What does Marie enjoy?', topN: 1);

        self::assertCount(1, $results);
        self::assertSame('Marie loves hiking.', $results[0]->entry->content);
        self::assertArrayHasKey('relevance_distance', $results[0]->toArray());
    }

    #[Test]
    public function recallAppliesRerankerWhenProvided(): void
    {
        $embedder = new StubLLM();
        $embedder->enqueueEmbeddings($this->embeddingFor('fact A'));
        $embedder->enqueueEmbeddings($this->embeddingFor('fact B'));
        $embedder->enqueueEmbeddings($this->embeddingFor('fact B'));

        $reranker = new StubLLM();
        $reranker->enqueueRerank(new RerankResponse(
            model: 'stub-rerank',
            usage: new Usage(0, 0, 0),
            results: [new RerankResult(index: 0, relevanceScore: 0.95)],
        ));

        $memory = new MemoryStore($this->db, $embedder, $reranker);
        $memory->remember($this->collection, 'fact A');
        $memory->remember($this->collection, 'fact B');

        $results = $memory->recall($this->collection, 'fact B', topN: 1, annTopK: 2);
        self::assertCount(1, $results);
        self::assertSame('fact B', $results[0]->entry->content);
        self::assertSame(0.95, $results[0]->rerankScore);
    }

    #[Test]
    public function recallAnnOnlySkipsReranker(): void
    {
        $embedder = new StubLLM();
        $embedder->enqueueEmbeddings($this->embeddingFor('fact A'));
        $embedder->enqueueEmbeddings($this->embeddingFor('fact B'));
        $embedder->enqueueEmbeddings($this->embeddingFor('fact B'));

        $reranker = new StubLLM();
        $reranker->enqueueRerank(new RerankResponse(
            model: 'stub-rerank',
            usage: new Usage(0, 0, 0),
            results: [new RerankResult(index: 0, relevanceScore: 0.95)],
        ));

        $memory = new MemoryStore($this->db, $embedder, $reranker);
        $memory->remember($this->collection, 'fact A');
        $memory->remember($this->collection, 'fact B');

        $results = $memory->recallAnnOnly($this->collection, 'fact B', topN: 1);
        self::assertCount(1, $results);
        self::assertNull($results[0]->rerankScore);
    }

    #[Test]
    public function recallFiltersByMinRerankScore(): void
    {
        $embedder = new StubLLM();
        $embedder->enqueueEmbeddings($this->embeddingFor('fact A'));
        $embedder->enqueueEmbeddings($this->embeddingFor('fact B'));
        $embedder->enqueueEmbeddings($this->embeddingFor('fact B'));

        $reranker = new StubLLM();
        $reranker->enqueueRerank(new RerankResponse(
            model: 'stub-rerank',
            usage: new Usage(0, 0, 0),
            results: [
                new RerankResult(index: 0, relevanceScore: 0.95),
                new RerankResult(index: 1, relevanceScore: 0.20),
            ],
        ));

        $memory = new MemoryStore($this->db, $embedder, $reranker);
        $memory->remember($this->collection, 'fact A');
        $memory->remember($this->collection, 'fact B');

        $results = $memory->recall(
            $this->collection,
            'fact B',
            topN: 2,
            annTopK: 2,
            minRerankScore: 0.5,
        );

        self::assertCount(1, $results);
        self::assertSame(0.95, $results[0]->rerankScore);
    }

    #[Test]
    public function rememberManyEmbedsInOneCall(): void
    {
        $texts = ['alpha memory', 'beta memory', 'gamma memory'];
        $embedder = new StubLLM();
        $embedder->enqueueEmbeddings(new EmbeddingResponse(
            model: 'stub',
            usage: new Usage(0, 0, 0),
            embeddings: [
                new Embedding(0, $this->vectorFor($texts[0])),
                new Embedding(1, $this->vectorFor($texts[1])),
                new Embedding(2, $this->vectorFor($texts[2])),
            ],
        ));

        $memory = new MemoryStore($this->db, $embedder);
        $entries = $memory->rememberMany($this->collection, [
            ['content' => $texts[0], 'kind' => 'fact'],
            ['content' => $texts[1]],
            ['content' => $texts[2], 'metadata' => ['source' => 'batch']],
        ]);

        self::assertCount(3, $entries);
        self::assertSame($texts, array_map(fn ($entry) => $entry->content, $entries));
        self::assertSame('fact', $entries[0]->kind);
        self::assertSame(['source' => 'batch'], $entries[2]->metadata);
        self::assertSame(3, $memory->count($this->collection));
    }

    #[Test]
    public function ensureCollectionCreatesHnswIndex(): void
    {
        $collection = 'test:hnsw:' . uniqid('', true);
        $this->memory->ensureCollection($collection, 'stub', self::EMBED_DIM);

        $indexName = 'entries_hnsw_' . substr(hash('sha256', $collection), 0, 16);
        $row = $this->db->query(
            'SELECT indexname FROM pg_indexes
             WHERE schemaname = current_schema() AND indexname = :name',
            ['name' => $indexName],
        )->fetch();

        self::assertNotNull($row);
        self::assertSame($indexName, $row->indexname);

        $this->db->query('DROP INDEX IF EXISTS ' . $indexName);
    }

    /**
     * @param list<string> $texts
     */
    private function embedderWith(array $texts): StubLLM
    {
        $embedder = new StubLLM();
        foreach ($texts as $text) {
            $embedder->enqueueEmbeddings($this->embeddingFor($text));
        }

        return $embedder;
    }

    private function embeddingFor(string $text): EmbeddingResponse
    {
        return new EmbeddingResponse(
            model: 'stub',
            usage: new Usage(0, 0, 0),
            embeddings: [new Embedding(0, $this->vectorFor($text))],
        );
    }

    /**
     * @return list<float>
     */
    private function vectorFor(string $text): array
    {
        $hash = hash('sha256', $text);
        $vector = [];
        for ($i = 0; $i < self::EMBED_DIM; $i++) {
            $vector[] = (hexdec(substr($hash, $i * 2, 2)) / 255.0) - 0.5;
        }

        return $vector;
    }
}
