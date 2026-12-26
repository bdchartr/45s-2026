<?php

declare(strict_types=1);

namespace FortyFives\Tests\Infrastructure\Persistence;

use FortyFives\Application\Services\GameRuntimeService;
use FortyFives\Infrastructure\Persistence\Database;
use FortyFives\Infrastructure\Persistence\GameRepository;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Several players acting at the same moment, each in their own process.
 *
 * Needs a real MySQL/MariaDB (SQLite can't show these races), so it is skipped
 * unless FF_TEST_MYSQL_DSN names an EMPTY SCRATCH database, plus
 * FF_TEST_MYSQL_USER and FF_TEST_MYSQL_PASSWORD. Never point it at live data.
 */
final class ConcurrentActionsTest extends TestCase
{
    private const ROUNDS = 12;

    private PDO $pdo;
    private GameRepository $repo;

    protected function setUp(): void
    {
        $dsn = (string) getenv('FF_TEST_MYSQL_DSN');
        if ($dsn === '') {
            $this->markTestSkipped('Set FF_TEST_MYSQL_DSN to a scratch MySQL/MariaDB database to run this.');
        }
        $this->pdo = new PDO($dsn, (string) getenv('FF_TEST_MYSQL_USER'), (string) getenv('FF_TEST_MYSQL_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $sql = dirname(__DIR__, 3) . '/sql';
        foreach ([$sql . '/schema.sql', ...glob($sql . '/migrate_*.sql')] as $file) {
            $stmt = $this->pdo->query((string) file_get_contents($file));
            while ($stmt->nextRowset()) {
            }
            $stmt->closeCursor();
        }
        $this->repo = new GameRepository(new Database($this->pdo));
    }

    public function testDiscardsAtTheSameMomentAllCount(): void
    {
        for ($round = 1; $round <= self::ROUNDS; $round++) {
            $gameId = $this->repo->createGame(120, 'chartrand');
            for ($seat = 0; $seat < 4; $seat++) {
                $this->repo->addPlayerSeat($gameId, $seat, null, false);
            }
            $handId = (new GameRuntimeService($this->repo))->dealNewHand($gameId, 1, 0);
            $this->repo->setHandBid($handId, 1, 20, false);
            $this->repo->setHandTrump($handId, 'H');
            $this->repo->appendEvent($gameId, 'trump_declared', 1, ['trump_suit' => 'H']);
            $this->repo->setPhaseAndTurn($gameId, 'discard_phase', 1);

            $jobs = [];
            for ($seat = 0; $seat < 4; $seat++) {
                // Seat 1 won the bid and may not throw trump away, so it keeps everything.
                $cards = $seat === 1 ? [] : array_slice($this->repo->getSeatCards($handId, $seat), 0, 3);
                $jobs[] = ['op' => 'discard', 'game_id' => $gameId, 'seat' => $seat, 'cards' => $cards];
            }
            foreach ($this->runTogether($jobs) as $seat => $result) {
                $this->assertTrue($result['accepted'] ?? false, "round $round, seat $seat: " . json_encode($result));
            }

            // No card in two places: each player drew from what the last one left.
            $cards = $this->repo->getDeckRemaining($handId);
            for ($seat = 0; $seat < 4; $seat++) {
                $hand = $this->repo->getSeatCards($handId, $seat);
                $this->assertCount(5, $hand);
                $cards = array_merge($cards, $hand);
            }
            $this->assertSame($cards, array_values(array_unique($cards)), "round $round: a card was dealt twice");

            $this->assertSame(4, $this->repo->countEventsByType($gameId, 'discard_action'));
            $this->assertSame(1, $this->repo->countEventsByType($gameId, 'trick_play_started'));
            $this->assertSame('trick_play', $this->repo->findGameState($gameId)['current_phase']);
        }
    }

    public function testPlayersJoiningAtTheSameMomentAllGetASeat(): void
    {
        for ($round = 1; $round <= self::ROUNDS; $round++) {
            $gameId = $this->repo->createGame(120, 'chartrand');
            $this->repo->addPlayerSeat($gameId, 0, null, true);
            $jobs = [];
            for ($seat = 1; $seat < 4; $seat++) {
                $this->repo->addPlayerSeat($gameId, $seat, null, false, false);
                $userId = $this->repo->createUser(uniqid('p' . $seat, true), null, null);
                $jobs[] = ['op' => 'join', 'game_id' => $gameId, 'user_id' => $userId];
            }
            $results = $this->runTogether($jobs);
            $seats = array_column($results, 'seat');
            sort($seats);
            $this->assertSame([1, 2, 3], $seats, "round $round: " . json_encode($results));
            $this->assertSame(3, $this->repo->countEventsByType($gameId, 'player_joined'));
        }
    }

    /** Runs each job in its own process, all starting at the same moment. */
    private function runTogether(array $jobs): array
    {
        $autoload = dirname(__DIR__, 3) . '/vendor/autoload.php';
        $start = sprintf('%.6F', microtime(true) + 0.35);
        $procs = [];
        foreach ($jobs as $i => $job) {
            $procs[$i] = proc_open(
                [PHP_BINARY, __DIR__ . '/concurrent_worker.php', $autoload, $start, json_encode($job)],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes[$i]
            );
        }
        $results = [];
        foreach ($procs as $i => $proc) {
            $out = (string) stream_get_contents($pipes[$i][1]);
            $err = (string) stream_get_contents($pipes[$i][2]);
            proc_close($proc);
            $results[$i] = json_decode($out, true) ?? ['error' => trim($out . ' ' . $err)];
        }
        return $results;
    }
}
