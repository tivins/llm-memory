# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.4.0] - 2026-06-21

### Added

- HNSW index per collection in `ensureCollection()` (partial index, cosine distance).
- `MemoryStore::recallAnnOnly()` — ANN search without reranking.
- Optional `minRerankScore` on `recall()` to filter low-confidence rerank hits.
- `MemoryStore::rememberMany()` — batch store with a single embedding HTTP call.
- Optional `minRerankScore` on `MemoryTools` (applied to `memory_search`).

## [0.3.0] - 2026-06-21

### Added

- `Tivins\LlmMemory\Tools\MemoryTools` — four LLM tools (`memory_store`, `memory_search`, `memory_forget`, `memory_count`) wired to `MemoryStore`.
- Optional `metadata` parameter on `memory_store`.
- Configurable tool names, default `top_n`, and descriptions.
- `examples/agent.php` — one agent turn storing a memory via tools (StubLLM + PostgreSQL).

## [0.2.0] - 2026-06-21

### Added

- `MemoryStore::listEntries()` — paginated listing with optional ID range filter.
- `MemoryStore::forgetInCollection()` — soft-delete scoped to a collection (returns `bool`).
- `MemoryStore::getById()` — public lookup by entry ID.
- `Entry::toArray()` and `RecallResult::toArray()` — JSON-friendly DTO serialization.
- PHPUnit test suite with `StubLLM` (no llama.cpp required for unit/integration tests).

## [0.1.1] - 2026-06-21

### Added

- `README.md` — short English documentation with quick start and API reference.

## [0.1.0] - 2026-06-21

### Added

- `MemoryStore` — core class: `remember()`, `recall()`, `forget()`, `forgetCollection()`, `count()`, `ensureCollection()`, `migrate()`.
- `Entry` — data class for stored memory entries.
- `RecallResult` — result container with ANN distance and optional rerank score.
- SQL migration (`migrations/001_create_tables.sql`) — `collections` and `entries` tables with pgvector index.
- Pipeline: embedding (bge-m3, port 8081) → pgvector ANN → cross-encoder rerank (Qwen3-Reranker, port 8082).
- Content deduplication via SHA-256 hash per collection.
- `examples/poc.php` — end-to-end demo: 10 facts, 4 queries, dedup test.
- Design documents: `memory.md`, `memory_2.md`, `memory_3.md`.
