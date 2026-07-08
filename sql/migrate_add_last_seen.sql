-- Presence heartbeat: last time a seated player was seen polling the game.
-- Written on get_state / poll_events for the viewer's own seat (throttled).
-- Informational only — the game waits indefinitely for away players
-- (no auto-play, AI takeover, or forfeit timers; owner decision 2026-07-07).
ALTER TABLE game_players ADD COLUMN IF NOT EXISTS last_seen_at DATETIME NULL DEFAULT NULL;
