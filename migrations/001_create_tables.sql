CREATE EXTENSION IF NOT EXISTS vector;

CREATE TABLE IF NOT EXISTS collections (
    id              TEXT PRIMARY KEY,
    embedding_model TEXT NOT NULL,
    embedding_dim   INT NOT NULL,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS entries (
    id              BIGSERIAL PRIMARY KEY,
    collection_id   TEXT NOT NULL REFERENCES collections(id),
    content         TEXT NOT NULL,
    embedding       vector,
    kind            TEXT,
    metadata        JSONB NOT NULL DEFAULT '{}',
    content_hash    TEXT NOT NULL,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
    deleted_at      TIMESTAMPTZ,

    UNIQUE (collection_id, content_hash)
);

CREATE INDEX IF NOT EXISTS entries_collection_active_idx
    ON entries (collection_id)
    WHERE deleted_at IS NULL;
