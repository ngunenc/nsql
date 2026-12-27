<?php

namespace Tests\Portable;

use ArrayObject;
use nsql\database\events\QueryEvent;
use nsql\database\exceptions\QueryException;
use nsql\database\monitoring\OpenTelemetryListener;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use Tests\Support\PortableTestCase;

/**
 * 4.7: her sorgu bir CLIENT span'i olur; sorgu verisi süreç dışına çıkmaz.
 */
class OpenTelemetryListenerTest extends PortableTestCase
{
    private ArrayObject $spans;
    private OpenTelemetryListener $listener;

    protected function setUp(): void
    {
        parent::setUp();
        $this->spans = new ArrayObject();
        $provider = new TracerProvider(new SimpleSpanProcessor(new InMemoryExporter($this->spans)));
        $this->listener = new OpenTelemetryListener($provider->getTracer('test'));
        $this->create_table('p_otel', ['name VARCHAR(50) NOT NULL', 'age INT NULL']);
    }

    private function only_span(): ImmutableSpan
    {
        $this->assertCount(1, $this->spans);

        return $this->spans[0];
    }

    /** Span'in dışarı aktarılan tüm metni */
    private function exported(ImmutableSpan $span): string
    {
        return json_encode([
            $span->getName(),
            $span->getAttributes()->toArray(),
            $span->getStatus()->getDescription(),
            count($span->getEvents()),
        ], JSON_THROW_ON_ERROR);
    }

    public function test_query_becomes_client_span_without_data(): void
    {
        $duration = 0.0;
        $this->db->on_query(function (QueryEvent $e) use (&$duration): void {
            $duration = $e->duration_ms;
        });
        $this->db->on_query($this->listener);

        $this->db->get_results(
            "SELECT name FROM p_otel WHERE name = 'gizli@x.com' AND age > 4242 AND name <> :n /* not: parola */",
            ['n' => 'param-degeri']
        );

        $span = $this->only_span();
        $this->assertSame(SpanKind::KIND_CLIENT, $span->getKind());
        $this->assertSame('SELECT p_otel', $span->getName());
        $attributes = $span->getAttributes()->toArray();
        $this->assertSame(
            ['mysql' => 'mysql', 'pgsql' => 'postgresql', 'sqlite' => 'sqlite'][self::driver()],
            $attributes['db.system.name']
        );
        $this->assertSame('SELECT p_otel', $attributes['db.query.summary']);
        $this->assertStringContainsString('FROM p_otel WHERE name = ', $attributes['db.query.text']);
        foreach (['gizli', '4242', 'parola', 'param-degeri'] as $secret) {
            $this->assertStringNotContainsString($secret, $this->exported($span));
        }
        $this->assertSame(StatusCode::STATUS_UNSET, $span->getStatus()->getCode());
        // Span, olay sorgudan sonra geldiği halde sorgunun süresini kaplar
        $this->assertEqualsWithDelta($duration, ($span->getEndEpochNanos() - $span->getStartEpochNanos()) / 1e6, 0.001);
    }

    public function test_failed_query_marks_span_without_leaking_values(): void
    {
        $this->db->on_query($this->listener);

        try {
            $this->db->insert('INSERT INTO p_otel (name, yok) VALUES (?, ?)', ['gizli', 1]);
        } catch (QueryException) {
            // bazı yapılandırmalarda insert() false döner
        }

        $span = $this->only_span();
        $this->assertSame('INSERT p_otel', $span->getName());
        $this->assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        $attributes = $span->getAttributes()->toArray();
        $this->assertSame(\PDOException::class, $attributes['error.type']);
        $this->assertSame(
            ['mysql' => '1054', 'pgsql' => '42703', 'sqlite' => '1'][self::driver()],
            $attributes['db.response.status_code']
        );
        // Sürücü mesajı veri taşıyabilir (ör. PostgreSQL ifade indeksi ihlali): hiç gönderilmez
        $this->assertSame('', $span->getStatus()->getDescription());
        $this->assertStringNotContainsString('gizli', $this->exported($span));
    }

    public function test_query_builder_keeps_table_name(): void
    {
        $this->db->on_query($this->listener);

        $this->db->table('p_otel')->where('age', '=', 1)->get();

        $this->assertSame('SELECT p_otel', $this->only_span()->getName());
    }

    public function test_quoted_value_after_distinct_from_is_still_masked(): void
    {
        ($this->listener)(new QueryEvent(
            'SELECT 1 FROM "users" WHERE a IS DISTINCT FROM "gizli" AND b IS NOT DISTINCT  FROM "sir"',
            [],
            1.0,
            null,
            true,
            null,
            'sqlite'
        ));

        $exported = $this->exported($this->only_span());
        $this->assertStringNotContainsString('gizli', $exported);
        $this->assertStringNotContainsString('sir', $exported);
        $this->assertSame('SELECT users', $this->only_span()->getName());
    }

    public function test_quoted_text_is_masked_by_dialect(): void
    {
        $emit = fn (string $driver, string $sql) => ($this->listener)(
            new QueryEvent($sql, [], 1.0, null, true, null, $driver)
        );
        $emit('pgsql', 'SELECT "id" FROM "users" WHERE "name" = \'gizli "x"\'');
        $emit('mysql', 'UPDATE `users` SET name = "gizli" WHERE id = 7');
        $emit('sqlite', 'DELETE FROM users WHERE name = "gizli"');
        $emit('mysql', 'BİLİNMEYEN komut');

        $text = fn (int $i): string => $this->spans[$i]->getAttributes()->toArray()['db.query.text'];
        $this->assertSame('SELECT "id" FROM "users" WHERE "name" = \'***\'', $text(0));
        $this->assertSame('SELECT users', $this->spans[0]->getName());
        $this->assertSame('UPDATE `users` SET name = \'***\' WHERE id = \'***\'', $text(1));
        $this->assertSame('UPDATE users', $this->spans[1]->getName());
        $this->assertStringNotContainsString('gizli', $text(2));
        $this->assertSame('mysql', $this->spans[3]->getName());
        $this->assertArrayNotHasKey('db.query.summary', $this->spans[3]->getAttributes()->toArray());
    }

    public function test_listener_failure_does_not_break_the_query(): void
    {
        $tracer = $this->createStub(TracerInterface::class);
        $tracer->method('spanBuilder')->willThrowException(new \RuntimeException('izleme çöktü'));
        $this->db->on_query(new OpenTelemetryListener($tracer));
        $log = tempnam(sys_get_temp_dir(), 'otel');
        $previous = ini_set('error_log', $log);

        try {
            $this->assertSame([], $this->db->get_results('SELECT name FROM p_otel'));
            $this->assertStringContainsString('OpenTelemetry', (string) file_get_contents($log));
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($log);
        }
    }
}
