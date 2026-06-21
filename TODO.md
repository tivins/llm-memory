# TODO

## Next

- [ ] HNSW index creation (requires known dimension; currently deferred until first `ensureCollection` call)
- [ ] `reindex(collection)` — re-embed all entries after model change
- [ ] `recallAnnOnly()` — skip rerank for low-latency use cases
- [ ] Batch `remember()` — embed N texts in a single HTTP call
- [ ] `minRerankScore` threshold to filter noise from recall results

## Later

- [ ] Hybrid search (BM25 full-text + ANN) for names, codes, dates
- [ ] Async embed via NULL embedding + background worker
- [ ] Collection-level stats (entry count, avg distance, last updated)
- [ ] TTL / auto-expire entries
- [ ] PHPUnit test suite with `StubLLM`
