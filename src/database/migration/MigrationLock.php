<?php

namespace nsql\database\migration;

use nsql\database\Config;
use nsql\database\exceptions\MigrationException;
use nsql\database\Nsql;

/**
 * Eşzamanlı migrate/rollback kilidi (#87): MySQL GET_LOCK, PostgreSQL advisory lock, SQLite veritabanı
 * dosyasına bağlı dosya kilidi. Kilit bağlantı (oturum) düzeyindedir; süreç ölürse veritabanı bırakır.
 *
 * @internal
 */
final class MigrationLock
{
    /** İç içe kilitli çağrılar (rollback() → rollback_batch()) kilidi bir kez alır */
    private int $depth = 0;
    /** @var resource|null SQLite kilit dosyası */
    private $lock_file = null;
    private string $table = '';
    private string $lock_name = '';

    public function __construct(private readonly Nsql $db)
    {
    }

    /**
     * @template T
     * @param string $table migrations tablosu; kilit adı bundan türetilir
     * @param callable(): T $fn
     * @return T
     */
    public function run(string $table, callable $fn): mixed
    {
        if ($this->depth > 0) {
            $this->depth++;
            try {
                return $fn();
            } finally {
                $this->depth--;
            }
        }

        $this->table = $table;
        // MySQL kilit adı en fazla 64 karakter
        $this->lock_name = substr('nsql_migrations_' . $table, 0, 64);
        $this->acquire_lock();
        $this->depth = 1;
        try {
            return $fn();
        } finally {
            $this->depth = 0;
            $this->release_lock();
        }
    }

    private function acquire_lock(): void
    {
        $timeout = max(0, (int) Config::get('migration_lock_timeout', Config::migration_lock_timeout));
        $lock_name = $this->lock_name;
        $pdo = $this->db->get_pdo() ?? throw new MigrationException('Migration kilidi için veritabanı bağlantısı yok.');
        $deadline = microtime(true) + $timeout;

        $acquired = match ($this->db->get_driver_name()) {
            'mysql' => (function () use ($pdo, $timeout, $lock_name): bool {
                $stmt = $pdo->prepare('SELECT GET_LOCK(?, ?)');
                $stmt->execute([$lock_name, $timeout]);
                $result = $stmt->fetchColumn();
                $stmt->closeCursor();

                return (int) $result === 1;
            })(),
            'pgsql' => self::poll($deadline, function () use ($pdo, $lock_name): bool {
                $stmt = $pdo->prepare('SELECT pg_try_advisory_lock(hashtext(?))');
                $stmt->execute([$lock_name]);
                $result = $stmt->fetchColumn();
                $stmt->closeCursor();

                return $result === true || $result === 't' || $result === 1 || $result === '1';
            }),
            default => $this->acquire_file_lock($pdo, $deadline),
        };

        if (! $acquired) {
            throw new MigrationException(
                "Migration kilidi {$timeout} sn içinde alınamadı; başka bir migrate/rollback çalışıyor olabilir "
                . '(MIGRATION_LOCK_TIMEOUT).'
            );
        }
    }

    private function release_lock(): void
    {
        $lock_name = $this->lock_name;
        $pdo = $this->db->get_pdo();
        try {
            match ($this->db->get_driver_name()) {
                'mysql' => $pdo?->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock_name]),
                'pgsql' => $pdo?->prepare('SELECT pg_advisory_unlock(hashtext(?))')->execute([$lock_name]),
                default => null,
            };
        } catch (\PDOException) {
            // Bağlantı koptuysa sunucu kilidi zaten bıraktı
        } finally {
            if (is_resource($this->lock_file)) {
                flock($this->lock_file, LOCK_UN);
                fclose($this->lock_file);
            }
            $this->lock_file = null;
        }
    }

    /**
     * SQLite: aynı makinedeki süreçler arası dosya kilidi (veritabanı dosya yoluna göre).
     */
    private function acquire_file_lock(\PDO $pdo, float $deadline): bool
    {
        $stmt = $pdo->query("SELECT file FROM pragma_database_list WHERE name = 'main'");
        $file = $stmt !== false ? (string) $stmt->fetchColumn() : '';
        $key = hash('sha256', ($file !== '' ? $file : 'memory:' . spl_object_id($pdo)) . "\0" . $this->table);
        $handle = fopen(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nsql_migrations_' . substr($key, 0, 16) . '.lock', 'c');
        if ($handle === false) {
            return false;
        }

        if (! self::poll($deadline, static fn (): bool => flock($handle, LOCK_EX | LOCK_NB))) {
            fclose($handle);

            return false;
        }
        $this->lock_file = $handle;

        return true;
    }

    /**
     * @param callable(): bool $attempt
     */
    private static function poll(float $deadline, callable $attempt): bool
    {
        while (true) {
            if ($attempt()) {
                return true;
            }
            if (microtime(true) >= $deadline) {
                return false;
            }
            usleep(200_000);
        }
    }
}
