<?php

declare(strict_types=1);

namespace FortyFives\Tests\Infrastructure\Persistence;

use FortyFives\Infrastructure\Persistence\Database;
use FortyFives\Infrastructure\Persistence\GameRepository;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Presence heartbeat + AI advisory-lock helpers.
 *
 * Uses an in-memory SQLite database, which has no session-level advisory locks;
 * the lock helpers must therefore degrade gracefully (acquire → true, release →
 * no-op) so gameplay is never blocked on non-MySQL backends.
 */
final class GameRepositoryPresenceTest extends TestCase
{
    private PDO $pdo;
    private GameRepository $repo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        $this->pdo->exec('
            CREATE TABLE users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                username TEXT NOT NULL,
                nickname TEXT NULL,
                avatar_code TEXT NULL
            )
        ');
        $this->pdo->exec('
            CREATE TABLE game_players (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                game_id INTEGER NOT NULL,
                seat INTEGER NOT NULL,
                user_id INTEGER NULL,
                is_ai INTEGER NOT NULL DEFAULT 0,
                team INTEGER NOT NULL DEFAULT 0,
                connected INTEGER NOT NULL DEFAULT 1,
                display_name TEXT NULL,
                last_seen_at TEXT NULL
            )
        ');
        $this->pdo->exec('
            CREATE TABLE game_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                game_id INTEGER NOT NULL,
                seq_no INTEGER NOT NULL,
                event_type TEXT NOT NULL DEFAULT "x",
                actor_seat INTEGER NULL,
                payload_json TEXT NOT NULL DEFAULT "{}",
                created_at TEXT NULL
            )
        ');

        $this->repo = new GameRepository(new Database($this->pdo));
    }

    // ── AI advisory lock: degrades to acquired on non-MySQL ──────────────────

    public function testAcquireAiLockReturnsTrueOnNonMysqlBackend(): void
    {
        $this->assertTrue(
            $this->repo->acquireAiLock(42),
            'On SQLite there are no advisory locks; acquire must degrade to acquired.'
        );
    }

    public function testReleaseAiLockIsNoOpOnNonMysqlBackend(): void
    {
        // Must not throw regardless of prior acquire state.
        $this->repo->releaseAiLock(42);
        $this->addToAssertionCount(1);
    }

    // ── Presence heartbeat ───────────────────────────────────────────────────

    public function testTouchLastSeenStampsSeat(): void
    {
        $this->pdo->exec('INSERT INTO game_players (game_id, seat, user_id) VALUES (1, 0, 7)');

        $before = $this->pdo->query('SELECT last_seen_at FROM game_players WHERE game_id = 1 AND seat = 0')->fetch();
        $this->assertNull($before['last_seen_at']);

        $this->repo->touchLastSeen(1, 0);

        $after = $this->pdo->query('SELECT last_seen_at FROM game_players WHERE game_id = 1 AND seat = 0')->fetch();
        $this->assertNotNull($after['last_seen_at'], 'touchLastSeen must stamp last_seen_at when previously NULL');
    }

    public function testTouchLastSeenIsThrottledWhenRecent(): void
    {
        $this->pdo->exec('INSERT INTO game_players (game_id, seat, user_id) VALUES (1, 0, 7)');

        // Seed a very recent timestamp; the throttle (>5s stale) must skip the write.
        $this->pdo->exec("UPDATE game_players SET last_seen_at = datetime('now') WHERE game_id = 1 AND seat = 0");
        $recent = $this->pdo->query('SELECT last_seen_at FROM game_players WHERE game_id = 1 AND seat = 0')->fetch();

        $this->repo->touchLastSeen(1, 0);

        $after = $this->pdo->query('SELECT last_seen_at FROM game_players WHERE game_id = 1 AND seat = 0')->fetch();
        $this->assertSame(
            $recent['last_seen_at'],
            $after['last_seen_at'],
            'touchLastSeen must not rewrite a timestamp newer than the 5s throttle.'
        );
    }

    public function testTouchLastSeenRewritesWhenStale(): void
    {
        $this->pdo->exec('INSERT INTO game_players (game_id, seat, user_id) VALUES (1, 0, 7)');
        $this->pdo->exec("UPDATE game_players SET last_seen_at = datetime('now', '-1 hour') WHERE game_id = 1 AND seat = 0");
        $stale = $this->pdo->query('SELECT last_seen_at FROM game_players WHERE game_id = 1 AND seat = 0')->fetch();

        $this->repo->touchLastSeen(1, 0);

        $after = $this->pdo->query('SELECT last_seen_at FROM game_players WHERE game_id = 1 AND seat = 0')->fetch();
        $this->assertNotSame(
            $stale['last_seen_at'],
            $after['last_seen_at'],
            'touchLastSeen must refresh a stale (>5s) timestamp.'
        );
    }

    // ── Event cursor ─────────────────────────────────────────────────────────

    public function testMaxEventSeqReturnsZeroWhenNoEvents(): void
    {
        $this->assertSame(0, $this->repo->maxEventSeq(1));
    }

    public function testMaxEventSeqReturnsHighestSeq(): void
    {
        $this->pdo->exec('INSERT INTO game_events (game_id, seq_no) VALUES (1, 3), (1, 7), (1, 5)');
        $this->assertSame(7, $this->repo->maxEventSeq(1));
    }

    // ── listPlayers exposes presence data additively ─────────────────────────

    public function testListPlayersExposesSecondsSinceSeen(): void
    {
        $this->pdo->exec('INSERT INTO users (id, username) VALUES (7, "dad")');
        $this->pdo->exec('INSERT INTO game_players (game_id, seat, user_id) VALUES (1, 0, 7)');
        $this->pdo->exec("UPDATE game_players SET last_seen_at = datetime('now', '-40 seconds') WHERE game_id = 1 AND seat = 0");

        $players = $this->repo->listPlayers(1);
        $this->assertCount(1, $players);
        $this->assertArrayHasKey('last_seen_at', $players[0], 'listPlayers must additively expose last_seen_at');
        $this->assertArrayHasKey('seconds_since_seen', $players[0]);
        $this->assertGreaterThanOrEqual(30, (int) $players[0]['seconds_since_seen']);
    }
}
