<?php

namespace nsql\database\migration;

use nsql\database\Nsql;

/**
 * migrations tablosundan durum ve geçmiş okur. Tablonun var olduğunu çağıran sağlar.
 *
 * @internal
 */
final class MigrationReport
{
    public function __construct(private readonly Nsql $db, private readonly string $table)
    {
    }

    /** En son kayıt */
    public function status(string $migration_name): ?array
    {
        $result = $this->db->get_row(
            "SELECT * FROM {$this->table} WHERE migration_name = :name ORDER BY id DESC",
            ['name' => $migration_name]
        );

        return $result ? self::to_status($result) : null;
    }

    public function all(): array
    {
        $results = $this->db->get_results("SELECT * FROM {$this->table} ORDER BY batch ASC, id ASC");

        return array_map(self::to_status(...), $results);
    }

    public function by_status(string $status): array
    {
        $results = $this->db->get_results(
            "SELECT * FROM {$this->table} WHERE status = :status ORDER BY batch ASC, id ASC",
            ['status' => $status]
        );

        return array_map(self::to_status(...), $results);
    }

    public function history(): array
    {
        $history = [];
        foreach ($this->db->get_results("SELECT * FROM {$this->table} ORDER BY batch ASC, id ASC") as $result) {
            $batch = (int) $result->batch;
            $history[$batch] ??= ['batch' => $batch, 'migrations' => []];
            $history[$batch]['migrations'][] = self::to_entry($result);
        }

        return array_values($history);
    }

    public function batch(int $batch): array
    {
        $results = $this->db->get_results(
            "SELECT * FROM {$this->table} WHERE batch = :batch ORDER BY id ASC",
            ['batch' => $batch]
        );

        if (empty($results)) {
            throw new \RuntimeException("Batch {$batch} bulunamadı.");
        }

        $migrations = array_map(self::to_entry(...), array_values($results));

        return ['batch' => $batch, 'migration_count' => count($migrations), 'migrations' => $migrations];
    }

    /** @return array<string, int> */
    public function status_counts(): array
    {
        $counts = ['pending' => 0, 'completed' => 0, 'failed' => 0, 'rolled_back' => 0];
        foreach ($this->db->get_results("SELECT status, COUNT(*) as count FROM {$this->table} GROUP BY status") as $row) {
            $counts[$row->status] = (int) $row->count;
        }

        return $counts;
    }

    /** Batch içi satır: batch numarası dışarıda verildiği için tekrarlanmaz */
    private static function to_entry(object $result): array
    {
        $entry = self::to_status($result);
        unset($entry['batch']);

        return $entry;
    }

    private static function to_status(object $result): array
    {
        $row = get_object_vars($result);

        return [
            'migration_name' => $row['migration_name'],
            'status' => $row['status'],
            'batch' => (int) $row['batch'],
            'executed_at' => $row['executed_at'],
            'rolled_back_at' => $row['rolled_back_at'],
            'rolled_back_by' => $row['rolled_back_by'],
            'rollback_batch' => $row['rollback_batch'] ? (int) $row['rollback_batch'] : null,
            'duration' => $row['duration'] ? (float) $row['duration'] : null,
            'error_message' => $row['error_message'],
        ];
    }
}
