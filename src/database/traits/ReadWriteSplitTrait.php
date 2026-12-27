<?php

namespace nsql\database\traits;

use nsql\database\Config;
use nsql\database\exceptions\ConnectionException;
use nsql\database\exceptions\QueryException;
use nsql\database\logging\Logger;
use nsql\database\routing\ReadWriteRouter;
use PDOStatement;

/**
 * Okuma sorgularını replica'ya, yazma ve transaction'ı primary'ye yönlendirir.
 *
 * Replica ayrı bir nsql örneğidir (kendi havuzu ve statement cache'i); query cache, olay
 * dinleyicileri, logger ve hata modeli primary'de kalır. Primary'de kalan durumlar:
 * - transaction içindeki tüm sorgular,
 * - kilitli okumalar (FOR UPDATE, FOR SHARE, LOCK IN SHARE MODE),
 * - READ_WRITE_STICKY=true (varsayılan) iken bu örnekte bir yazma yapıldıktan sonraki okumalar
 *   (replikasyon gecikmesinde kendi yazdığını okuyamama sorununa karşı).
 * Replica'ya bağlanılamazsa veya bağlantı çalışma sırasında kopup yeniden kurulamazsa WARNING
 * loglanır, ayrım kapatılır ve okuma primary'de tekrarlanır; set_read_replica() ile yeniden açılır.
 */
trait ReadWriteSplitTrait
{
    private ?self $reader = null;
    private bool $is_reader = false;
    private ?ReadWriteRouter $router = null;

    /**
     * Replica ayarı. Anahtarlar: host (string veya liste; birden fazlaysa rastgele seçilir),
     * port, user, pass, db — verilmeyenler primary'den alınır. null = ayrımı kapat.
     *
     * @param array<string, mixed>|null $config
     */
    public function set_read_replica(?array $config): static
    {
        $this->router()->configure($config);
        $this->drop_reader();

        return $this;
    }

    /**
     * Sonraki okumaları primary'ye sabitler (true) veya replica yönlendirmesini yeniden açar (false).
     */
    public function stick_to_primary(bool $enabled = true): static
    {
        $this->router()->pin($enabled);

        return $this;
    }

    public function uses_read_replica(): bool
    {
        return $this->resolve_read_config() !== null;
    }

    private function router(): ReadWriteRouter
    {
        return $this->router ??= new ReadWriteRouter();
    }

    private function should_use_reader(string $sql): bool
    {
        $pinned = $this->router()->prefers_primary(
            fn (): float => (float) $this->setting('read_write_sticky_seconds', Config::read_write_sticky_seconds)
        );
        if ($this->is_reader || $pinned || $this->get_transaction_level() > 0) {
            return false;
        }
        if (! self::is_read_query($sql) || $this->resolve_read_config() === null) {
            return false;
        }

        return $this->reader() !== null;
    }

    private static function is_read_query(string $sql): bool
    {
        return ReadWriteRouter::is_read_query($sql);
    }

    /**
     * Primary'de çalışan yazma sorgusundan sonra sticky moda geçer.
     */
    private function note_primary_query(string $sql): void
    {
        if ($this->is_reader || self::is_read_query($sql)) {
            return;
        }
        if ((bool) $this->setting('read_write_sticky', Config::read_write_sticky) && $this->resolve_read_config() !== null) {
            $this->router()->wrote();
        }
    }

    /**
     * Sorguyu replica'da çalıştırır; hata durumu ve son sorgu bilgisi primary'ye aktarılır.
     */
    private function execute_on_reader(string $sql, array $params, ?int $fetch_mode, mixed ...$fetch_mode_args): PDOStatement|false
    {
        $reader = $this->reader();
        assert($reader !== null);
        $this->sync_reader($reader);

        $this->last_query = $sql;
        $this->last_params = $params;
        try {
            $stmt = $this->bypass_statement_cache
                ? $reader->execute_query_uncached($sql, $params, $fetch_mode, ...$fetch_mode_args)
                : $reader->execute_query($sql, $params, $fetch_mode, ...$fetch_mode_args);
        } catch (ConnectionException $e) {
            return $this->fall_back_to_primary($e, $sql, $params, $fetch_mode, ...$fetch_mode_args);
        } catch (QueryException $e) {
            if (! self::reader_connection_lost($reader)) {
                $this->copy_reader_error($reader);

                throw $e;
            }

            return $this->fall_back_to_primary($e, $sql, $params, $fetch_mode, ...$fetch_mode_args);
        }

        if ($stmt === false && self::reader_connection_lost($reader)) {
            return $this->fall_back_to_primary($reader->last_pdo_exception, $sql, $params, $fetch_mode, ...$fetch_mode_args);
        }
        $this->copy_reader_error($reader);

        return $stmt;
    }

