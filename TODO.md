# TODO

## Next

- [ ] `reindex(collection)` — re-embed all entries after model change

## Done (0.4.0)

- [x] HNSW index creation in `ensureCollection()`
- [x] `recallAnnOnly()` — skip rerank for low-latency use cases
- [x] Batch `rememberMany()` — embed N texts in a single HTTP call
- [x] `minRerankScore` threshold to filter noise from recall results

## Done (0.3.0)

- [x] `MemoryTools` — four LLM tools for agent integration
- [x] `examples/agent.php` — agent demo with memory tools

## Done (0.2.0)

- [x] `listEntries()` — paginated listing with optional ID range
- [x] `forgetInCollection()` — collection-scoped soft delete
- [x] `getById()` — public entry lookup
- [x] `Entry::toArray()` / `RecallResult::toArray()` — DTO serialization
- [x] PHPUnit test suite with `StubLLM`

## Later

- [ ] Hybrid search (BM25 full-text + ANN) for names, codes, dates
- [ ] Async embed via NULL embedding + background worker
- [ ] Collection-level stats (entry count, avg distance, last updated)
- [ ] TTL / auto-expire entries
