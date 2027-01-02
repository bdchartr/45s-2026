<?php

declare(strict_types=1);

namespace FortyFives\Infrastructure\Persistence;

class GameRepository
{
    /** Cached feature-detection of the game_players.last_seen_at column. */
    private ?bool $hasLastSeenColumn = null;

    public function __construct(private readonly Database $db)
    {
    }

    public function createGame(int $targetScore, string $ruleset, ?int $createdByUserId = null, int $playerCount = 4): int
    {
        $sql = 'INSERT INTO games (status, target_score, ruleset, player_count, dealer_seat, current_phase, current_turn_seat, hand_number, created_by_user_id)
                VALUES (:status, :target_score, :ruleset, :player_count, :dealer_seat, :current_phase, :current_turn_seat, :hand_number, :created_by_user_id)';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'status' => 'active',
            'target_score' => $targetScore,
            'ruleset' => $ruleset,
            'player_count' => $playerCount,
            'dealer_seat' => 0,
            'current_phase' => 'bidding',
            'current_turn_seat' => 1, // dealNewHand will set this correctly; 1 = left of dealer (seat 0)
            'hand_number' => 1,
            'created_by_user_id' => $createdByUserId,
        ]);

        return (int) $this->db->pdo()->lastInsertId();
    }

    public function userExists(int $userId): bool
    {
        $sql = 'SELECT 1 FROM users WHERE id = :id LIMIT 1';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute(['id' => $userId]);

        return (bool) $stmt->fetchColumn();
    }

    public function userRole(int $userId): ?string
    {
        $sql = 'SELECT role FROM users WHERE id = :id LIMIT 1';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute(['id' => $userId]);
        $role = $stmt->fetchColumn();

        return is_string($role) ? $role : null;
    }

    public function userIsOwnerOrAdmin(int $userId): bool
    {
        $role = $this->userRole($userId);
        return $role === 'owner' || $role === 'admin';
    }

    public function userInGame(int $userId, int $gameId): bool
    {
        $sql = 'SELECT 1
                FROM game_players
                WHERE game_id = :game_id AND user_id = :user_id
                LIMIT 1';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'game_id' => $gameId,
            'user_id' => $userId,
        ]);

        return (bool) $stmt->fetchColumn();
    }

    public function createUser(
        string $username,
        ?string $email,
        ?string $passwordHash,
        string $role = 'player',
        string $authProvider = 'local',
        ?string $externalSub = null
    ): int {
        $sql = 'INSERT INTO users (username, email, password_hash, role, auth_provider, external_sub)
                VALUES (:username, :email, :password_hash, :role, :auth_provider, :external_sub)';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'username' => $username,
            'email' => $email,
            'password_hash' => $passwordHash,
            'role' => $role,
            'auth_provider' => $authProvider,
            'external_sub' => $externalSub,
        ]);

        return (int) $this->db->pdo()->lastInsertId();
    }

    public function findUserById(int $userId): ?array
    {
        $sql = 'SELECT id, username, nickname, email, password_hash, role, auth_provider, external_sub, google_sub, avatar_code, created_at, updated_at
                FROM users
                WHERE id = :id
                LIMIT 1';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute(['id' => $userId]);
        $row = $stmt->fetch();

        return $row ?: null;
    }

    public function createSocialUser(
        string $username,
        ?string $email,
        string $authProvider,
        string $externalSub,
        ?string $nickname = null,
        string $role = 'player'
    ): int {
        $sql = 'INSERT INTO users (username, email, password_hash, role, auth_provider, external_sub, nickname)
                VALUES (:username, :email, NULL, :role, :auth_provider, :external_sub, :nickname)';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'username'     => $username,
            'email'        => $email,
            'role'         => $role,
            'auth_provider' => $authProvider,
            'external_sub' => $externalSub,
            'nickname'     => $nickname,
        ]);

        return (int) $this->db->pdo()->lastInsertId();
    }

    public function findUserByUsername(string $username): ?array
    {
        $sql = 'SELECT id, username, COALESCE(nickname, username) AS display_name,
                       email, password_hash, role, auth_provider, external_sub, google_sub, created_at, updated_at
                FROM users
                WHERE username = :username
                LIMIT 1';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute(['username' => $username]);
        $row = $stmt->fetch();

        return $row ?: null;
    }

    public function findUserByProviderSub(string $authProvider, string $externalSub): ?array
    {
        $sql = 'SELECT id, username, email, password_hash, role, auth_provider, external_sub, google_sub, created_at, updated_at
                FROM users
                WHERE auth_provider = :auth_provider AND external_sub = :external_sub
                LIMIT 1';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'auth_provider' => $authProvider,
            'external_sub' => $externalSub,
        ]);
        $row = $stmt->fetch();

        return $row ?: null;
    }

    public function createGoogleUser(string $username, ?string $email, string $googleSub, string $role = 'player'): int
    {
        $sql = 'INSERT INTO users (username, email, password_hash, google_sub, role, auth_provider, external_sub)
                VALUES (:username, :email, NULL, :google_sub, :role, :auth_provider, :external_sub)';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'username' => $username,
            'email' => $email,
            'google_sub' => $googleSub,
            'role' => $role,
            'auth_provider' => 'google',
            'external_sub' => $googleSub,
        ]);

        return (int) $this->db->pdo()->lastInsertId();
    }

    public function updateUserRole(int $userId, string $role): bool
    {
        $sql = 'UPDATE users SET role = :role WHERE id = :id';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'role' => $role,
            'id' => $userId,
        ]);

        return $stmt->rowCount() === 1;
    }

    public function updateAvatar(int $userId, string $avatarCode): void
    {
        $stmt = $this->db->pdo()->prepare('UPDATE users SET avatar_code = :code WHERE id = :id');
        $stmt->execute(['code' => $avatarCode, 'id' => $userId]);
    }

    public function updateNickname(int $userId, ?string $nickname): void
    {
        $stmt = $this->db->pdo()->prepare('UPDATE users SET nickname = :nick WHERE id = :id');
        $stmt->execute(['nick' => $nickname === '' ? null : $nickname, 'id' => $userId]);
    }

    public function updatePassword(int $userId, string $passwordHash): void
    {
        $stmt = $this->db->pdo()->prepare('UPDATE users SET password_hash = :hash WHERE id = :id');
        $stmt->execute(['hash' => $passwordHash, 'id' => $userId]);
    }

    public function updateEmail(int $userId, string $email): void
    {
        $stmt = $this->db->pdo()->prepare('UPDATE users SET email = :email WHERE id = :id');
        $stmt->execute(['email' => $email, 'id' => $userId]);
    }

    /**
     * Compute full stats for a user: wins, partners, opponents, monthly win %.
     */
    public function statsForUser(int $userId, bool $includeAi = false): array
    {
        $pdo = $this->db->pdo();

        // 1. Total game counts
        $stmt = $pdo->prepare(
            'SELECT
                COUNT(DISTINCT gp.game_id) AS total,
                SUM(CASE WHEN g.status = "active"   THEN 1 ELSE 0 END) AS active_count,
                SUM(CASE WHEN g.status = "finished" THEN 1 ELSE 0 END) AS finished_count
             FROM game_players gp
             JOIN games g ON g.id = gp.game_id
             WHERE gp.user_id = :uid AND gp.is_ai = 0 AND g.archived_at IS NULL'
        );
        $stmt->execute(['uid' => $userId]);
        $counts = $stmt->fetch() ?: [];

        // 2. Finished game outcomes (team + final scores + date)
        $stmt = $pdo->prepare(
            'SELECT g.id, gp.team AS user_team, g.target_score,
                    SUBSTR(COALESCE(g.updated_at, ""), 1, 7) AS ym,
                    s.team0_total, s.team1_total
             FROM game_players gp
             JOIN games g ON g.id = gp.game_id
                          AND g.status = "finished"
                          AND g.archived_at IS NULL
             LEFT JOIN scores s ON s.game_id = g.id
                               AND s.hand_id = (SELECT MAX(hand_id) FROM scores WHERE game_id = g.id)
             WHERE gp.user_id = :uid AND gp.is_ai = 0
             ORDER BY g.updated_at ASC'
        );
        $stmt->execute(['uid' => $userId]);
        $finishedGames = $stmt->fetchAll();

        // Determine win per game
        $wonGame = [];
        foreach ($finishedGames as $g) {
            $team   = (int) ($g['user_team'] ?? 0);
            $target = (int) ($g['target_score'] ?? 120);
            $t0     = (int) ($g['team0_total'] ?? 0);
            $t1     = (int) ($g['team1_total'] ?? 0);
            $wonGame[(int) $g['id']] = ($team === 0) ? ($t0 >= $target || $t0 > $t1) : ($t1 >= $target || $t1 > $t0);
        }
        $totalWins = array_sum($wonGame);
        $finCount  = count($finishedGames);
        $winPct    = $finCount > 0 ? round($totalWins / $finCount * 100, 1) : 0.0;

        // 3. Co-players in finished games (humans always; AI when $includeAi)
        $aiFilter = $includeAi
            ? '(gp_co.user_id IS NOT NULL OR gp_co.is_ai = 1)'
            : '(gp_co.is_ai = 0 AND gp_co.user_id IS NOT NULL)';
        $stmt = $pdo->prepare(
            "SELECT gp_me.game_id, gp_me.team AS my_team,
                    gp_co.user_id AS co_uid, gp_co.team AS co_team, gp_co.is_ai AS co_is_ai,
                    COALESCE(gp_co.display_name, u.nickname, u.username) AS co_username,
                    g.updated_at AS game_date
             FROM game_players gp_me
             JOIN game_players gp_co ON gp_co.game_id = gp_me.game_id
                                    AND (gp_co.user_id != :uid OR gp_co.user_id IS NULL)
                                    AND {$aiFilter}
             LEFT JOIN users u ON u.id = gp_co.user_id
             JOIN games g ON g.id = gp_me.game_id
                         AND g.status = 'finished'
                         AND g.archived_at IS NULL
             WHERE gp_me.user_id = :uid AND gp_me.is_ai = 0"
        );
        $stmt->execute(['uid' => $userId]);
        $coplayers = $stmt->fetchAll();

        $partnerMap  = [];
        $opponentMap = [];
        foreach ($coplayers as $co) {
            $gid     = (int) $co['game_id'];
            $won     = $wonGame[$gid] ?? false;
            $coIsAi  = (bool) ($co['co_is_ai'] ?? false);
            $gameDate = (string) ($co['game_date'] ?? '');
            // Key: numeric user_id for humans, "ai:name" for bots
            $key = $coIsAi ? ('ai:' . ($co['co_username'] ?? '')) : (int) $co['co_uid'];
            $uid = $coIsAi ? null : (int) $co['co_uid'];
            if ((int) $co['co_team'] === (int) $co['my_team']) {
                if (!isset($partnerMap[$key])) {
                    $partnerMap[$key] = ['user_id' => $uid, 'username' => $co['co_username'], 'games' => 0, 'wins' => 0, 'last_played' => null];
                }
                $partnerMap[$key]['games']++;
                if ($won) { $partnerMap[$key]['wins']++; }
                if ($gameDate > ($partnerMap[$key]['last_played'] ?? '')) { $partnerMap[$key]['last_played'] = $gameDate; }
            } else {
                if (!isset($opponentMap[$key])) {
                    $opponentMap[$key] = ['user_id' => $uid, 'username' => $co['co_username'], 'games' => 0, 'wins' => 0, 'last_played' => null];
                }
                $opponentMap[$key]['games']++;
                if ($won) { $opponentMap[$key]['wins']++; }
                if ($gameDate > ($opponentMap[$key]['last_played'] ?? '')) { $opponentMap[$key]['last_played'] = $gameDate; }
            }
        }

        $makeList = static function (array $map): array {
            $list = array_values($map);
            foreach ($list as &$r) {
                $r['win_pct']     = $r['games'] > 0 ? round($r['wins'] / $r['games'] * 100, 1) : 0.0;
                $r['last_played'] = $r['last_played'] ? substr($r['last_played'], 0, 10) : null;
            }
            usort($list, static fn($a, $b) => $b['games'] - $a['games']);
            return array_slice($list, 0, 8);
        };

        // 4. Monthly win % (chronological, last 18 months) + yearly rollup
        $monthly = [];
        $yearly  = [];
        foreach ($finishedGames as $g) {
            $ym   = (string) ($g['ym'] ?? '');
            $year = substr($ym, 0, 4);
            $won  = $wonGame[(int) $g['id']] ?? false;
            if ($ym !== '') {
                if (!isset($monthly[$ym])) {
                    $monthly[$ym] = ['month' => $ym, 'games' => 0, 'wins' => 0, 'win_pct' => 0.0];
                }
                $monthly[$ym]['games']++;
                if ($won) { $monthly[$ym]['wins']++; }
            }
            if ($year !== '') {
                if (!isset($yearly[$year])) {
                    $yearly[$year] = ['year' => $year, 'games' => 0, 'wins' => 0, 'win_pct' => 0.0];
                }
                $yearly[$year]['games']++;
                if ($won) { $yearly[$year]['wins']++; }
            }
        }
        $monthlyList = array_values($monthly);
        foreach ($monthlyList as &$m) {
            $m['win_pct'] = $m['games'] > 0 ? round($m['wins'] / $m['games'] * 100, 1) : 0.0;
        }
        unset($m);
        $monthlyList = array_slice($monthlyList, -18);

        $yearlyList = array_values($yearly);
        foreach ($yearlyList as &$y) {
            $y['win_pct'] = $y['games'] > 0 ? round($y['wins'] / $y['games'] * 100, 1) : 0.0;
        }
        unset($y);

        // 5. Bid/set counters (bidding hands only — useful for self view)
        $bidStmt = $pdo->prepare(
            'SELECT COUNT(*) AS hands_bid,
                    SUM(CASE WHEN (gp_bidder.team = 0 AND s.team0_delta > 0)
                                 OR (gp_bidder.team = 1 AND s.team1_delta > 0)
                             THEN 1 ELSE 0 END) AS bids_made,
                    SUM(CASE WHEN (gp_bidder.team = 0 AND s.team0_delta < 0)
                                 OR (gp_bidder.team = 1 AND s.team1_delta < 0)
                             THEN 1 ELSE 0 END) AS sets_taken
             FROM hands h
             JOIN games g ON g.id = h.game_id AND g.archived_at IS NULL
             JOIN game_players gp_user ON gp_user.game_id = h.game_id
                                      AND gp_user.user_id = :uid AND gp_user.is_ai = 0
             JOIN game_players gp_bidder ON gp_bidder.game_id = h.game_id
                                        AND gp_bidder.seat = h.bid_winner_seat
             JOIN scores s ON s.hand_id = h.id AND s.game_id = h.game_id
             WHERE gp_user.team = gp_bidder.team'
        );
        $bidStmt->execute(['uid' => $userId]);
        $bidCounts = $bidStmt->fetch() ?: [];

        return [
            'games_played'   => (int) ($counts['total']          ?? 0),
            'games_active'   => (int) ($counts['active_count']   ?? 0),
            'games_finished' => $finCount,
            'wins'           => $totalWins,
            'win_pct'        => $winPct,
            'partners'       => $makeList($partnerMap),
            'opponents'      => $makeList($opponentMap),
            'monthly'        => $monthlyList,
            'yearly'         => $yearlyList,
            'hands_bid'      => (int) ($bidCounts['hands_bid']  ?? 0),
            'bids_made'      => (int) ($bidCounts['bids_made']  ?? 0),
            'sets_taken'     => (int) ($bidCounts['sets_taken'] ?? 0),
        ];
    }

    public function listUsers(int $limit = 200): array
    {
        $sql = 'SELECT id, username, email, role, auth_provider, external_sub, created_at, updated_at
                FROM users
                ORDER BY id ASC
                LIMIT :limit';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    public function listGames(int $limit = 200): array
    {
        $sql = 'SELECT id, status, target_score, ruleset, dealer_seat, current_phase, current_turn_seat, hand_number, created_by_user_id, created_at, updated_at
                FROM games
                WHERE archived_at IS NULL
                ORDER BY id DESC
                LIMIT :limit';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    /**
     * Soft-archive a game (sets archived_at). No data is ever deleted.
     * Returns true if the game existed and was not already archived.
     */
    public function archiveGame(int $gameId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'UPDATE games SET archived_at = CURRENT_TIMESTAMP WHERE id = :game_id AND archived_at IS NULL'
        );
        $stmt->bindValue(':game_id', $gameId, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->rowCount() > 0;
    }

    /**
     * Archive a game only if it was created by the given user.
     * Returns true if archived, false if not found, already archived, or wrong creator.
     */
    public function archiveGameOwnedBy(int $gameId, int $userId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'UPDATE games SET archived_at = CURRENT_TIMESTAMP
             WHERE id = :game_id AND created_by_user_id = :user_id AND archived_at IS NULL'
        );
        $stmt->bindValue(':game_id', $gameId, \PDO::PARAM_INT);
        $stmt->bindValue(':user_id', $userId, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->rowCount() > 0;
    }

    public function listGamesForUser(int $userId, int $limit = 200): array
    {
        // Latest score row per game so the lobby can show "75 vs 60 · 120".
        $sql = 'SELECT g.id, g.status, g.target_score, g.ruleset, g.dealer_seat,
                       g.current_phase, g.current_turn_seat, g.hand_number,
                       g.created_by_user_id, g.created_at, g.updated_at,
                       COALESCE(s.team0_total, 0) AS team0_total,
                       COALESCE(s.team1_total, 0) AS team1_total
                FROM games g
                INNER JOIN game_players gp ON gp.game_id = g.id
                LEFT JOIN scores s
                       ON s.game_id = g.id
                      AND s.hand_id = (SELECT MAX(hand_id) FROM scores WHERE game_id = g.id)
                WHERE gp.user_id = :user_id
                  AND g.archived_at IS NULL
                ORDER BY g.id DESC
                LIMIT :limit';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->bindValue(':user_id', $userId, \PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    /**
     * Return all seats (with usernames) for a set of game IDs in one query.
     * Result is a flat array; callers group by game_id.
     */
    public function listPlayersWithUsernamesForGames(array $gameIds): array
    {
        if (empty($gameIds)) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($gameIds), '?'));
        $sql = "SELECT gp.game_id, gp.seat, gp.user_id, gp.is_ai, gp.team,
                       u.username,
                       COALESCE(gp.display_name, u.nickname, u.username) AS display_name,
                       u.avatar_code
                FROM game_players gp
                LEFT JOIN users u ON u.id = gp.user_id
                WHERE gp.game_id IN ({$placeholders})
                ORDER BY gp.game_id, gp.seat";
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute(array_values($gameIds));
        return $stmt->fetchAll();
    }

    public function gameExists(int $gameId): bool
    {
        $sql = 'SELECT 1 FROM games WHERE id = :id LIMIT 1';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute(['id' => $gameId]);

        return (bool) $stmt->fetchColumn();
    }

    public function addPlayerSeat(int $gameId, int $seat, ?int $userId, bool $isAi, bool $connected = true, ?string $displayName = null): void
    {
        $sql = 'INSERT INTO game_players (game_id, seat, user_id, is_ai, team, connected, display_name)
                VALUES (:game_id, :seat, :user_id, :is_ai, :team, :connected, :display_name)';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'game_id'      => $gameId,
            'seat'         => $seat,
            'user_id'      => $userId,
            'is_ai'        => $isAi ? 1 : 0,
            'team'         => $seat % 2,
            'connected'    => $connected ? 1 : 0,
            'display_name' => $displayName,
        ]);
    }

    public function findSeatForUser(int $gameId, int $userId): ?int
    {
        $sql = 'SELECT seat
                FROM game_players
                WHERE game_id = :game_id AND user_id = :user_id
                LIMIT 1';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'game_id' => $gameId,
            'user_id' => $userId,
        ]);
        $row = $stmt->fetch();

        return $row ? (int) $row['seat'] : null;
    }

    public function markSeatConnected(int $gameId, int $seat, bool $connected): void
    {
        $sql = 'UPDATE game_players
                SET connected = :connected
                WHERE game_id = :game_id AND seat = :seat';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'connected' => $connected ? 1 : 0,
            'game_id' => $gameId,
            'seat' => $seat,
        ]);
    }

    /**
     * Acquire a per-game advisory lock so only one request advances AI turns
     * at a time. Prevents overlapping get_state / poll_events polls from
     * double-dispatching an AI move when several humans poll concurrently.
     *
     * MySQL: SELECT GET_LOCK(name, 0) — non-blocking, returns 1 on success.
     * Non-MySQL backends (e.g. the SQLite test DB) have no session-level
     * advisory lock; there we degrade to "acquired" (a single-threaded test
     * process cannot race with itself), so callers behave normally.
     *
     * @return bool true if the caller may proceed to advance AI turns.
     */
    public function acquireAiLock(int $gameId): bool
    {
        if ($this->db->driver() !== 'mysql') {
            return true; // no advisory locks; treat as acquired (no-op)
        }

        try {
            $stmt = $this->db->pdo()->prepare('SELECT GET_LOCK(:name, 0) AS got');
            $stmt->execute(['name' => $this->aiLockName($gameId)]);
            $row = $stmt->fetch();

            return $row !== false && (int) ($row['got'] ?? 0) === 1;
        } catch (\Throwable) {
            // If the lock cannot be evaluated, do not block gameplay.
            return true;
        }
    }

    /**
     * Release the per-game AI advisory lock acquired via acquireAiLock().
     * No-op on non-MySQL backends and swallows errors so it is safe to call
     * unconditionally in a finally-equivalent block.
     */
    public function releaseAiLock(int $gameId): void
    {
        if ($this->db->driver() !== 'mysql') {
            return;
        }

        try {
            $stmt = $this->db->pdo()->prepare('SELECT RELEASE_LOCK(:name)');
            $stmt->execute(['name' => $this->aiLockName($gameId)]);
        } catch (\Throwable) {
            // Best-effort: the lock is auto-released when the session ends.
        }
    }

    private function aiLockName(int $gameId): string
    {
        return 'ff45_ai_' . $gameId;
    }

    /**
     * Presence heartbeat: record that the viewer's seat was seen polling.
     * Throttled to at most one write per ~5s per seat to avoid a write on
     * every 2s poll. Degrades to a no-op if the last_seen_at column is absent
     * (e.g. before the migration has run, or on a stripped-down test schema).
     */
    public function touchLastSeen(int $gameId, int $seat): void
    {
        if (!$this->hasLastSeenColumn()) {
            return;
        }

        try {
            $sql = 'UPDATE game_players
                    SET last_seen_at = ' . $this->nowExpr() . '
                    WHERE game_id = :game_id AND seat = :seat
                      AND (last_seen_at IS NULL
                           OR last_seen_at < ' . $this->staleThresholdExpr() . ')';
            $stmt = $this->db->pdo()->prepare($sql);
            $stmt->execute(['game_id' => $gameId, 'seat' => $seat]);
        } catch (\Throwable) {
            // Presence is informational; never fail a poll over it.
        }
    }

    /** Highest event seq_no for a game (0 if none). Cheap change-detection cursor. */
    public function maxEventSeq(int $gameId): int
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT COALESCE(MAX(seq_no), 0) AS max_seq FROM game_events WHERE game_id = :game_id'
        );
        $stmt->execute(['game_id' => $gameId]);
        $row = $stmt->fetch();

        return $row ? (int) $row['max_seq'] : 0;
    }

    /** SQL expression for "now", portable across MySQL and SQLite. */
    private function nowExpr(): string
    {
        return $this->db->driver() === 'sqlite' ? "datetime('now')" : 'NOW()';
    }

    /** SQL expression for "now minus 5 seconds", portable across MySQL and SQLite. */
    private function staleThresholdExpr(): string
    {
        return $this->db->driver() === 'sqlite'
            ? "datetime('now', '-5 seconds')"
            : 'DATE_SUB(NOW(), INTERVAL 5 SECOND)';
    }

    /** True when game_players has the presence heartbeat column. */
    private function hasLastSeenColumn(): bool
    {
        if ($this->hasLastSeenColumn !== null) {
            return $this->hasLastSeenColumn;
        }

        try {
            if ($this->db->driver() === 'sqlite') {
                $stmt = $this->db->pdo()->query('PRAGMA table_info(game_players)');
                $cols = $stmt ? $stmt->fetchAll() : [];
                foreach ($cols as $col) {
                    if (($col['name'] ?? null) === 'last_seen_at') {
                        return $this->hasLastSeenColumn = true;
                    }
                }
                return $this->hasLastSeenColumn = false;
            }

            // MySQL and others: probe by selecting the column.
            $this->db->pdo()->query('SELECT last_seen_at FROM game_players LIMIT 0');
            return $this->hasLastSeenColumn = true;
        } catch (\Throwable) {
            return $this->hasLastSeenColumn = false;
        }
    }

    public function listJoinableGamesForUser(int $userId, int $limit = 200): array
    {
        $sql = 'SELECT
                    g.id,
                    g.status,
                    g.target_score,
                    g.ruleset,
                    g.current_phase,
                    g.created_at,
                    g.updated_at,
                    CASE WHEN invited.seat IS NOT NULL THEN 1 ELSE 0 END AS invited,
                    COALESCE(open_slots.open_human_seats, 0) AS open_human_seats
                FROM games g
                LEFT JOIN (
                    SELECT game_id, MIN(seat) AS seat
                    FROM game_players
                    WHERE user_id = :user_id
                    GROUP BY game_id
                ) invited ON invited.game_id = g.id
                LEFT JOIN (
                    SELECT game_id, COUNT(*) AS open_human_seats
                    FROM game_players
                    WHERE is_ai = 0 AND user_id IS NULL
                    GROUP BY game_id
                ) open_slots ON open_slots.game_id = g.id
                WHERE g.status IN ("lobby", "active")
                  AND g.archived_at IS NULL
                  AND (invited.seat IS NOT NULL OR COALESCE(open_slots.open_human_seats, 0) > 0)
                ORDER BY g.id DESC
                LIMIT :limit';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->bindValue(':user_id', $userId, \PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    public function listUsersForLobby(int $userId): array
    {
        $sql = "SELECT u.id,
                       u.username,
                       COALESCE(u.nickname, u.username) AS display_name,
                       CASE WHEN co.user_id IS NOT NULL THEN 1 ELSE 0 END AS recently_played
                FROM users u
                LEFT JOIN (
                    SELECT DISTINCT gp2.user_id
                    FROM game_players gp1
                    INNER JOIN game_players gp2 ON gp2.game_id = gp1.game_id
                    WHERE gp1.user_id = :uid
                      AND gp2.user_id != :uid
                      AND gp2.user_id IS NOT NULL
                      AND gp2.is_ai = 0
                ) co ON co.user_id = u.id
                WHERE u.id != :uid
                ORDER BY recently_played DESC, LOWER(COALESCE(u.nickname, u.username)) ASC";
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->bindValue(':uid', $userId, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public function findOpenHumanSeat(int $gameId): ?int
    {
        $sql = 'SELECT gp.seat
                FROM game_players gp
                WHERE gp.game_id = :game_id AND gp.is_ai = 0 AND gp.user_id IS NULL
                ORDER BY gp.seat ASC
                LIMIT 1';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute(['game_id' => $gameId]);
        $row = $stmt->fetch();

        return $row ? (int) $row['seat'] : null;
    }

    /** Seat a user in the first open human seat. Returns the seat, or null if there is none. */
    public function joinOpenSeat(int $gameId, int $userId): ?int
    {
        return $this->withTransaction(function () use ($gameId, $userId): ?int {
            $this->lockGame($gameId);

            // Already seated by another tap or tab a moment ago.
            $seat = $this->findSeatForUser($gameId, $userId);
            if ($seat !== null) {
                return $seat;
            }

            $seat = $this->findOpenHumanSeat($gameId);
            if ($seat === null || !$this->assignUserToSeat($gameId, $seat, $userId)) {
                return null;
            }

            $this->appendEvent($gameId, 'player_joined', $seat, [
                'user_id' => $userId,
                'seat' => $seat,
                'at' => gmdate('c'),
            ]);

            return $seat;
        });
    }

    public function assignUserToSeat(int $gameId, int $seat, int $userId): bool
    {
        $sql = 'UPDATE game_players
                SET user_id = :user_id, connected = 1
                WHERE game_id = :game_id AND seat = :seat AND user_id IS NULL AND is_ai = 0';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'user_id' => $userId,
            'game_id' => $gameId,
            'seat' => $seat,
        ]);

        return $stmt->rowCount() === 1;
    }

    public function listPlayers(int $gameId): array
    {
        // Additively expose presence data when the heartbeat column exists.
        // seconds_since_seen lets the client render an "away" badge (threshold
        // is client-side policy); NULL means never seen since the feature landed.
        $presenceSelect = '';
        if ($this->hasLastSeenColumn()) {
            $secondsSince = $this->db->driver() === 'sqlite'
                ? "CAST(strftime('%s', 'now') - strftime('%s', gp.last_seen_at) AS INTEGER)"
                : 'TIMESTAMPDIFF(SECOND, gp.last_seen_at, NOW())';
            $presenceSelect = ", gp.last_seen_at, {$secondsSince} AS seconds_since_seen";
        }

        $sql = 'SELECT gp.seat, gp.user_id, gp.is_ai, gp.team, gp.connected,
                       u.username,
                       COALESCE(gp.display_name, u.nickname, u.username) AS display_name,
                       u.avatar_code' . $presenceSelect . '
                FROM game_players gp
                LEFT JOIN users u ON u.id = gp.user_id
                WHERE gp.game_id = :game_id
                ORDER BY gp.seat ASC';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute(['game_id' => $gameId]);

        return $stmt->fetchAll();
    }

    public function listEventsAfter(int $gameId, int $afterSeq, int $limit = 100): array
    {
        // When afterSeq=0 (full refresh), return the MOST RECENT $limit events so the
        // current hand's hand_dealt is always included, regardless of total game length.
        // Sub-select orders DESC to get the tail, then outer query re-sorts ASC for the client.
        if ($afterSeq === 0) {
            $sql = 'SELECT seq_no, event_type, actor_seat, payload_json, created_at
                    FROM (
                        SELECT seq_no, event_type, actor_seat, payload_json, created_at
                        FROM game_events
                        WHERE game_id = :game_id
                        ORDER BY seq_no DESC
                        LIMIT :limit
                    ) t
                    ORDER BY seq_no ASC';
        } else {
            $sql = 'SELECT seq_no, event_type, actor_seat, payload_json, created_at
                    FROM game_events
                    WHERE game_id = :game_id AND seq_no > :after_seq
                    ORDER BY seq_no ASC
                    LIMIT :limit';
        }

        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->bindValue(':game_id', $gameId, \PDO::PARAM_INT);
        if ($afterSeq !== 0) {
            $stmt->bindValue(':after_seq', $afterSeq, \PDO::PARAM_INT);
        }
        $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $stmt->execute();

        $events = $stmt->fetchAll();
        foreach ($events as &$event) {
            $payloadRaw = (string) $event['payload_json'];
            try {
                $decoded = json_decode($payloadRaw, true, 512, JSON_THROW_ON_ERROR);
                $event['payload'] = is_array($decoded) ? $decoded : [];
            } catch (\Throwable) {
                $event['payload'] = [
                    '_decode_error' => true,
                ];
            }
            unset($event['payload_json']);
        }

        return $events;
    }

    public function appendEvent(int $gameId, string $eventType, ?int $actorSeat, array $payload): int
    {
        $nextSeq = $this->nextEventSeq($gameId);
        $sql = 'INSERT INTO game_events (game_id, seq_no, event_type, actor_seat, payload_json)
                VALUES (:game_id, :seq_no, :event_type, :actor_seat, :payload_json)';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'game_id' => $gameId,
            'seq_no' => $nextSeq,
            'event_type' => $eventType,
            'actor_seat' => $actorSeat,
            'payload_json' => json_encode($payload, JSON_THROW_ON_ERROR),
        ]);

        return $nextSeq;
    }

    public function countEventsByType(int $gameId, string $eventType): int
    {
        $sql = 'SELECT COUNT(*)
                FROM game_events
                WHERE game_id = :game_id AND event_type = :event_type';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'game_id' => $gameId,
            'event_type' => $eventType,
        ]);

        return (int) $stmt->fetchColumn();
    }

    public function listRecentEventsByType(int $gameId, string $eventType, int $limit = 4): array
    {
        $sql = 'SELECT seq_no, event_type, actor_seat, payload_json, created_at
                FROM game_events
                WHERE game_id = :game_id AND event_type = :event_type
                ORDER BY seq_no DESC
                LIMIT :limit';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->bindValue(':game_id', $gameId, \PDO::PARAM_INT);
        $stmt->bindValue(':event_type', $eventType, \PDO::PARAM_STR);
        $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $stmt->execute();

        $events = $stmt->fetchAll();
        $events = array_reverse($events);
        foreach ($events as &$event) {
            $payloadRaw = (string) $event['payload_json'];
            try {
                $decoded = json_decode($payloadRaw, true, 512, JSON_THROW_ON_ERROR);
                $event['payload'] = is_array($decoded) ? $decoded : [];
            } catch (\Throwable) {
                $event['payload'] = [
                    '_decode_error' => true,
                ];
            }
            unset($event['payload_json']);
        }

        return $events;
    }

    public function latestEventByType(int $gameId, string $eventType): ?array
    {
        $sql = 'SELECT seq_no, event_type, actor_seat, payload_json, created_at
                FROM game_events
                WHERE game_id = :game_id AND event_type = :event_type
                ORDER BY seq_no DESC
                LIMIT 1';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'game_id' => $gameId,
            'event_type' => $eventType,
        ]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }

        $payloadRaw = (string) $row['payload_json'];
        try {
            $decoded = json_decode($payloadRaw, true, 512, JSON_THROW_ON_ERROR);
            $row['payload'] = is_array($decoded) ? $decoded : [];
        } catch (\Throwable) {
            $row['payload'] = [
                '_decode_error' => true,
            ];
        }
        unset($row['payload_json']);
        return $row;
    }

    public function latestSeatHand(int $gameId, int $seat): ?array
    {
        $sql = 'SELECT payload_json
                FROM game_events
                WHERE game_id = :game_id AND event_type IN ("hand_dealt", "hand_updated")
                ORDER BY seq_no DESC
                LIMIT 300';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'game_id' => $gameId,
        ]);

        $rows = $stmt->fetchAll();
        foreach ($rows as $row) {
            try {
                $decoded = json_decode((string) $row['payload_json'], true, 512, JSON_THROW_ON_ERROR);
            } catch (\Throwable) {
                continue;
            }
            $payload = is_array($decoded) ? $decoded : [];
            $eventSeat = isset($payload['seat']) ? (int) $payload['seat'] : -1;
            if ($eventSeat !== $seat) {
                continue;
            }

            $cards = (array) ($payload['cards'] ?? []);
            $clean = [];
            foreach ($cards as $card) {
                $cardCode = strtoupper(trim((string) $card));
                if ($cardCode !== '') {
                    $clean[] = $cardCode;
                }
            }
            return $clean;
        }

        return null;
    }

    public function listEventsByType(int $gameId, string $eventType, int $limit = 1000): array
    {
        $sql = 'SELECT seq_no, event_type, actor_seat, payload_json, created_at
                FROM game_events
                WHERE game_id = :game_id AND event_type = :event_type
                ORDER BY seq_no ASC
                LIMIT :limit';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->bindValue(':game_id', $gameId, \PDO::PARAM_INT);
        $stmt->bindValue(':event_type', $eventType, \PDO::PARAM_STR);
        $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $stmt->execute();

        $events = $stmt->fetchAll();
        foreach ($events as &$event) {
            $payloadRaw = (string) $event['payload_json'];
            try {
                $decoded = json_decode($payloadRaw, true, 512, JSON_THROW_ON_ERROR);
                $event['payload'] = is_array($decoded) ? $decoded : [];
            } catch (\Throwable) {
                $event['payload'] = [
                    '_decode_error' => true,
                ];
            }
            unset($event['payload_json']);
        }

        return $events;
    }

    public function bidSummary(int $gameId): array
    {
        // Only count bids from the current hand — find the seq_no of the most
        // recent hand_dealt event and ignore anything before it.
        $dealSql  = 'SELECT MAX(seq_no) FROM game_events
                     WHERE game_id = :game_id AND event_type = :event_type';
        $dealStmt = $this->db->pdo()->prepare($dealSql);
        $dealStmt->execute(['game_id' => $gameId, 'event_type' => 'hand_dealt']);
        $afterSeq = (int) ($dealStmt->fetchColumn() ?: 0);

        $sql = 'SELECT actor_seat, payload_json
                FROM game_events
                WHERE game_id = :game_id AND event_type = :event_type AND seq_no > :after_seq
                ORDER BY seq_no ASC';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'game_id'    => $gameId,
            'event_type' => 'bid_action',
            'after_seq'  => $afterSeq,
        ]);
        $rows = $stmt->fetchAll();

        $highestBid    = 0;
        $highestSeat   = null;
        $inRejectLoop  = false;
        $lastBid       = null;
        $lastBidSeat   = null;
        foreach ($rows as $row) {
            $payload = json_decode((string) $row['payload_json'], true, 512, JSON_THROW_ON_ERROR);
            $bid = $payload['bid'] ?? null;
            if ($bid === 'reject') {
                $inRejectLoop = true;
            }
            if (is_int($bid) && $bid >= $highestBid) {
                $highestBid  = $bid;
                $highestSeat = (int) $row['actor_seat'];
            }
            $lastBid     = $bid;
            $lastBidSeat = (int) $row['actor_seat'];
        }

        return [
            'count'         => count($rows),
            'highest_bid'   => $highestBid,
            'highest_seat'  => $highestSeat,
            'in_reject_loop' => $inRejectLoop,
            'last_bid'      => $lastBid,
            'last_bid_seat' => $lastBidSeat,
        ];
    }

    public function setPhaseAndTurn(int $gameId, string $phase, int $turnSeat): void
    {
        $sql = 'UPDATE games SET current_phase = :phase, current_turn_seat = :turn_seat WHERE id = :id';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'phase' => $phase,
            'turn_seat' => $turnSeat,
            'id' => $gameId,
        ]);
    }

    public function setTurn(int $gameId, int $turnSeat): void
    {
        $sql = 'UPDATE games SET current_turn_seat = :turn_seat WHERE id = :id';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'turn_seat' => $turnSeat,
            'id' => $gameId,
        ]);
    }

    /** Runs $callback in a transaction, or in the one already open. */
    public function withTransaction(callable $callback): mixed
    {
        $pdo = $this->db->pdo();
        if ($pdo->inTransaction()) {
            return $callback();
        }
        $pdo->beginTransaction();
        try {
            $result = $callback();
            $pdo->commit();
            return $result;
        } catch (\Throwable $ex) {
            $pdo->rollBack();
            throw $ex;
        }
    }

    /**
     * Inside a transaction: wait until nobody else is changing this game, and
     * keep others out until the transaction ends. Everything that writes to a
     * game's cards, turn or events must call this first, before reading: moves
     * can arrive at the same moment (all players discard at once), and event
     * numbers and deck draws are worked out from what was read.
     *
     * SQLite (tests) locks the whole database on write, and has no FOR UPDATE.
     */
    public function lockGame(int $gameId): void
    {
        if ($this->db->driver() !== 'mysql') {
            return;
        }
        $stmt = $this->db->pdo()->prepare('SELECT id FROM games WHERE id = :id FOR UPDATE');
        $stmt->execute(['id' => $gameId]);
        $stmt->fetchAll();
    }

    public function findGameState(int $gameId): ?array
    {
        $sql = 'SELECT id, status, target_score, ruleset, dealer_seat, current_phase, current_turn_seat, hand_number
                FROM games WHERE id = :id';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute(['id' => $gameId]);
        $row = $stmt->fetch();

        return $row ?: null;
    }

    public function statsSummary(): array
    {
        $sql = 'SELECT
                    (SELECT COUNT(*) FROM users) AS total_users,
                    (SELECT COUNT(*) FROM games) AS total_games,
                    (SELECT COUNT(*) FROM games WHERE status = "active") AS active_games,
                    (SELECT COUNT(*) FROM games WHERE status = "finished") AS finished_games,
                    (SELECT COUNT(*) FROM games WHERE status = "lobby") AS lobby_games,
                    (SELECT COUNT(*) FROM game_events) AS total_events';
        $stmt = $this->db->pdo()->query($sql);
        $row = $stmt ? $stmt->fetch() : false;

        return $row ?: [
            'total_users' => 0,
            'total_games' => 0,
            'active_games' => 0,
            'finished_games' => 0,
            'lobby_games' => 0,
            'total_events' => 0,
        ];
    }

    public function statsUserLeaderboard(int $limit = 10): array
    {
        $sql = 'SELECT
                    u.id,
                    u.username,
                    COUNT(DISTINCT gp.game_id) AS games_played,
                    SUM(CASE WHEN g.status = "finished" THEN 1 ELSE 0 END) AS finished_games
                FROM users u
                LEFT JOIN game_players gp ON gp.user_id = u.id
                LEFT JOIN games g ON g.id = gp.game_id
                GROUP BY u.id, u.username
                ORDER BY games_played DESC, finished_games DESC, u.id ASC
                LIMIT :limit';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    // -------------------------------------------------------------------------
    // 6-player / deck-remaining helpers
    // -------------------------------------------------------------------------

    /**
     * Return the seat numbers of all AI players in a game.
     * @return int[]
     */
    public function getAiSeats(int $gameId): array
    {
        $sql = 'SELECT seat FROM game_players WHERE game_id = :game_id AND is_ai = 1 ORDER BY seat ASC';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute(['game_id' => $gameId]);
        return array_map('intval', array_column($stmt->fetchAll(), 'seat'));
    }

    public function getPlayerCount(int $gameId): int
    {
        $sql = 'SELECT COUNT(*) FROM game_players WHERE game_id = :game_id';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute(['game_id' => $gameId]);
        return (int) $stmt->fetchColumn();
    }

    public function getDeckRemaining(int $handId): array
    {
        $sql = 'SELECT deck_remaining_json FROM hands WHERE id = :id';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute(['id' => $handId]);
        $raw = $stmt->fetchColumn();
        if (!is_string($raw) || $raw === '' || $raw === 'null') {
            return [];
        }
        return json_decode($raw, true) ?? [];
    }

    public function setDeckRemaining(int $handId, array $cards): void
    {
        $sql = 'UPDATE hands SET deck_remaining_json = :json WHERE id = :id';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'json' => json_encode(array_values($cards), JSON_THROW_ON_ERROR),
            'id'   => $handId,
        ]);
    }

    public function setDealerExtraDrawPending(int $handId, bool $pending): void
    {
        $sql = 'UPDATE hands SET dealer_extra_draw_pending = :flag WHERE id = :id';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute(['flag' => $pending ? 1 : 0, 'id' => $handId]);
    }

    // -------------------------------------------------------------------------
    // Hand persistence
    // -------------------------------------------------------------------------

    public function createHand(int $gameId, int $handNumber, int $dealerSeat, int $deckSeed, array $kitty): int
    {
        $sql = 'INSERT INTO hands (game_id, hand_number, dealer_seat, deck_seed, kitty_json, phase)
                VALUES (:game_id, :hand_number, :dealer_seat, :deck_seed, :kitty_json, :phase)';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'game_id'     => $gameId,
            'hand_number' => $handNumber,
            'dealer_seat' => $dealerSeat,
            'deck_seed'   => $deckSeed,
            'kitty_json'  => json_encode($kitty, JSON_THROW_ON_ERROR),
            'phase'       => 'bidding',
        ]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    public function findCurrentHand(int $gameId): ?array
    {
        $sql = 'SELECT id, game_id, hand_number, dealer_seat, deck_seed, kitty_json,
                       bid_winner_seat, bid_value, is_30_for_60, trump_suit, phase,
                       dealer_extra_draw_pending
                FROM hands
                WHERE game_id = :game_id
                ORDER BY hand_number DESC
                LIMIT 1';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute(['game_id' => $gameId]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        $row['kitty'] = json_decode((string) $row['kitty_json'], true) ?? [];
        return $row;
    }

    public function setHandBid(int $handId, int $winnerSeat, int $bidValue, bool $is30For60): void
    {
        $sql = 'UPDATE hands SET bid_winner_seat = :seat, bid_value = :bid, is_30_for_60 = :flag WHERE id = :id';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'seat' => $winnerSeat,
            'bid'  => $bidValue,
            'flag' => $is30For60 ? 1 : 0,
            'id'   => $handId,
        ]);
    }

    public function setHandTrump(int $handId, string $trumpSuit): void
    {
        $sql = 'UPDATE hands SET trump_suit = :trump, phase = :phase WHERE id = :id';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute(['trump' => $trumpSuit, 'phase' => 'discard_phase', 'id' => $handId]);
    }

    public function setHandPhase(int $handId, string $phase): void
    {
        $sql = 'UPDATE hands SET phase = :phase WHERE id = :id';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute(['phase' => $phase, 'id' => $handId]);
    }

    // -------------------------------------------------------------------------
    // Hand cards
    // -------------------------------------------------------------------------

    public function dealSeatCards(int $handId, int $seat, array $cards): void
    {
        $sql = 'INSERT INTO hand_cards (hand_id, seat, cards_json)
                VALUES (:hand_id, :seat, :cards_json)
                ON DUPLICATE KEY UPDATE cards_json = VALUES(cards_json)';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'hand_id'    => $handId,
            'seat'       => $seat,
            'cards_json' => json_encode($cards, JSON_THROW_ON_ERROR),
        ]);
    }

    public function getSeatCards(int $handId, int $seat): ?array
    {
        $sql = 'SELECT cards_json FROM hand_cards WHERE hand_id = :hand_id AND seat = :seat';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute(['hand_id' => $handId, 'seat' => $seat]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        return json_decode((string) $row['cards_json'], true) ?? [];
    }

    public function updateSeatCards(int $handId, int $seat, array $cards): void
    {
        $sql = 'UPDATE hand_cards SET cards_json = :cards_json WHERE hand_id = :hand_id AND seat = :seat';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'cards_json' => json_encode($cards, JSON_THROW_ON_ERROR),
            'hand_id'    => $handId,
            'seat'       => $seat,
        ]);
    }

    /** Returns [seat => cards[]] for all four seats */
    public function getAllSeatCards(int $handId): array
    {
        $sql = 'SELECT seat, cards_json FROM hand_cards WHERE hand_id = :hand_id ORDER BY seat ASC';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute(['hand_id' => $handId]);
        $result = [];
        foreach ($stmt->fetchAll() as $row) {
            $result[(int) $row['seat']] = json_decode((string) $row['cards_json'], true) ?? [];
        }
        return $result;
    }

    // -------------------------------------------------------------------------
    // Tricks
    // -------------------------------------------------------------------------

    public function createTrick(int $handId, int $trickNumber, int $leadSeat): int
    {
        $sql = 'INSERT INTO tricks (hand_id, trick_number, lead_seat, cards_json)
                VALUES (:hand_id, :trick_number, :lead_seat, :cards_json)';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'hand_id'      => $handId,
            'trick_number' => $trickNumber,
            'lead_seat'    => $leadSeat,
            'cards_json'   => json_encode([], JSON_THROW_ON_ERROR),
        ]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    public function findCurrentTrick(int $handId): ?array
    {
        $sql = 'SELECT id, trick_number, lead_seat, winner_seat, cards_json, best_trump_played
                FROM tricks
                WHERE hand_id = :hand_id
                ORDER BY trick_number DESC
                LIMIT 1';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute(['hand_id' => $handId]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        $row['cards'] = json_decode((string) $row['cards_json'], true) ?? [];
        return $row;
    }

    public function addCardToTrick(int $trickId, int $seat, string $cardCode): void
    {
        // Fetch current plays, append, write back
        $sql = 'SELECT cards_json FROM tricks WHERE id = :id';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute(['id' => $trickId]);
        $row = $stmt->fetch();
        $cards = $row ? (json_decode((string) $row['cards_json'], true) ?? []) : [];
        $cards[] = ['seat' => $seat, 'card' => $cardCode];

        $sql2 = 'UPDATE tricks SET cards_json = :cards_json WHERE id = :id';
        $stmt2 = $this->db->pdo()->prepare($sql2);
        $stmt2->execute([
            'cards_json' => json_encode($cards, JSON_THROW_ON_ERROR),
            'id'         => $trickId,
        ]);
    }

    public function closeTrick(int $trickId, int $winnerSeat, ?string $bestTrumpPlayed): void
    {
        $sql = 'UPDATE tricks SET winner_seat = :winner, best_trump_played = :best_trump WHERE id = :id';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute(['winner' => $winnerSeat, 'best_trump' => $bestTrumpPlayed, 'id' => $trickId]);
    }

    public function countCompletedTricks(int $handId): int
    {
        $sql = 'SELECT COUNT(*) FROM tricks WHERE hand_id = :hand_id AND winner_seat IS NOT NULL';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute(['hand_id' => $handId]);
        return (int) $stmt->fetchColumn();
    }

    public function listTricks(int $handId): array
    {
        $sql = 'SELECT id, trick_number, lead_seat, winner_seat, cards_json, best_trump_played
                FROM tricks WHERE hand_id = :hand_id ORDER BY trick_number ASC';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute(['hand_id' => $handId]);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$row) {
            $row['cards'] = json_decode((string) $row['cards_json'], true) ?? [];
        }
        return $rows;
    }

    // -------------------------------------------------------------------------
    // Scores
    // -------------------------------------------------------------------------

    public function getRunningScores(int $gameId): array
    {
        $sql = 'SELECT team0_total, team1_total, team0_sets, team1_sets
                FROM scores
                WHERE game_id = :game_id
                ORDER BY id DESC
                LIMIT 1';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute(['game_id' => $gameId]);
        $row = $stmt->fetch();
        return $row ?: ['team0_total' => 0, 'team1_total' => 0, 'team0_sets' => 0, 'team1_sets' => 0];
    }

    public function insertScore(
        int $gameId,
        int $handId,
        int $team0Delta,
        int $team1Delta,
        int $team0Total,
        int $team1Total,
        int $team0Sets,
        int $team1Sets
    ): void {
        $sql = 'INSERT INTO scores
                    (game_id, hand_id, team0_delta, team1_delta, team0_total, team1_total, team0_sets, team1_sets)
                VALUES
                    (:game_id, :hand_id, :t0d, :t1d, :t0t, :t1t, :t0s, :t1s)
                ON DUPLICATE KEY UPDATE
                    team0_delta  = VALUES(team0_delta),
                    team1_delta  = VALUES(team1_delta),
                    team0_total  = VALUES(team0_total),
                    team1_total  = VALUES(team1_total),
                    team0_sets   = VALUES(team0_sets),
                    team1_sets   = VALUES(team1_sets)';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'game_id' => $gameId,
            'hand_id' => $handId,
            't0d'     => $team0Delta,
            't1d'     => $team1Delta,
            't0t'     => $team0Total,
            't1t'     => $team1Total,
            't0s'     => $team0Sets,
            't1s'     => $team1Sets,
        ]);
    }

    public function setGameStatus(int $gameId, string $status): void
    {
        $sql = 'UPDATE games SET status = :status WHERE id = :id';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute(['status' => $status, 'id' => $gameId]);
    }

    public function advanceHand(int $gameId, int $newHandNumber, int $newDealerSeat): void
    {
        $sql = 'UPDATE games SET hand_number = :hand_number, dealer_seat = :dealer_seat WHERE id = :id';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'hand_number' => $newHandNumber,
            'dealer_seat' => $newDealerSeat,
            'id'          => $gameId,
        ]);
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    private function nextEventSeq(int $gameId): int
    {
        $sql = 'SELECT COALESCE(MAX(seq_no), 0) + 1 AS next_seq FROM game_events WHERE game_id = :game_id';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute(['game_id' => $gameId]);
        $row = $stmt->fetch();

        return (int) ($row['next_seq'] ?? 1);
    }
}
