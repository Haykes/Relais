CREATE TABLE IF NOT EXISTS batches (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    request_key varchar(68) UNIQUE NOT NULL,
    fingerprint text NOT NULL,
    filename varchar(220) NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS deliveries (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    batch bigint NOT NULL REFERENCES batches(id),
    sku varchar(64) NOT NULL,
    product jsonb NOT NULL,
    state varchar(16) NOT NULL DEFAULT 'queued' CHECK (state IN ('queued','sent','done','failed','obsolete')),
    attempts int NOT NULL DEFAULT 0,
    ready_at timestamptz NOT NULL DEFAULT now(),
    published_at timestamptz,
    processed_at timestamptz,
    fault text,
    kafka_offset bigint,
    UNIQUE (batch,sku)
);
CREATE INDEX IF NOT EXISTS publication_queue ON deliveries (state,ready_at,id);
CREATE INDEX IF NOT EXISTS latest_by_sku ON deliveries (sku,id DESC);
CREATE TABLE IF NOT EXISTS heartbeats (
    service text PRIMARY KEY, seen_at timestamptz NOT NULL
);

-- Keep rejected records after Kafka retention expires. Both key and value may be null or contain
-- bytes that are invalid UTF-8.
CREATE TABLE IF NOT EXISTS kafka_quarantine (
    topic text NOT NULL,
    partition_id integer NOT NULL,
    kafka_offset bigint NOT NULL,
    record_key bytea,
    payload bytea,
    reason text NOT NULL,
    received_at timestamptz NOT NULL DEFAULT statement_timestamp(),
    last_seen_at timestamptz NOT NULL DEFAULT statement_timestamp(),
    PRIMARY KEY (topic, partition_id, kafka_offset)
);
CREATE INDEX IF NOT EXISTS latest_rejections ON kafka_quarantine (last_seen_at DESC);
