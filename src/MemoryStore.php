<?php

declare(strict_types=1);

namespace Tivins\LlmMemory;

use Tivins\LlmLib\EmbeddingOptions;
use Tivins\LlmLib\LLM;
use Tivins\LlmLib\RerankOptions;
use Tivins\Pdow\Database;

class MemoryStore
{
    public function __construct(
        private readonly Database $db,
        private readonly LLM $embedder,
        private readonly ?LLM $reranker = null,
    ) {
    }

    public function ensureCollection(string $id, string $model, int $dim): void
    {
        $this->db->query(
            'INSERT INTO collections (id, embedding_model, embedding_dim)
             VALUES (:id, :model, :dim)
             ON CONFLICT (id) DO NOTHING',
            ['id' => $id, 'model' => $model, 'dim' => $dim],
        );
    }

    public function migrate(): void
    {
        $sql = file_get_contents(__DIR__ . '/../migrations/001_create_tables.sql');
        $statements = array_filter(
            array_map('trim', explode(';', $sql)),
            fn (string $s) => $s !== '',
        );
        foreach ($statements as $statement) {
            $this->db->query($statement);
        }
    }

    /**
     * @param array<string, mixed>|null $metadata
     */
    public function remember(
        string $collection,
        string $content,
        ?string $kind = null,
        ?array $metadata = null,
    ): Entry {
        $hash = hash('sha256', self::normalizeContent($content));

        $existing = $this->db->query(
            'SELECT id FROM entries
             WHERE collection_id = :col AND content_hash = :hash AND deleted_at IS NULL',
            ['col' => $collection, 'hash' => $hash],
        )->fetch();

        if ($existing !== null) {
            $this->db->query(
                'UPDATE entries SET metadata = :meta, updated_at = now() WHERE id = :id',
                ['meta' => json_encode($metadata ?? new \stdClass()), 'id' => $existing->id],
            );
            return $this->requireById((int) $existing->id);
        }

        $response = $this->embedder->embeddings(
            [$content],
            new EmbeddingOptions(encodingFormat: 'float'),
        );
        $vector = $response->first()?->vector
            ?? throw new \RuntimeException('Embedding returned no vector');

        $pgVector = '[' . implode(',', $vector) . ']';

        $row = $this->db->query(
            'INSERT INTO entries (collection_id, content, embedding, kind, metadata, content_hash)
             VALUES (:col, :content, :embed, :kind, :meta, :hash)
             RETURNING id, collection_id, content, kind, metadata, content_hash,
                       created_at::text, updated_at::text, deleted_at::text',
            [
                'col'     => $collection,
                'content' => $content,
                'embed'   => $pgVector,
                'kind'    => $kind,
                'meta'    => json_encode($metadata ?? new \stdClass()),
                'hash'    => $hash,
            ],
        )->fetch();

        return self::rowToEntry($row);
    }

    /**
     * @return list<RecallResult>
     */
    public function recall(
        string $collection,
        string $query,
        int $topN = 5,
        int $annTopK = 50,
    ): array {
        $response = $this->embedder->embeddings(
            [$query],
            new EmbeddingOptions(encodingFormat: 'float'),
        );
        $queryVector = $response->first()?->vector
            ?? throw new \RuntimeException('Embedding returned no vector for query');

        $pgVector = '[' . implode(',', $queryVector) . ']';

        $rows = $this->db->query(
            'SELECT id, collection_id, content, kind, metadata, content_hash,
                    created_at::text, updated_at::text, deleted_at::text,
                    embedding <=> :embed AS distance
             FROM entries
             WHERE collection_id = :col AND deleted_at IS NULL
             ORDER BY embedding <=> :embed2
             LIMIT :topk',
            [
                'col'    => $collection,
                'embed'  => $pgVector,
                'embed2' => $pgVector,
                'topk'   => $annTopK,
            ],
        )->fetchAll();

        if ($rows === []) {
            return [];
        }

        $results = array_map(
            fn (object $row) => new RecallResult(
                entry: self::rowToEntry($row),
                annDistance: (float) $row->distance,
            ),
            $rows,
        );

        if ($this->reranker === null) {
            return array_slice($results, 0, $topN);
        }

        $documents = array_map(fn (RecallResult $r) => $r->entry->content, $results);
        $rerankResponse = $this->reranker->rerank($query, $documents, new RerankOptions(topN: $topN));
        $ranked = $rerankResponse->rankedDocuments($documents);

        $reranked = [];
        foreach ($ranked as $item) {
            $original = $results[$item['index']];
            $reranked[] = new RecallResult(
                entry: $original->entry,
                annDistance: $original->annDistance,
                rerankScore: $item['relevanceScore'],
            );
        }

        return $reranked;
    }

