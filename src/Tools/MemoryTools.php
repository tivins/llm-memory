<?php

declare(strict_types=1);

namespace Tivins\LlmMemory\Tools;

use Tivins\LlmLib\Tool;
use Tivins\LlmLib\ToolSchema;
use Tivins\LlmMemory\MemoryStore;

/**
 * Provides LLM-callable tools for storing and retrieving semantic memories.
 */
class MemoryTools
{
    public function __construct(
        private readonly MemoryStore $memory,
        private readonly string $collection,
        private readonly int $defaultTopN = 5,
        private readonly string $rememberToolName = 'memory_store',
        private readonly string $recallToolName = 'memory_search',
        private readonly string $forgetToolName = 'memory_forget',
        private readonly string $countToolName = 'memory_count',
        private readonly ?string $rememberDescription = null,
        private readonly ?string $recallDescription = null,
        private readonly ?string $forgetDescription = null,
        private readonly ?string $countDescription = null,
        private readonly ?float $minRerankScore = null,
    ) {
    }

    /**
     * @return list<Tool>
     */
    public function all(): array
    {
        return [
            $this->rememberTool(),
            $this->recallTool(),
            $this->forgetTool(),
            $this->memoryCountTool(),
        ];
    }

    public function rememberTool(): Tool
    {
        return new Tool(
            new ToolSchema(
                name: $this->rememberToolName,
                description: $this->rememberDescription ?? 'Store an important piece of information in long-term memory for future recall. '
                    . 'Use this when the user shares a fact, preference, or anything worth remembering across conversations.',
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'content' => [
                            'type' => 'string',
                            'description' => 'The information to memorize (a concise, self-contained statement).',
                        ],
                        'kind' => [
                            'type' => 'string',
                            'description' => 'Optional category (e.g. "preference", "fact", "event", "contact").',
                        ],
                        'metadata' => [
                            'type' => 'object',
                            'description' => 'Optional key-value metadata (source, session id, importance, etc.).',
                        ],
                    ],
                    'required' => ['content'],
                ],
            ),
            handler: function (string $arguments): string {
                $args = json_decode($arguments, true);
                if (!is_array($args)) {
                    return json_encode(['error' => 'Invalid arguments']);
                }

                $content = $args['content'] ?? '';
                $kind = $args['kind'] ?? null;
                $metadata = $args['metadata'] ?? null;

                if ($content === '') {
                    return json_encode(['error' => 'content is required']);
                }

                if ($metadata !== null && !is_array($metadata)) {
                    return json_encode(['error' => 'metadata must be an object']);
                }

                $entry = $this->memory->remember($this->collection, $content, $kind, $metadata);

                return json_encode([
                    'status' => 'stored',
                    'id' => $entry->id,
                    'content' => $entry->content,
                ]);
            },
        );
    }

    public function recallTool(): Tool
    {
        return new Tool(
            new ToolSchema(
                name: $this->recallToolName,
                description: $this->recallDescription ?? 'Search long-term memory for information related to a query. '
                    . 'Use this when you need to remember something the user told you before, '
                    . 'or when answering a question that may require previously stored knowledge.',
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'query' => [
                            'type' => 'string',
                            'description' => 'The search query describing what you are looking for.',
                        ],
                        'top_n' => [
                            'type' => 'integer',
                            'description' => "Number of results to return (default: {$this->defaultTopN}).",
                        ],
                    ],
                    'required' => ['query'],
                ],
            ),
            handler: function (string $arguments): string {
                $args = json_decode($arguments, true);
                if (!is_array($args)) {
                    return json_encode(['error' => 'Invalid arguments']);
                }

                $query = $args['query'] ?? '';
                $topN = $args['top_n'] ?? $this->defaultTopN;

                if ($query === '') {
                    return json_encode(['error' => 'query is required']);
                }

                $results = $this->memory->recall(
                    $this->collection,
                    $query,
                    (int) $topN,
                    minRerankScore: $this->minRerankScore,
                );

                if ($results === []) {
                    return json_encode(['results' => [], 'message' => 'No memories found.']);
                }

                return json_encode([
                    'results' => array_map(static fn ($result) => $result->toArray(), $results),
                ]);
            },
        );
    }

    public function forgetTool(): Tool
    {
        return new Tool(
            new ToolSchema(
                name: $this->forgetToolName,
                description: $this->forgetDescription ?? 'Delete a specific memory entry by its ID. '
                    . 'Use this when the user explicitly asks to forget something.',
                parameters: [
                    'type' => 'object',
                    'properties' => [
                        'id' => [
                            'type' => 'integer',
                            'description' => 'The ID of the memory entry to delete.',
                        ],
                    ],
                    'required' => ['id'],
                ],
            ),
            handler: function (string $arguments): string {
                $args = json_decode($arguments, true);
                if (!is_array($args)) {
                    return json_encode(['error' => 'Invalid arguments']);
                }

                $id = $args['id'] ?? null;

                if ($id === null) {
                    return json_encode(['error' => 'id is required']);
                }

                if (!$this->memory->forgetInCollection($this->collection, (int) $id)) {
                    return json_encode(['error' => 'Memory not found in this collection', 'id' => $id]);
                }

                return json_encode(['status' => 'forgotten', 'id' => $id]);
            },
        );
    }

    public function memoryCountTool(): Tool
    {
        return new Tool(
            new ToolSchema(
                name: $this->countToolName,
                description: $this->countDescription ?? 'Return the total number of memories stored in the collection.',
                parameters: [
                    'type' => 'object',
                    'properties' => new \stdClass(),
                ],
            ),
            handler: function (string $arguments): string {
                $count = $this->memory->count($this->collection);

                return json_encode(['count' => $count]);
            },
        );
    }
}
