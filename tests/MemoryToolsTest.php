<?php

declare(strict_types=1);

namespace Tivins\LlmMemory\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tivins\LlmLib\Embedding;
use Tivins\LlmLib\EmbeddingResponse;
use Tivins\LlmLib\Tests\Support\StubLLM;
use Tivins\LlmLib\Usage;
use Tivins\LlmMemory\MemoryStore;
use Tivins\LlmMemory\Tools\MemoryTools;

final class MemoryToolsTest extends TestCase
{
    private const int EMBED_DIM = 4;

    private StubLLM $embedder;
    private MemoryStore $memory;
    private MemoryTools $tools;
    private string $collection;

    protected function setUp(): void
    {
        \Tivins\PhpCore\DotEnv::tryLoadFile(__DIR__ . '/../.env.default');
        \Tivins\PhpCore\DotEnv::tryLoadFile(__DIR__ . '/../.env', overwrite: true);

        $dbName = $_ENV['DB_NAME'] ?? 'memory_project';
        $dbUser = $_ENV['DB_USER'] ?? 'postgres';
        $dbPass = $_ENV['DB_PASS'] ?? '';

        try {
            $db = \Tivins\Pdow\Database::connect(
                "pgsql:host=127.0.0.1;port=5432;dbname={$dbName}",
                $dbUser,
                $dbPass,
            );
            $db->query('SELECT 1');
        } catch (\Throwable) {
            self::markTestSkipped('PostgreSQL not available: ' . $dbName);
        }

        $this->collection = 'tools:' . uniqid('', true);
        $this->embedder = new StubLLM();
        $this->memory = new MemoryStore($db, $this->embedder);
        $this->memory->migrate();
        $this->memory->ensureCollection($this->collection, 'stub', self::EMBED_DIM);
        $this->tools = new MemoryTools($this->memory, collection: $this->collection);
    }

    protected function tearDown(): void
    {
        $this->memory->forgetCollection($this->collection);
    }

    #[Test]
    public function rememberToolStoresContentAndMetadata(): void
    {
        $this->enqueueEmbedding('User prefers tea over coffee.');

        $response = json_decode(
            ($this->tools->rememberTool()->handler)(json_encode([
                'content' => 'User prefers tea over coffee.',
                'kind' => 'preference',
                'metadata' => ['source' => 'chat'],
            ])),
            true,
        );

        self::assertSame('stored', $response['status']);
        self::assertSame('User prefers tea over coffee.', $response['content']);
        self::assertSame(1, $this->memory->count($this->collection));

        $entry = $this->memory->getById($response['id']);
        self::assertNotNull($entry);
        self::assertSame(['source' => 'chat'], $entry->metadata);
    }

    #[Test]
    public function recallToolReturnsSerializedResults(): void
    {
        $this->enqueueEmbedding('Marie loves hiking.');
        $this->enqueueEmbedding('Marie loves hiking.');

        ($this->tools->rememberTool()->handler)(json_encode(['content' => 'Marie loves hiking.']));

        $response = json_decode(
            ($this->tools->recallTool()->handler)(json_encode(['query' => 'What does Marie enjoy?'])),
            true,
        );

        self::assertCount(1, $response['results']);
        self::assertSame('Marie loves hiking.', $response['results'][0]['content']);
        self::assertArrayHasKey('relevance_distance', $response['results'][0]);
    }

    #[Test]
    public function forgetToolUsesCollectionScope(): void
    {
        $otherCollection = $this->collection . ':other';
        $this->memory->ensureCollection($otherCollection, 'stub', self::EMBED_DIM);

        $this->enqueueEmbedding('temporary note');
        $this->enqueueEmbedding('other note');

        $stored = json_decode(
            ($this->tools->rememberTool()->handler)(json_encode(['content' => 'temporary note'])),
            true,
        );
        $this->memory->remember($otherCollection, 'other note');

        $forgotten = json_decode(
            ($this->tools->forgetTool()->handler)(json_encode(['id' => $stored['id']])),
            true,
        );
        self::assertSame('forgotten', $forgotten['status']);

        $wrongCollection = json_decode(
            ($this->tools->forgetTool()->handler)(json_encode(['id' => $stored['id']])),
            true,
        );
        self::assertArrayHasKey('error', $wrongCollection);

        $this->memory->forgetCollection($otherCollection);
    }

    #[Test]
    public function memoryCountToolReturnsActiveCount(): void
    {
        self::assertSame(
            ['count' => 0],
            json_decode(($this->tools->memoryCountTool()->handler)('{}'), true),
        );

        $this->enqueueEmbedding('one');
        ($this->tools->rememberTool()->handler)(json_encode(['content' => 'one']));

        self::assertSame(
            ['count' => 1],
            json_decode(($this->tools->memoryCountTool()->handler)('{}'), true),
        );
    }

    #[Test]
    public function allReturnsFourToolsWithCustomNames(): void
    {
        $custom = new MemoryTools(
            $this->memory,
            collection: $this->collection,
            defaultTopN: 3,
            rememberToolName: 'store_memory',
            recallToolName: 'find_memory',
            forgetToolName: 'delete_memory',
            countToolName: 'count_memory',
        );

        $tools = $custom->all();
        self::assertCount(4, $tools);
        self::assertSame('store_memory', $tools[0]->schema->name);
        self::assertSame('find_memory', $tools[1]->schema->name);
        self::assertSame('delete_memory', $tools[2]->schema->name);
        self::assertSame('count_memory', $tools[3]->schema->name);
    }

    private function enqueueEmbedding(string $text): void
    {
        $this->embedder->enqueueEmbeddings(new EmbeddingResponse(
            model: 'stub',
            usage: new Usage(0, 0, 0),
            embeddings: [new Embedding(0, $this->vectorFor($text))],
        ));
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