    public function forget(int $id): void
    {
        $this->db->query(
            'UPDATE entries SET deleted_at = now() WHERE id = :id',
            ['id' => $id],
        );
    }

    public function forgetInCollection(string $collection, int $id): bool
    {
        return $this->db->query(
            'UPDATE entries SET deleted_at = now()
             WHERE id = :id AND collection_id = :col AND deleted_at IS NULL',
            ['id' => $id, 'col' => $collection],
        )->rowCount() > 0;
    }

    public function forgetCollection(string $collection): void
    {
        $this->db->query(
            'UPDATE entries SET deleted_at = now()
             WHERE collection_id = :col AND deleted_at IS NULL',
            ['col' => $collection],
        );
    }

    public function count(string $collection): int
    {
        return (int) $this->db->query(
            'SELECT count(*) FROM entries WHERE collection_id = :col AND deleted_at IS NULL',
            ['col' => $collection],
        )->fetchField();
    }

    /**
     * @return list<Entry>
     */
    public function listEntries(
        string $collection,
        int $limit = 10,
        int $offset = 0,
        ?int $idFrom = null,
        ?int $idTo = null,
    ): array {
        if ($idFrom !== null && $idTo !== null) {
            $rows = $this->db->query(
                'SELECT id, collection_id, content, kind, metadata, content_hash,
                        created_at::text, updated_at::text, deleted_at::text
                 FROM entries
                 WHERE collection_id = :col AND deleted_at IS NULL
                   AND id BETWEEN :from AND :to
                 ORDER BY id
                 LIMIT :limit OFFSET :offset',
                [
                    'col'    => $collection,
                    'from'   => $idFrom,
                    'to'     => $idTo,
                    'limit'  => $limit,
                    'offset' => $offset,
                ],
            )->fetchAll();
        } else {
            $rows = $this->db->query(
                'SELECT id, collection_id, content, kind, metadata, content_hash,
                        created_at::text, updated_at::text, deleted_at::text
                 FROM entries
                 WHERE collection_id = :col AND deleted_at IS NULL
                 ORDER BY id DESC
                 LIMIT :limit OFFSET :offset',
                ['col' => $collection, 'limit' => $limit, 'offset' => $offset],
            )->fetchAll();
            $rows = array_reverse($rows);
        }

        return array_map(self::rowToEntry(...), $rows);
    }

    public function getById(int $id): ?Entry
    {
        $row = $this->db->query(
            'SELECT id, collection_id, content, kind, metadata, content_hash,
                    created_at::text, updated_at::text, deleted_at::text
             FROM entries WHERE id = :id',
            ['id' => $id],
        )->fetch();

        return $row !== null ? self::rowToEntry($row) : null;
    }

    private function requireById(int $id): Entry
    {
        return $this->getById($id)
            ?? throw new \RuntimeException("Entry $id not found");
    }

    private static function rowToEntry(object $row): Entry
    {
        return new Entry(
            id: (int) $row->id,
            collectionId: $row->collection_id,
            content: $row->content,
            kind: $row->kind,
            metadata: json_decode($row->metadata, true),
            contentHash: $row->content_hash,
            createdAt: $row->created_at,
            updatedAt: $row->updated_at,
            deletedAt: $row->deleted_at,
        );
    }

    private static function normalizeContent(string $content): string
    {
        return trim(preg_replace('/\s+/', ' ', $content));
    }
}
