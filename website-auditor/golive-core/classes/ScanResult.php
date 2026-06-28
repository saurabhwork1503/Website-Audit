<?php

declare(strict_types=1);

class ScanResult
{
    private static function useFiles(): bool
    {
        return app_config('db.driver') === 'files';
    }

    public static function create(array $data): void
    {
        $now = now_sql();
        $row = [
            'scan_id' => (int)$data['scan_id'],
            'page_url' => $data['page_url'] ?? null,
            'category' => $data['category'],
            'check_name' => $data['check_name'],
            'status' => $data['status'],
            'priority' => $data['priority'] ?? 'medium',
            'summary' => $data['summary'] ?? '',
            'details' => $data['details'] ?? '',
            'recommendation' => $data['recommendation'] ?? '',
            'raw_value' => is_array($data['raw_value'] ?? null) ? json_encode($data['raw_value']) : ($data['raw_value'] ?? null),
            'sort_order' => $data['sort_order'] ?? 0,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        if (self::useFiles()) { FileStore::insertResult($row); return; }
        $stmt = Database::pdo()->prepare("INSERT INTO scan_results
            (scan_id, page_url, category, check_name, status, priority, summary, details, recommendation, raw_value, sort_order, created_at, updated_at)
            VALUES
            (:scan_id, :page_url, :category, :check_name, :status, :priority, :summary, :details, :recommendation, :raw_value, :sort_order, :created_at, :updated_at)");
        $stmt->execute([
            ':scan_id' => $row['scan_id'], ':page_url' => $row['page_url'], ':category' => $row['category'], ':check_name' => $row['check_name'], ':status' => $row['status'],
            ':priority' => $row['priority'], ':summary' => $row['summary'], ':details' => $row['details'], ':recommendation' => $row['recommendation'],
            ':raw_value' => $row['raw_value'], ':sort_order' => $row['sort_order'], ':created_at' => $row['created_at'], ':updated_at' => $row['updated_at'],
        ]);
    }

    public static function groupedByCategory(int $scanId): array
    {
        if (self::useFiles()) $rows = FileStore::resultsForScan($scanId);
        else {
            $stmt = Database::pdo()->prepare('SELECT * FROM scan_results WHERE scan_id = :scan_id ORDER BY sort_order ASC, id ASC');
            $stmt->execute([':scan_id' => $scanId]);
            $rows = $stmt->fetchAll();
        }
        $grouped = [];
        foreach ($rows as $row) $grouped[$row['category']][] = $row;
        return $grouped;
    }

    public static function recentForScan(int $scanId, int $limit = 12): array
    {
        if (self::useFiles()) {
            $rows = FileStore::resultsForScan($scanId);
            usort($rows, fn($a, $b) => (int)$b['id'] <=> (int)$a['id']);
            return array_slice($rows, 0, $limit);
        }
        $stmt = Database::pdo()->prepare('SELECT * FROM scan_results WHERE scan_id = :scan_id ORDER BY id DESC LIMIT :limit');
        $stmt->bindValue(':scan_id', $scanId, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }
}
