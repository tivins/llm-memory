<?php

/**
 * PoC — Memory store with embedding + rerank pipeline.
 *
 * Prerequisites:
 *   - PostgreSQL with pgvector extension
 *   - llama.cpp embedding server on port 8081 (e.g. bge-m3)
 *   - llama.cpp rerank server on port 8082 (e.g. Qwen3-Reranker)
 *
 * Usage: php examples/poc.php
 */

declare(strict_types=1);

use Tivins\LlmLib\LLM;
use Tivins\LlmMemory\MemoryStore;
use Tivins\Pdow\Database;

require_once __DIR__ . '/../vendor/autoload.php';

\Tivins\PhpCore\DotEnv::tryLoadFile(__DIR__ . '/../.env.default');
\Tivins\PhpCore\DotEnv::tryLoadFile(__DIR__ . '/../.env', overwrite: true);

$db = Database::connect(
    "pgsql:host=127.0.0.1;port=5432;dbname={$_ENV['DB_NAME']}",
    $_ENV['DB_USER'],
    $_ENV['DB_PASS'],
);

$embedder = new LLM(
    endpoint: 'http://127.0.0.1:8081',
    defaultModel: 'bge-m3-Q8_0.gguf',
    timeoutSeconds: 120,
);

$reranker = new LLM(
    endpoint: 'http://127.0.0.1:8082',
    defaultModel: 'Qwen3-Reranker-4B-Q4_K_M.gguf',
    timeoutSeconds: 120,
);

$memory = new MemoryStore($db, $embedder, $reranker);

// -- 1. Migrate tables --
echo "=== Migration ===\n";
$memory->migrate();
echo "Tables OK.\n\n";

// -- 2. Create collection --
$collectionId = 'poc:demo';
$memory->ensureCollection($collectionId, 'bge-m3-Q8_0.gguf', 1024);
echo "Collection '$collectionId' ready.\n\n";

// -- 3. Remember facts --
echo "=== Remember ===\n";
$facts = [
    ['content' => 'Marie est allergique aux arachides et aux noix de cajou.', 'kind' => 'fact'],
    ['content' => 'Le projet de jardinage a un budget de 500 euros.', 'kind' => 'fact'],
    ['content' => 'La réunion hebdomadaire est le mardi à 10h.', 'kind' => 'fact'],
    ['content' => 'Le serveur de production tourne sur Debian 12 avec 32 Go de RAM.', 'kind' => 'fact'],
    ['content' => 'Python 3.12 est utilisé pour le pipeline de données.', 'kind' => 'fact'],
    ['content' => 'Le chat du voisin s\'appelle Moustache et dort souvent dans le jardin.', 'kind' => 'note'],
    ['content' => 'La deadline du projet est fixée au 15 septembre 2026.', 'kind' => 'fact'],
    ['content' => 'Le mot de passe du Wi-Fi invité est "Bienvenue2026".', 'kind' => 'note'],
    ['content' => 'Les tests unitaires doivent couvrir au moins 80% du code.', 'kind' => 'fact'],
    ['content' => 'Le fournisseur de matériel de jardinage est Jardiland à Toulouse.', 'kind' => 'fact'],
];

foreach ($facts as $i => $fact) {
    $entry = $memory->remember($collectionId, $fact['content'], kind: $fact['kind']);
    echo "  [{$entry->id}] {$fact['content']}\n";
}

echo "\nTotal entries: {$memory->count($collectionId)}\n\n";

// -- 4. Recall --
echo "=== Recall ===\n";
$queries = [
    'Quels aliments sont dangereux pour Marie ?',
    'Combien coûte le projet de jardinage ?',
    'Quelle est la configuration du serveur ?',
    'Quand est la prochaine réunion ?',
];

foreach ($queries as $query) {
    echo "Q: $query\n";
    $results = $memory->recall($collectionId, $query, topN: 3);

    foreach ($results as $rank => $hit) {
        $score = $hit->rerankScore !== null
            ? sprintf('rerank=%.4f', $hit->rerankScore)
            : 'no-rerank';
        $dist = sprintf('ann=%.4f', $hit->annDistance);
        echo "  " . ($rank + 1) . ". [$score $dist] {$hit->entry->content}\n";
    }
    echo "\n";
}

// -- 5. Dedup test --
echo "=== Dedup test ===\n";
$before = $memory->count($collectionId);
$memory->remember($collectionId, 'Marie est allergique aux arachides et aux noix de cajou.', kind: 'fact');
$after = $memory->count($collectionId);
echo "Before: $before, After: $after (should be equal — dedup by content hash)\n\n";

echo "Done.\n";
