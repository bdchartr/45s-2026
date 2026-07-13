<?php
// One-shot migration runner. Run from project root on the server:
//   php sql/run_migration.php [migrate_file.sql]
// Defaults to migrate_add_hand_tables.sql when no file is given.
// Reads server/config.php for DB credentials. Safe to run more than once.

// CLI only — this runs DDL against the live DB and must never be reachable
// from the web (also blocked by .htaccess, defense in depth).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$configPath = __DIR__ . '/../server/config.php';
if (!file_exists($configPath)) {
    fwrite(STDERR, "ERROR: server/config.php not found.\n");
    exit(1);
}

$config = require $configPath;
$db     = $config['db'] ?? [];
$dsn    = $db['dsn']      ?? '';
$user   = $db['username'] ?? '';
$pass   = $db['password'] ?? '';

if ($dsn === '' || $user === '') {
    fwrite(STDERR, "ERROR: DB config is incomplete.\n");
    exit(1);
}

try {
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (PDOException $e) {
    fwrite(STDERR, "ERROR: DB connection failed: " . $e->getMessage() . "\n");
    exit(1);
}

$migrationFile = $argv[1] ?? 'migrate_add_hand_tables.sql';
// Guard against path traversal: only bare filenames in this directory.
$migrationFile = basename($migrationFile);
$migrationPath = __DIR__ . '/' . $migrationFile;
if (!file_exists($migrationPath)) {
    fwrite(STDERR, "ERROR: Migration file not found: {$migrationFile}\n");
    exit(1);
}

$sql = file_get_contents($migrationPath);
if ($sql === false) {
    fwrite(STDERR, "ERROR: Cannot read migration file.\n");
    exit(1);
}

// Strip full-line comments first (they may contain semicolons), then split
// on semicolons to run each statement individually.
$sql = implode("\n", array_filter(
    explode("\n", $sql),
    static fn(string $line) => !preg_match('/^\s*--/', $line)
));
$statements = array_filter(
    array_map('trim', explode(';', $sql)),
    static fn(string $s) => $s !== ''
);

$ok = true;
foreach ($statements as $stmt) {
    try {
        $pdo->exec($stmt);
        // Print table name from CREATE TABLE / ALTER TABLE statement
        if (preg_match('/CREATE TABLE IF NOT EXISTS (\w+)/i', $stmt, $m)) {
            echo "  OK: {$m[1]}\n";
        } elseif (preg_match('/ALTER TABLE (\w+)/i', $stmt, $m)) {
            echo "  OK: ALTER {$m[1]}\n";
        }
    } catch (PDOException $e) {
        fwrite(STDERR, "FAILED: " . $e->getMessage() . "\n");
        fwrite(STDERR, "Statement: " . substr($stmt, 0, 120) . "...\n");
        $ok = false;
    }
}

echo $ok ? "Migration complete.\n" : "Migration finished with errors.\n";
exit($ok ? 0 : 1);
