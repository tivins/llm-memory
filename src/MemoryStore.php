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

        $this->ensureHnswIndex($id, $dim);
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
        return $this->rememberMany($collection, [
            ['content' => $content, 'kind' => $kind, 'metadata' => $metadata],
        ])[0];
    }

    /**
     * Store multiple fragments in one embedding HTTP call.
     *
     * @param list<array{content: string, kind?: string|null, metadata?: array<string, mixed>|null}> $items
     *
     * @return list<Entry>
     */
    public function rememberMany(string $collection, array $items): array
    {
        if ($items === []) {
            return [];
        }

        $prepared = [];
        foreach ($items as $index => $item) {
            $content = $item['content'] ?? '';
            if ($content === '') {
                throw new \InvalidArgumentException("Item at index $index has empty content");
            }

            $prepared[] = [
                'index' => $index,
                'content' => $content,
                'kind' => $item['kind'] ?? null,
                'metadata' => $item['metadata'] ?? null,
                'hash' => hash('sha256', self::normalizeContent($content)),
            ];
        }

        $hashes = array_values(array_unique(array_column($prepared, 'hash')));
        $existingByHash = $this->fetchActiveEntriesByHash($collection, $hashes);
        $preExistingHashes = array_keys($existingByHash);

        $uniqueNewHashes = [];
        foreach ($prepared as $item) {
            if (!isset($existingByHash[$item['hash']]) && !isset($uniqueNewHashes[$item['hash']])) {
                $uniqueNewHashes[$item['hash']] = $item['content'];
            }
        }

        if ($uniqueNewHashes !== []) {
            $response = $this->embedder->embeddings(
                array_values($uniqueNewHashes),
                new EmbeddingOptions(encodingFormat: 'float'),
            );
            $vectors = $response->vectors();
            if (count($vectors) !== count($uniqueNewHashes)) {
                throw new \RuntimeException('Embedding count does not match input count');
            }

            $hashKeys = array_keys($uniqueNewHashes);
            foreach ($hashKeys as $vectorIndex => $hash) {
                $content = $uniqueNewHashes[$hash];
                $kind = null;
                $metadata = null;
                foreach ($prepared as $item) {
                    if ($item['hash'] === $hash) {
                        $kind = $item['kind'];
                        $metadata = $item['metadata'];
                        break;
                    }
                }

                $row = $this->db->query(
                    'INSERT INTO entries (collection_id, content, embedding, kind, metadata, content_hash)
                     VALUES (:col, :content, :embed, :kind, :meta, :hash)
                     RETURNING id, collection_id, content, kind, metadata, content_hash,
                               created_at::text, updated_at::text, deleted_at::text',
                    [
                        'col'     => $collection,
                        'content' => $content,
                        'embed'   => self::vectorToPg($vectors[$vectorIndex]),
                        'kind'    => $kind,
                        'meta'    => json_encode($metadata ?? new \stdClass()),
                        'hash'    => $hash,
                    ],
                )->fetch();

                $existingByHash[$hash] = self::rowToEntry($row);
            }
        }

        $results = [];
        foreach ($prepared as $item) {
            $hash = $item['hash'];
            if (!isset($existingByHash[$hash])) {
                throw new \RuntimeException("Failed to resolve entry for hash $hash");
            }

            $entry = $existingByHash[$hash];
            if (in_array($hash, $preExistingHashes, true)) {
                $this->db->query(
                    'UPDATE entries
                     SET metadata = :meta, kind = COALESCE(:kind, kind), updated_at = now()
                     WHERE id = :id',
                    [
                        'meta' => json_encode($item['metadata'] ?? new \stdClass()),
                        'kind' => $item['kind'],
                        'id'   => $entry->id,
                    ],
                );
                $entry = $this->requireById($entry->id);
                $existingByHash[$hash] = $entry;
            }

            $results[$item['index']] = $entry;
        }

        ksort($results);

        return array_values($results);
    }

    /**
     * @return list<RecallResult>
     */
    public function recallAnnOnly(
        string $collection,
        string $query,
        int $topN = 5,
    ): array {
        return $this->annSearch($collection, $query, $topN);
    }

    /**
     * @return list<RecallResult>
     */
    public function recall(
        string $collection,
        string $query,
        int $topN = 5,
        int $annTopK = 50,
        ?float $minRerankScore = null,
    ): array {
        $results = $this->annSearch($collection, $query, $annTopK);

        if ($results === []) {
            return [];
        }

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

        if ($minRerankScore !== null) {
            $reranked = array_values(array_filter(
                $reranked,
                fn (RecallResult $result) => $result->rerankScore !== null
                    && $result->rerankScore >= $minRerankScore,
            ));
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

    /**
     * @return list<RecallResult>
     */
    private function annSearch(string $collection, string $query, int $topK): array
    {
        $response = $this->embedder->embeddings(
            [$query],
            new EmbeddingOptions(encodingFormat: 'float'),
        );
        $queryVector = $response->first()?->vector
            ?? throw new \RuntimeException('Embedding returned no vector for query');

        $pgVector = self::vectorToPg($queryVector);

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
                'topk'   => $topK,
            ],
        )->fetchAll();

        return array_map(
            fn (object $row) => new RecallResult(
                entry: self::rowToEntry($row),
                annDistance: (float) $row->distance,
            ),
            $rows,
        );
    }

    /**
     * @param list<string> $hashes
     *
     * @return array<string, Entry>
     */
    private function fetchActiveEntriesByHash(string $collection, array $hashes): array
    {
        if ($hashes === []) {
            return [];
        }

        $placeholders = [];
        $params = ['col' => $collection];
        foreach ($hashes as $index => $hash) {
            $key = 'hash' . $index;
            $placeholders[] = ':' . $key;
            $params[$key] = $hash;
        }

        $rows = $this->db->query(
            'SELECT id, collection_id, content, kind, metadata, content_hash,
                    created_at::text, updated_at::text, deleted_at::text
             FROM entries
             WHERE collection_id = :col AND deleted_at IS NULL
               AND content_hash IN (' . implode(', ', $placeholders) . ')',
            $params,
        )->fetchAll();

        $entries = [];
        foreach ($rows as $row) {
            $entries[$row->content_hash] = self::rowToEntry($row);
        }

        return $entries;
    }

    private function ensureHnswIndex(string $collectionId, int $dim): void
    {
        $indexName = 'entries_hnsw_' . substr(hash('sha256', $collectionId), 0, 16);

        $exists = $this->db->query(
            'SELECT 1 FROM pg_indexes WHERE schemaname = current_schema() AND indexname = :name',
            ['name' => $indexName],
        )->fetch();

        if ($exists !== null) {
            return;
        }

        $collectionLiteral = self::sqlLiteral($collectionId);
        $this->db->query(
            "CREATE INDEX {$indexName}
             ON entries USING hnsw ((embedding::vector({$dim})) vector_cosine_ops)
             WHERE collection_id = {$collectionLiteral} AND deleted_at IS NULL",
        );
    }

    /**
     * @param list<float> $vector
     */
    private static function vectorToPg(array $vector): string
    {
        return '[' . implode(',', $vector) . ']';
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

    private static function sqlLiteral(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }
}