    private function copy_reader_error(self $reader): void
    {
        $this->last_error = $reader->last_error;
        $this->last_pdo_exception = $reader->last_pdo_exception;
    }

    /**
     * Replica bağlantısı koptu ve yeniden kurulamadı mı? (reader kendi içinde okuma sorgusunu
     * RETRY sınırı kadar yeniden bağlanarak dener; buraya ulaşan hata kalıcıdır.)
     */
    private static function reader_connection_lost(self $reader): bool
    {
        return $reader->last_pdo_exception !== null && self::is_connection_lost_error($reader->last_pdo_exception);
    }

    /**
     * Replica kullanılamıyor: reader bırakılır, ayrım kapatılır ve okuma primary'de tekrarlanır
     * (okuma sorgusu olduğu için tekrar güvenli). set_read_replica() ile yeniden açılabilir (#105).
     */
    private function fall_back_to_primary(?\Throwable $cause, string $sql, array $params, ?int $fetch_mode, mixed ...$fetch_mode_args): PDOStatement|false
    {
        $this->log_error(
            'Okuma replica\'sı kullanılamıyor; okuma/yazma ayrımı kapatıldı, sorgular primary\'de çalışıyor: '
            . ($cause?->getMessage() ?? 'bağlantı koptu'),
            [],
            Logger::WARNING
        );
        $this->drop_reader();
        $this->router()->disable();

        return $this->bypass_statement_cache
            ? $this->execute_query_uncached($sql, $params, $fetch_mode, ...$fetch_mode_args)
            : $this->execute_query($sql, $params, $fetch_mode, ...$fetch_mode_args);
    }

    private function sync_reader(self $reader): void
    {
        $reader->query_listeners = $this->query_listeners;
        $reader->psr_logger = $this->psr_logger;
        $reader->throw_on_error = $this->throw_on_error();
        $reader->debug_mode = $this->debug_mode;
    }

    private function reader(): ?self
    {
        if ($this->reader !== null) {
            return $this->reader;
        }

        $config = $this->resolve_read_config();
        if ($config === null) {
            return null;
        }

        $hosts = (array) ($config['host'] ?? $this->connection_args['host']);
        $host = (string) $hosts[array_rand($hosts)];
        $args = $this->connection_args;

        try {
            $reader = new self(
                host: $host,
                db: (string) ($config['db'] ?? $args['db']),
                user: (string) ($config['user'] ?? $args['user']),
                pass: (string) ($config['pass'] ?? $args['pass']),
                charset: $args['charset'],
                debug: $this->debug_mode,
                driver: $args['driver'],
                port: isset($config['port']) ? (int) $config['port'] : $args['port'],
                options: $this->options,
                dsn_params: $this->dsn_params
            );
        } catch (\Throwable $e) {
            $this->log_error('Okuma replica\'sına bağlanılamadı; sorgular primary\'de çalışıyor: ' . $e->getMessage(), [], Logger::WARNING);
            $this->router()->disable();

            return null;
        }

        $reader->is_reader = true;
        $reader->query_cache()->enabled = false;
        $reader->query_cache()->store = null;

        return $this->reader = $reader;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolve_read_config(): ?array
    {
        if ($this->is_reader) {
            return null;
        }

        return $this->router()->config(fn (string $message) => $this->log_error($message, [], Logger::WARNING));
    }

    private function drop_reader(): void
    {
        if ($this->reader !== null) {
            $this->reader->disconnect();
            $this->reader = null;
        }
    }
}
