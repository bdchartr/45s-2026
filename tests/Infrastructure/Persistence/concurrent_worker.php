<?php

// One player's request, in its own process, for ConcurrentActionsTest.
// Args: autoload path, start time (epoch seconds), JSON {op, game_id, seat, cards|user_id}.
// The database comes from FF_TEST_MYSQL_DSN / _USER / _PASSWORD.
declare(strict_types=1);

require $argv[1];

use FortyFives\Application\Contracts\ActionCommand;
use FortyFives\Application\Services\GameRuntimeService;
use FortyFives\Infrastructure\Persistence\Database;
use FortyFives\Infrastructure\Persistence\GameRepository;

$job = json_decode($argv[3], true, 512, JSON_THROW_ON_ERROR);
$pdo = new PDO((string) getenv('FF_TEST_MYSQL_DSN'), (string) getenv('FF_TEST_MYSQL_USER'), (string) getenv('FF_TEST_MYSQL_PASSWORD'), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$repo = new GameRepository(new Database($pdo));

// Connected and loaded: everyone goes at the same moment.
while (microtime(true) < (float) $argv[2]) {
    usleep(50);
}
try {
    if ($job['op'] === 'join') {
        echo json_encode(['seat' => $repo->joinOpenSeat($job['game_id'], $job['user_id'])]);
    } else {
        $result = (new GameRuntimeService($repo))->handle(
            new ActionCommand($job['game_id'], $job['seat'], 'discard_cards', ['cards' => $job['cards']])
        );
        echo json_encode(['accepted' => $result->accepted, 'code' => $result->code]);
    }
} catch (Throwable $ex) {
    echo json_encode(['error' => $ex->getMessage()]);
}
