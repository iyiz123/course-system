<?php
declare(strict_types=1);

function cfg(string $key) {
    static $c = null;
    if ($c === null) { $c = require __DIR__ . '/config.php'; }
    return $c[$key] ?? null;
}

function db_conn(array $c): PDO {
    static $pool = [];
    $k = $c['host'] . ':' . $c['port'];
    if (!isset($pool[$k])) {
        $dsn = "mysql:host={$c['host']};port={$c['port']};dbname={$c['name']};charset=utf8mb4";
        $pool[$k] = new PDO($dsn, $c['user'], $c['pass'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT            => 2,
        ]);
    }
    return $pool[$k];
}

function db_write(): PDO { return db_conn(cfg('db_master')); }

function db_read(): PDO {
    if (!cfg('read_split')) { return db_conn(cfg('db_master')); }
    try {
        $pdo = db_conn(cfg('db_slave'));
        $pdo->query('SELECT 1');
        return $pdo;
    } catch (Throwable $e) {
        error_log('[WARN] slave down, fallback master: ' . $e->getMessage());
        return db_conn(cfg('db_master'));
    }
}
