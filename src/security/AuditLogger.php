<?php

namespace nsql\security;

use nsql\database\security\SensitiveDataFilter;
use nsql\database\Config;
use nsql\database\traits\LogPathTrait;

class AuditLogger
{
    use LogPathTrait;

    private string $log_file;

    public function __construct(?string $log_file = null)
    {
        $default = Config::get('audit_log_file', 'audit_log.txt');
        $this->log_file = $this->resolve_log_path($log_file ?? (string)$default);
        $this->ensure_log_directory(dirname($this->log_file));
    }

    /**
     * Güvenlik olayını loglar
     */
    public function log_security_event(
        string $event_type,
        string $description,
        array $context = [],
        string $severity = 'info'
    ): void {
        $log_entry = [
            'timestamp' => date('Y-m-d H:i:s'),
            'event_type' => $event_type,
            'severity' => $severity,
            'description' => $description,
            'ip_address' => SecurityManager::get_client_ip(),
            'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? 'unknown',
            // Ham session ID log'a yazılmaz (log sızarsa oturum ele geçirilir); ilişkilendirme için özet yeter
            'session_id' => self::session_reference(),
            'context' => $this->sanitize_sensitive_data($context),
        ];

        $this->write_log($log_entry);
    }

    /**
     * Oturumu log satırları arasında ilişkilendirmek için ID'nin kısa özeti.
     */
    private static function session_reference(): string
    {
        $id = session_id();

        return $id === '' || $id === false ? 'no_session' : 'sha256:' . substr(hash('sha256', $id), 0, 16);
    }

    /**
     * Rate limit ihlallerini loglar
     */
    public function log_rate_limit_violation(
        string $identifier,
        string $request_type,
        array $context = []
    ): void {
        $this->log_security_event(
            'rate_limit_violation',
            "Rate limit aşıldı: $identifier ($request_type)",
            $context,
            'warning'
        );
    }

    /**
     * Session güvenlik olaylarını loglar
     */
    public function log_session_event(
        string $event_type,
        array $context = []
    ): void {
        $descriptions = [
            'session_start' => 'Yeni oturum başlatıldı',
            'session_destroy' => 'Oturum sonlandırıldı',
            'session_hijacking_attempt' => 'Oturum çalma girişimi tespit edildi',
            'session_expired' => 'Oturum süresi doldu',
            'session_regenerate' => 'Oturum ID yenilendi',
        ];

        $severity = ($event_type === 'session_hijacking_attempt') ? 'critical' : 'info';

        $this->log_security_event(
            $event_type,
            $descriptions[$event_type] ?? 'Oturum olayı',
            $context,
            $severity
        );
    }

    /**
     * SQL injection denemelerini loglar
     */
    public function log_sql_injection_attempt(
        string $query,
        array $params = [],
        string $error = ''
    ): void {
        $this->log_security_event(
            'sql_injection_attempt',
            'SQL injection girişimi tespit edildi',
            [
                // Sorguya gömülü değerler (parola, e-posta) ve sürücü mesajındaki veriler log'a yazılmaz
                'query' => SensitiveDataFilter::mask_sql_for_audit($query),
                'parameters' => $this->sanitize_sensitive_data(SensitiveDataFilter::mask_params($query, $params)),
                'error' => SensitiveDataFilter::mask_error_for_audit($error),
            ],
            'critical'
        );
    }

    /**
     * Hassas veri erişim denemelerini loglar
     */
    public function log_sensitive_data_access(
        string $table,
        string $column,
        string $action,
        array $context = []
    ): void {
        $this->log_security_event(
            'sensitive_data_access',
            "Hassas veri erişimi: $table.$column ($action)",
            $context,
            'warning'
        );
    }

    /**
     * Bağlantı havuzu olaylarını loglar
     */
    public function log_pool_event(
        string $event_type,
        array $stats = []
    ): void {
        $this->log_security_event(
            'connection_pool_' . $event_type,
            "Bağlantı havuzu olayı: $event_type",
            $stats,
            'info'
        );
    }

    /**
     * Hassas verileri temizler
     */
    private function sanitize_sensitive_data(array $data): array
    {
        return SensitiveDataFilter::mask_array($data);
    }

    /**
     * Log dosyasına yazar (rota + rotasyon)
     */
    private function write_log(array $log_entry): void
    {
        // Metin alanları kullanıcı kontrolünde olabilir (identifier, User-Agent): satır sonu ve kontrol
        // karakterleri kaçırılır, aksi halde sahte log satırı üretilebilir (log injection)
        $log_line = sprintf(
            "[%s] [%s] [%s] %s | IP: %s | UA: %s | SID: %s | %s\n",
            $log_entry['timestamp'],
            self::single_line(strtoupper((string) $log_entry['severity'])),
            self::single_line((string) $log_entry['event_type']),
            self::single_line((string) $log_entry['description']),
            self::single_line((string) $log_entry['ip_address']),
            self::single_line(substr((string) $log_entry['user_agent'], 0, 150)),
            self::single_line((string) $log_entry['session_id']),
            json_encode($log_entry['context'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)
        );

        $this->rotate_if_needed($this->log_file);

        $result = $this->append_log_line($this->log_file, $log_line);

        if ($result === false) {
            error_log("Audit log yazma hatası: " . (error_get_last()['message'] ?? 'unknown'));
        }
    }

    /**
     * `\r`, `\n`, `\t` ve diğer kontrol karakterlerini görünür kaçış dizilerine çevirir.
     */
    private static function single_line(string $value): string
    {
        return (string) preg_replace_callback(
            '/[\x00-\x1F\x7F]/',
            static fn (array $m): string => match ($m[0]) {
                "\r" => '\r',
                "\n" => '\n',
                "\t" => '\t',
                default => sprintf('\x%02X', ord($m[0])),
            },
            $value
        );
    }

    // Log yolu metodları: LogPathTrait

    private function rotate_if_needed(string $file): void
    {
        $max = (int)Config::get('log_max_size', 1048576); // 1MB varsayılan
        if ($max <= 0) {
            // Boş / geçersiz ayar her yazımda döndürmeye yol açmasın
            $max = 1048576;
        }
        if (is_file($file) && filesize($file) > $max) {
            $rotated = $file . '.' . date('Ymd_His');
            @rename($file, $rotated);
            $this->cleanup_rotated($file);
        }
    }

    /**
     * Döndürülmüş dosyalardan LOG_MAX_FILES (varsayılan 10) en yenisi kalır; disk dolmaz.
     */
    private function cleanup_rotated(string $file): void
    {
        $keep = max(1, (int) Config::get('log_max_files', 10));
        $rotated = glob($file . '.*') ?: [];
        if (count($rotated) <= $keep) {
            return;
        }

        // Ad sonu tarih damgası (Ymd_His) olduğundan ters alfabetik sıra = yeniden eskiye
        rsort($rotated, SORT_STRING);
        foreach (array_slice($rotated, $keep) as $old) {
            @unlink($old);
        }
    }
}
