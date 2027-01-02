<?php
declare(strict_types=1);

namespace App\Studio\Infrastructure\Database;

/**
 * The studio's tables as first created. Every moment is in Unix seconds.
 */
final class StudioSchema
{
    public const CREATED = [
        <<<'SQL'
CREATE TABLE studio_account (
    did TEXT PRIMARY KEY,
    handle TEXT NOT NULL,
    barred INTEGER NOT NULL DEFAULT 0,
    used_at BIGINT NOT NULL,
    tiktok_open_id TEXT,
    tiktok_access TEXT,
    tiktok_refresh TEXT,
    tiktok_access_ends_at BIGINT,
    tiktok_connected_at BIGINT
)
SQL,
        'CREATE INDEX studio_account_open_id ON studio_account (tiktok_open_id)',
        <<<'SQL'
CREATE TABLE studio_session (
    token_hash TEXT PRIMARY KEY,
    did TEXT NOT NULL REFERENCES studio_account (did),
    ends_at BIGINT NOT NULL
)
SQL,
        <<<'SQL'
CREATE TABLE studio_render (
    id TEXT PRIMARY KEY,
    did TEXT NOT NULL REFERENCES studio_account (did),
    list TEXT NOT NULL,
    day TEXT NOT NULL,
    days INTEGER NOT NULL,
    cards TEXT NOT NULL,
    state TEXT NOT NULL,
    attempts INTEGER NOT NULL DEFAULT 0,
    video_token TEXT,
    created_at BIGINT NOT NULL,
    claimed_at BIGINT,
    claim_hash TEXT,
    ends_at BIGINT
)
SQL,
        "CREATE UNIQUE INDEX studio_render_one_pending ON studio_render (did) WHERE state IN ('queued', 'rendering')",
        'CREATE UNIQUE INDEX studio_render_video_token ON studio_render (video_token)',
        <<<'SQL'
CREATE TABLE studio_publication (
    id TEXT PRIMARY KEY,
    did TEXT NOT NULL REFERENCES studio_account (did),
    render_id TEXT NOT NULL,
    tiktok_open_id TEXT NOT NULL,
    choices TEXT NOT NULL,
    zone TEXT NOT NULL,
    immediate INTEGER NOT NULL,
    due_at BIGINT NOT NULL,
    state TEXT NOT NULL,
    reason TEXT,
    publish_id TEXT,
    post_id TEXT,
    created_at BIGINT NOT NULL,
    started_at BIGINT
)
SQL,
        "CREATE UNIQUE INDEX studio_publication_one_per_video ON studio_publication (render_id) WHERE state IN ('scheduled', 'sending', 'processing', 'published', 'uncertain')",
        'CREATE INDEX studio_publication_due ON studio_publication (state, due_at)',
    ];
}
