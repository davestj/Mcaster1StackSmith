<?php
/**
 * traits.db.class.php — PDO database access trait + helper functions
 * Mcaster1StackSmith — Celenite Stack pattern
 * Same as bthlcorp.com / bthlradio.com / casterclub.com
 */

trait SmithDbTrait {
    private static array $pdoPool = [];

    protected function getDb(string $name = 'main'): PDO {
        if (isset(self::$pdoPool[$name])) return self::$pdoPool[$name];
        global $databases;
        if (!isset($databases[$name])) throw new \RuntimeException("Unknown database: $name");
        $c = $databases[$name];
        $dsn = "mysql:host={$c['host']};port={$c['port']};dbname={$c['database']};charset={$c['charset']}";
        $pdo = new PDO($dsn, $c['username'], $c['password'], $c['options'] ?? []);
        $pdo->exec('SET sql_mode=""');
        self::$pdoPool[$name] = $pdo;
        return $pdo;
    }
}

function ss_db(string $name = 'main'): PDO {
    static $pool = [];
    if (isset($pool[$name])) return $pool[$name];
    global $databases;
    if (!isset($databases[$name])) throw new \RuntimeException("Unknown database: $name");
    $c = $databases[$name];
    $dsn = "mysql:host={$c['host']};port={$c['port']};dbname={$c['database']};charset={$c['charset']}";
    $pdo = new PDO($dsn, $c['username'], $c['password'], $c['options'] ?? []);
    $pdo->exec('SET sql_mode=""');
    $pool[$name] = $pdo;
    return $pdo;
}

function db_rows(string $sql, array $params = [], string $db = 'main'): array {
    $stmt = ss_db($db)->prepare($sql); $stmt->execute($params); return $stmt->fetchAll();
}
function db_row(string $sql, array $params = [], string $db = 'main'): ?array {
    $stmt = ss_db($db)->prepare($sql); $stmt->execute($params); $row = $stmt->fetch(); return $row ?: null;
}
function db_scalar(string $sql, array $params = [], string $db = 'main') {
    $stmt = ss_db($db)->prepare($sql); $stmt->execute($params); return $stmt->fetchColumn();
}
function db_run(string $sql, array $params = [], string $db = 'main'): int {
    $stmt = ss_db($db)->prepare($sql); $stmt->execute($params); return $stmt->rowCount();
}
function db_last_id(string $db = 'main'): int {
    return (int)ss_db($db)->lastInsertId();
}
function h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
