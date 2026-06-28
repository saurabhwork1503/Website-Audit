<?php

declare(strict_types=1);

class Database
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo instanceof PDO) return self::$pdo;

        $db = app_config('db');
        if (($db['driver'] ?? 'sqlite') === 'mysql') {
            $mysql = $db['mysql'];
            $dsn = "mysql:host={$mysql['host']};dbname={$mysql['database']};charset={$mysql['charset']}";
            self::$pdo = new PDO($dsn, $mysql['username'], $mysql['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
        } else {
            $path = $db['sqlite_path'];
            if (!is_dir(dirname($path))) mkdir(dirname($path), 0775, true);
            self::$pdo = new PDO('sqlite:' . $path, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
        }

        self::migrate();
        return self::$pdo;
    }

    public static function migrate(): void
    {
        $pdo = self::$pdo;
        $pdo->exec("CREATE TABLE IF NOT EXISTS scans (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            url TEXT NOT NULL,
            normalized_url TEXT NOT NULL,
            audit_mode TEXT NOT NULL DEFAULT 'one_page',
            status TEXT NOT NULL DEFAULT 'pending',
            progress INTEGER NOT NULL DEFAULT 0,
            estimated_seconds INTEGER NOT NULL DEFAULT 0,
            overall_score INTEGER,
            current_check TEXT,
            step_index INTEGER NOT NULL DEFAULT 0,
            discovery_step_index INTEGER NOT NULL DEFAULT 0,
            discovery_cache TEXT,
            discovered_urls TEXT,
            total_urls INTEGER NOT NULL DEFAULT 1,
            completed_urls INTEGER NOT NULL DEFAULT 0,
            total_checks INTEGER NOT NULL DEFAULT 0,
            completed_checks INTEGER NOT NULL DEFAULT 0,
            fetch_cache TEXT,
            started_at TEXT,
            completed_at TEXT,
            error_message TEXT,
            ip_address TEXT,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )");

        $pdo->exec("CREATE TABLE IF NOT EXISTS scan_results (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            scan_id INTEGER NOT NULL,
            page_url TEXT,
            category TEXT NOT NULL,
            check_name TEXT NOT NULL,
            status TEXT NOT NULL,
            priority TEXT NOT NULL DEFAULT 'medium',
            summary TEXT,
            details TEXT,
            recommendation TEXT,
            raw_value TEXT,
            sort_order INTEGER DEFAULT 0,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            FOREIGN KEY(scan_id) REFERENCES scans(id) ON DELETE CASCADE
        )");

        self::ensureColumns('scans', [
            'audit_mode' => "TEXT NOT NULL DEFAULT 'one_page'",
            'discovery_step_index' => 'INTEGER NOT NULL DEFAULT 0',
            'discovery_cache' => 'TEXT',
            'discovered_urls' => 'TEXT',
            'total_urls' => 'INTEGER NOT NULL DEFAULT 1',
            'completed_urls' => 'INTEGER NOT NULL DEFAULT 0',
            'total_checks' => 'INTEGER NOT NULL DEFAULT 0',
            'completed_checks' => 'INTEGER NOT NULL DEFAULT 0',
        ]);
        self::ensureColumns('scan_results', [
            'page_url' => 'TEXT',
        ]);
    }

    private static function ensureColumns(string $table, array $columns): void
    {
        $pdo = self::$pdo;
        $existing = [];
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $stmt = $pdo->query("PRAGMA table_info({$table})");
            foreach ($stmt->fetchAll() as $row) $existing[$row['name']] = true;
        } else {
            $stmt = $pdo->query("SHOW COLUMNS FROM {$table}");
            foreach ($stmt->fetchAll() as $row) $existing[$row['Field']] = true;
        }
        foreach ($columns as $name => $definition) {
            if (!isset($existing[$name])) {
                $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$name} {$definition}");
            }
        }
    }
}
