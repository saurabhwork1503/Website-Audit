<?php

declare(strict_types=1);

class Scan
{
    private static function useFiles(): bool
    {
        return app_config('db.driver') === 'files';
    }

    public static function create(array $data): int
    {
        $now = now_sql();
        $row = [
            'url' => $data['url'],
            'normalized_url' => $data['normalized_url'],
            'audit_mode' => $data['audit_mode'] ?? 'one_page',
            'status' => $data['status'] ?? 'pending',
            'progress' => $data['progress'] ?? 0,
            'estimated_seconds' => $data['estimated_seconds'] ?? 0,
            'overall_score' => $data['overall_score'] ?? null,
            'current_check' => $data['current_check'] ?? null,
            'step_index' => $data['step_index'] ?? 0,
            'discovery_step_index' => $data['discovery_step_index'] ?? 0,
            'discovery_cache' => $data['discovery_cache'] ?? null,
            'discovered_urls' => $data['discovered_urls'] ?? null,
            'total_urls' => $data['total_urls'] ?? 1,
            'completed_urls' => $data['completed_urls'] ?? 0,
            'total_checks' => $data['total_checks'] ?? 0,
            'completed_checks' => $data['completed_checks'] ?? 0,
            'fetch_cache' => $data['fetch_cache'] ?? null,
            'audit_plan' => $data['audit_plan'] ?? null,
            'current_url' => $data['current_url'] ?? ($data['normalized_url'] ?? null),
            'started_at' => $data['started_at'] ?? null,
            'completed_at' => $data['completed_at'] ?? null,
            'error_message' => $data['error_message'] ?? null,
            'ip_address' => $data['ip_address'] ?? null,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        if (self::useFiles()) return FileStore::insertScan($row);

        $pdo = Database::pdo();
        $stmt = $pdo->prepare("INSERT INTO scans
            (url, normalized_url, audit_mode, status, progress, estimated_seconds, overall_score, current_check, step_index, discovery_step_index, discovery_cache, discovered_urls, total_urls, completed_urls, total_checks, completed_checks, fetch_cache, started_at, completed_at, error_message, ip_address, created_at, updated_at)
            VALUES
            (:url, :normalized_url, :audit_mode, :status, :progress, :estimated_seconds, :overall_score, :current_check, :step_index, :discovery_step_index, :discovery_cache, :discovered_urls, :total_urls, :completed_urls, :total_checks, :completed_checks, :fetch_cache, :started_at, :completed_at, :error_message, :ip_address, :created_at, :updated_at)");
        $stmt->execute([
            ':url' => $row['url'], ':normalized_url' => $row['normalized_url'], ':audit_mode' => $row['audit_mode'], ':status' => $row['status'], ':progress' => $row['progress'],
            ':estimated_seconds' => $row['estimated_seconds'], ':overall_score' => $row['overall_score'], ':current_check' => $row['current_check'],
            ':step_index' => $row['step_index'], ':discovery_step_index' => $row['discovery_step_index'], ':discovery_cache' => $row['discovery_cache'], ':discovered_urls' => $row['discovered_urls'],
            ':total_urls' => $row['total_urls'], ':completed_urls' => $row['completed_urls'], ':total_checks' => $row['total_checks'], ':completed_checks' => $row['completed_checks'],
            ':fetch_cache' => $row['fetch_cache'], ':started_at' => $row['started_at'], ':completed_at' => $row['completed_at'],
            ':error_message' => $row['error_message'], ':ip_address' => $row['ip_address'], ':created_at' => $row['created_at'], ':updated_at' => $row['updated_at'],
        ]);
        return (int)$pdo->lastInsertId();
    }

    public static function find(int $id): ?array
    {
        if (self::useFiles()) return FileStore::findScan($id);
        $stmt = Database::pdo()->prepare('SELECT * FROM scans WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public static function update(int $id, array $data): void
    {
        if (!$data) return;
        $data['updated_at'] = now_sql();
        if (self::useFiles()) { FileStore::updateScan($id, $data); return; }
        $sets = [];
        $params = [':id' => $id];
        foreach ($data as $key => $value) {
            $sets[] = "$key = :$key";
            $params[":$key"] = $value;
        }
        $stmt = Database::pdo()->prepare('UPDATE scans SET ' . implode(', ', $sets) . ' WHERE id = :id');
        $stmt->execute($params);
    }

    public static function latest(int $limit = 5): array
    {
        if (self::useFiles()) return FileStore::latestScans($limit);
        $stmt = Database::pdo()->prepare('SELECT * FROM scans ORDER BY id DESC LIMIT :limit');
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public static function all(int $limit = 50, int $offset = 0): array
    {
        if (self::useFiles()) return FileStore::allScans($limit, $offset);
        $stmt = Database::pdo()->prepare('SELECT * FROM scans ORDER BY id DESC LIMIT :limit OFFSET :offset');
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public static function delete(int $id): void
    {
        if (self::useFiles()) { FileStore::deleteScan($id); return; }
        $pdo = Database::pdo();
        $pdo->prepare('DELETE FROM scan_results WHERE scan_id = :id')->execute([':id' => $id]);
        $pdo->prepare('DELETE FROM scans WHERE id = :id')->execute([':id' => $id]);
    }

    public static function statusCounts(int $scanId): array
    {
        $rows = self::useFiles() ? FileStore::resultsForScan($scanId) : null;
        if ($rows !== null) {
            $counts = [];
            foreach ($rows as $row) $counts[$row['status']] = ($counts[$row['status']] ?? 0) + 1;
            return $counts;
        }
        $stmt = Database::pdo()->prepare('SELECT status, COUNT(*) as count FROM scan_results WHERE scan_id = :scan_id GROUP BY status');
        $stmt->execute([':scan_id' => $scanId]);
        $counts = [];
        foreach ($stmt->fetchAll() as $row) $counts[$row['status']] = (int)$row['count'];
        return $counts;
    }

    public static function categoryCounts(int $scanId): array
    {
        $rows = self::useFiles() ? FileStore::resultsForScan($scanId) : null;
        if ($rows !== null) {
            $counts = [];
            foreach ($rows as $row) {
                $cat = $row['category']; $status = $row['status'];
                $counts[$cat][$status] = ($counts[$cat][$status] ?? 0) + 1;
            }
            return $counts;
        }
        $stmt = Database::pdo()->prepare('SELECT category, status, COUNT(*) as cnt FROM scan_results WHERE scan_id = :scan_id GROUP BY category, status');
        $stmt->execute([':scan_id' => $scanId]);
        $counts = [];
        foreach ($stmt->fetchAll() as $row) $counts[$row['category']][$row['status']] = (int)$row['cnt'];
        return $counts;
    }

    public static function calculateOverallScore(int $scanId): int
    {
        $rows = self::useFiles() ? FileStore::resultsForScan($scanId) : null;
        if ($rows === null) {
            $stmt = Database::pdo()->prepare("SELECT status, priority FROM scan_results WHERE scan_id = :scan_id AND status IN ('passed','failed','warning')");
            $stmt->execute([':scan_id' => $scanId]);
            $rows = $stmt->fetchAll();
        } else {
            $rows = array_values(array_filter($rows, fn($r) => in_array($r['status'], ['passed','failed','warning'], true)));
        }
        if (!$rows) return 0;
        $priorityWeights = ['critical' => 4, 'high' => 3, 'medium' => 2, 'low' => 1];
        $statusWeights = ['passed' => 1, 'warning' => 0.5, 'failed' => 0];
        $total = 0; $earned = 0;
        foreach ($rows as $row) {
            $p = $priorityWeights[$row['priority']] ?? 1;
            $s = $statusWeights[$row['status']] ?? 0;
            $total += $p; $earned += $p * $s;
        }
        return $total > 0 ? (int)round(($earned / $total) * 100) : 0;
    }

    public static function scoreForCategory(int $scanId, string $category): int
    {
        $rows = self::useFiles() ? FileStore::resultsForScan($scanId) : null;
        if ($rows === null) {
            $stmt = Database::pdo()->prepare('SELECT status FROM scan_results WHERE scan_id = :scan_id AND category = :category');
            $stmt->execute([':scan_id' => $scanId, ':category' => $category]);
            $rows = $stmt->fetchAll();
        } else {
            $rows = array_values(array_filter($rows, fn($r) => $r['category'] === $category));
        }
        if (!$rows) return 0;
        $weights = ['passed' => 1, 'warning' => 0.5, 'failed' => 0, 'manual' => 0.75, 'skipped' => 0.75];
        $score = 0;
        foreach ($rows as $row) $score += $weights[$row['status']] ?? 0;
        return (int)round(($score / count($rows)) * 100);
    }
}
