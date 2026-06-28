<?php

declare(strict_types=1);

class FileStore
{
    private static function path(): string
    {
        return app_config('db.files_path', __DIR__ . '/../storage/data.json');
    }

    public static function init(): void
    {
        $path = self::path();
        $dir = dirname($path);
        if (!is_dir($dir)) mkdir($dir, 0775, true);
        if (!file_exists($path)) {
            self::writeInitialFile($path);
        }
    }

    private static function emptyData(): array
    {
        return [
            'next_scan_id' => 1,
            'next_result_id' => 1,
            'scans' => [],
            'scan_results' => [],
        ];
    }

    private static function writeInitialFile(string $path): void
    {
        $tmp = $path . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(4));
        file_put_contents($tmp, json_encode(self::emptyData(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
        @rename($tmp, $path);
    }

    /**
     * Read JSON data safely on Windows/XAMPP.
     * file_get_contents() can throw Permission denied while another request is writing the JSON file.
     * This method uses a shared flock and short retries, preventing broken AJAX JSON responses.
     */
    private static function readData(): array
    {
        self::init();
        $path = self::path();

        for ($attempt = 0; $attempt < 8; $attempt++) {
            $fp = @fopen($path, 'rb');
            if ($fp) {
                $locked = @flock($fp, LOCK_SH);
                if ($locked) {
                    $raw = stream_get_contents($fp);
                    @flock($fp, LOCK_UN);
                    fclose($fp);
                    $data = $raw ? json_decode($raw, true) : null;
                    return is_array($data) ? $data : self::emptyData();
                }
                fclose($fp);
            }
            usleep(60000); // 60ms
        }

        // Last safe fallback. Do not emit PHP Notice to the browser.
        $raw = @file_get_contents($path);
        $data = $raw ? json_decode($raw, true) : null;
        return is_array($data) ? $data : self::emptyData();
    }

    private static function withData(callable $callback): mixed
    {
        self::init();
        $path = self::path();
        $fp = @fopen($path, 'c+');
        if (!$fp) throw new RuntimeException('Cannot open data store. Check storage folder permission.');

        $locked = false;
        for ($attempt = 0; $attempt < 8; $attempt++) {
            if (@flock($fp, LOCK_EX)) { $locked = true; break; }
            usleep(60000);
        }
        if (!$locked) {
            fclose($fp);
            throw new RuntimeException('Cannot lock data store. Please retry.');
        }

        rewind($fp);
        $raw = stream_get_contents($fp);
        $data = $raw ? json_decode($raw, true) : null;
        if (!is_array($data)) $data = self::emptyData();

        $result = $callback($data);

        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            @flock($fp, LOCK_UN);
            fclose($fp);
            throw new RuntimeException('Could not encode data store JSON.');
        }

        rewind($fp);
        ftruncate($fp, 0);
        fwrite($fp, $json);
        fflush($fp);
        @flock($fp, LOCK_UN);
        fclose($fp);
        return $result;
    }

    public static function insertScan(array $row): int
    {
        return self::withData(function (&$data) use ($row) {
            $id = (int)($data['next_scan_id'] ?? 1);
            $data['next_scan_id'] = $id + 1;
            $row['id'] = $id;
            $data['scans'][] = $row;
            return $id;
        });
    }

    public static function findScan(int $id): ?array
    {
        $data = self::readData();
        foreach ($data['scans'] ?? [] as $row) {
            if ((int)$row['id'] === $id) return $row;
        }
        return null;
    }

    public static function updateScan(int $id, array $updates): void
    {
        self::withData(function (&$data) use ($id, $updates) {
            foreach ($data['scans'] as &$row) {
                if ((int)$row['id'] === $id) {
                    foreach ($updates as $key => $val) $row[$key] = $val;
                    break;
                }
            }
            return null;
        });
    }

    public static function latestScans(int $limit): array
    {
        $data = self::readData();
        $rows = $data['scans'] ?? [];
        usort($rows, fn($a, $b) => (int)$b['id'] <=> (int)$a['id']);
        return array_slice($rows, 0, $limit);
    }

    public static function allScans(int $limit, int $offset = 0): array
    {
        $data = self::readData();
        $rows = $data['scans'] ?? [];
        usort($rows, fn($a, $b) => (int)$b['id'] <=> (int)$a['id']);
        return array_slice($rows, $offset, $limit);
    }

    public static function deleteScan(int $id): void
    {
        self::withData(function (&$data) use ($id) {
            $data['scans'] = array_values(array_filter($data['scans'] ?? [], fn($r) => (int)$r['id'] !== $id));
            $data['scan_results'] = array_values(array_filter($data['scan_results'] ?? [], fn($r) => (int)$r['scan_id'] !== $id));
            return null;
        });
    }

    public static function insertResult(array $row): int
    {
        return self::withData(function (&$data) use ($row) {
            $id = (int)($data['next_result_id'] ?? 1);
            $data['next_result_id'] = $id + 1;
            $row['id'] = $id;
            $data['scan_results'][] = $row;
            return $id;
        });
    }

    public static function resultsForScan(int $scanId): array
    {
        $data = self::readData();
        $rows = array_values(array_filter($data['scan_results'] ?? [], fn($r) => (int)$r['scan_id'] === $scanId));
        usort($rows, fn($a, $b) => ((int)($a['sort_order'] ?? 0) <=> (int)($b['sort_order'] ?? 0)) ?: ((int)($a['id'] ?? 0) <=> (int)($b['id'] ?? 0)));
        return $rows;
    }
}
