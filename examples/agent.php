<?php

/**
 * Agent demo — one conversation turn with MemoryTools.
 *
 * Uses StubLLM for the chat model and memory embeddings so no llama.cpp
 * servers are required. PostgreSQL with pgvector is still needed.
 *
 * Usage: php examples/agent.php
 */

declare(strict_types=1);

use Tivins\LlmLib\Agent;
use Tivins\LlmLib\ChatCompletionOptions;
use Tivins\LlmLib\Conversation;
use Tivins\LlmLib\Embedding;
use Tivins\LlmLib\EmbeddingResponse;
use Tivins\LlmLib\Message;
use Tivins\LlmLib\Role;
use Tivins\LlmLib\Tests\Support\ResponseFactory;
use Tivins\LlmLib\Tests\Support\StubLLM;
use Tivins\LlmLib\ToolCall;
use Tivins\LlmLib\ToolRegistry;
use Tivins\LlmLib\Usage;
use Tivins\LlmMemory\MemoryStore;
use Tivins\LlmMemory\Tools\MemoryTools;
use Tivins\Pdow\Database;

require_once __DIR__ . '/../vendor/autoload.php';

\Tivins\PhpCore\DotEnv::tryLoadFile(__DIR__ . '/../.env.default');
\Tivins\PhpCore\DotEnv::tryLoadFile(__DIR__ . '/../.env', overwrite: true);

$db = Database::connect(
    "pgsql:host=127.0.0.1;port=5432;dbname={$_ENV['DB_NAME']}",
    $_ENV['DB_USER'],
    $_ENV['DB_PASS'],
);

$collection = 'demo:agent';
$embedder = new StubLLM();
$embedder->enqueueEmbeddings(embeddingFor('Marie is allergic to peanuts.'));
$embedder->enqueueEmbeddings(embeddingFor('Marie is allergic to peanuts.'));

$memory = new MemoryStore($db, $embedder);
$memory->migrate();
$memory->ensureCollection($collection, 'stub', 4);
$memory->forgetCollection($collection);

$memoryTools = new MemoryTools($memory, collection: $collection);
$tools = new ToolRegistry(...$memoryTools->all());

$chatLlm = new StubLLM();
$chatLlm->enqueue(
    ResponseFactory::assistantToolCalls([
        new ToolCall(
            'call_store_1',
            'memory_store',
            json_encode([
                'content' => 'Marie is allergic to peanuts.',
                'kind' => 'fact',
                'metadata' => ['source' => 'conversation'],
            ], JSON_THROW_ON_ERROR),
        ),
    ]),
    ResponseFactory::assistantText(
        'Got it — I stored that Marie is allergic to peanuts in long-term memory.',
    ),
);

$agent = new Agent($chatLlm, $tools, maxToolRounds: 2);

$conversation = new Conversation(
    messages: [
        new Message(
            Role::System,
            'You are a helpful assistant with long-term memory. '
            . 'When the user shares something worth remembering, call memory_store before answering.',
        ),
        new Message(
            Role::User,
            'Please remember that Marie is allergic to peanuts.',
        ),
    ],
);

$result = $agent->runTurn($conversation, new ChatCompletionOptions(temperature: 0.2));

if (!$result->success || $result->message === null) {
    fwrite(STDERR, 'Agent failed: ' . ($result->error ?? 'unknown error') . PHP_EOL);
    exit(1);
}

echo "Assistant answer:\n";
echo trim($result->message->content) . PHP_EOL;
echo "\nTool rounds: {$result->toolRounds}\n";
echo "Memories stored: {$memory->count($collection)}\n";

/**
 * @return list<float>
 */
function vectorFor(string $text, int $dim = 4): array
{
    $hash = hash('sha256', $text);
    $vector = [];
    for ($i = 0; $i < $dim; $i++) {
        $vector[] = (hexdec(substr($hash, $i * 2, 2)) / 255.0) - 0.5;
    }

    return $vector;
}

function embeddingFor(string $text): EmbeddingResponse
{
    return new EmbeddingResponse(
        model: 'stub',
        usage: new Usage(0, 0, 0),
        embeddings: [new Embedding(0, vectorFor($text))],
    );
}
