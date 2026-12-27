<?php

namespace nsql\database\monitoring;

use nsql\database\events\QueryEvent;
use nsql\database\sql\SensitiveDataFilter;
use OpenTelemetry\API\Common\Time\Clock;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerInterface;

/**
 * Her sorgu için bir CLIENT span'i üretir (OpenTelemetry veritabanı semantic conventions).
 *
 *     $db->on_query(new OpenTelemetryListener($tracer));
 *
 * `open-telemetry/api` paketi gerekir. Parametreler gönderilmez; sorgu metnindeki değerler, sayılar ve
 * yorumlar maskelenir. Dinleyicinin kendi hatası sorgu çağrısına yayılmaz, error_log'a yazılır.
 */
final class OpenTelemetryListener
{
    private const SYSTEMS = ['mysql' => 'mysql', 'pgsql' => 'postgresql', 'sqlite' => 'sqlite'];

    public function __construct(private TracerInterface $tracer)
    {
    }

    public function __invoke(QueryEvent $event): void
    {
        try {
            $this->record($event);
        } catch (\Throwable $e) {
            // Mesaj yazılmaz: dışa aktarıcı hataları adres ya da kimlik bilgisi içerebilir
            error_log('nsql: OpenTelemetry span kaydedilemedi (' . $e::class . ')');
        }
    }

    private function record(QueryEvent $event): void
    {
        // Olay sorgu bittikten sonra gelir: başlangıç, süre kadar geri alınır
        $end = Clock::getDefault()->now();
        $start = $end - (int) round($event->duration_ms * 1e6);

        $system = self::SYSTEMS[$event->driver] ?? 'other_sql';
        $text = self::mask($event->sql, $event->driver);
        $summary = self::summary($text);
        $attributes = ['db.system.name' => $system, 'db.query.text' => $text];
        if ($summary !== null) {
            $attributes['db.query.summary'] = $summary;
        }

        $error = $event->error;
        if ($error !== null) {
            $attributes['error.type'] = $error::class;
            $code = self::status_code($error, $event->driver);
            if ($code !== '') {
                $attributes['db.response.status_code'] = $code;
            }
        }

        $span = $this->tracer->spanBuilder($summary ?? $system)
            ->setSpanKind(SpanKind::KIND_CLIENT)
            ->setStartTimestamp($start)
            ->setAttributes($attributes)
            ->startSpan();
        if ($error !== null) {
            // Sürücü mesajı ve yığın izi veri taşıyabildiğinden gönderilmez (recordException() kullanılmaz)
            $span->setStatus(StatusCode::STATUS_ERROR);
        }
        $span->end($end);
    }

    /** MySQL ve SQLite'ta sürücünün kendi hata kodu, PostgreSQL'de SQLSTATE */
    private static function status_code(\Throwable $error, string $driver): string
    {
        if ($driver !== 'pgsql' && $error instanceof \PDOException && isset($error->errorInfo[1])) {
            return (string) $error->errorInfo[1];
        }
        $code = (string) $error->getCode();

        return $code === '0' ? '' : $code;
    }

    /**
     * PostgreSQL'de çift tırnak her zaman tanımlayıcıdır ve korunur; MySQL ve SQLite'ta metin değeri
     * olabildiğinden maskelenir. SQLite'ta yalnızca tablo adı konumundaki (FROM, JOIN, INTO, UPDATE, TABLE)
     * çift tırnaklı ad korunur; `IS DISTINCT FROM "…"` bir değer olabileceğinden hariçtir.
     */
    private static function mask(string $sql, string $driver): string
    {
        if ($driver === 'mysql') {
            return SensitiveDataFilter::mask_sql_for_audit($sql);
        }
        $identifiers = $driver === 'pgsql'
            ? preg_replace('/"([A-Za-z_]\w*+)"/', '`$1`', $sql)
            : preg_replace_callback(
                '/(?<value>\bDISTINCT\s+FROM\s+"[^"]*+")|(?<keyword>\b(?:FROM|JOIN|INTO|UPDATE|TABLE)\s+)"(?<name>[A-Za-z_]\w*+)"/i',
                fn (array $m): string => $m['value'] !== '' ? $m[0] : "{$m['keyword']}`{$m['name']}`",
                $sql
            );
        $masked = SensitiveDataFilter::mask_sql_for_audit((string) $identifiers);

        return (string) preg_replace('/`([A-Za-z_]\w*+)`/', '"$1"', $masked);
    }

    /**
     * Düşük çeşitlilikli span adı: işlem ve (bulunabiliyorsa) ilk tablo
     *
     * @return non-empty-string|null
     */
    private static function summary(string $masked_sql): ?string
    {
        if (preg_match('/^\s*(SELECT|INSERT|UPDATE|DELETE|REPLACE|CREATE|ALTER|DROP)\b/i', $masked_sql, $verb) !== 1) {
            return null;
        }
        $target = preg_match('/\b(?:FROM|INTO|UPDATE|TABLE(?:\s+IF(?:\s+NOT)?\s+EXISTS)?)\s+[`"]?([A-Za-z_][\w.]{0,127})/i', $masked_sql, $m) === 1
            ? ' ' . $m[1]
            : '';

        return $verb[1] . $target;
    }
}
