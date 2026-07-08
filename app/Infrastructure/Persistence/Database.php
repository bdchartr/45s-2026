<?php

declare(strict_types=1);

namespace FortyFives\Infrastructure\Persistence;

use PDO;

final class Database
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function fromConfig(): self
    {
        $configPath = dirname(__DIR__, 3) . '/server/config.php';
        if (!file_exists($configPath)) {
            $configPath = dirname(__DIR__, 3) . '/server/config.example.php';
        }

        $config = require $configPath;
        $db = $config['db'] ?? [];

        $pdo = new PDO(
            (string) ($db['dsn'] ?? ''),
            (string) ($db['username'] ?? ''),
            (string) ($db['password'] ?? ''),
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]
        );

        return new self($pdo);
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /**
     * PDO driver name (e.g. 'mysql', 'sqlite'). Used to feature-detect
     * MySQL-only capabilities such as GET_LOCK/RELEASE_LOCK advisory locks.
     */
    public function driver(): string
    {
        try {
            return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        } catch (\Throwable) {
            return '';
        }
    }
}
