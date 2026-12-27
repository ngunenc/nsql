<?php

namespace Tests\Unit;

use nsql\database\Nsql;
use nsql\database\routing\ReadWriteRouter;
use PHPUnit\Framework\TestCase;

class ReadWriteRouterTest extends TestCase
{
    private const SECRET = 'replica-gizli-parola';

    private static function no_warning(): \Closure
    {
        return static function (string $message): void {
            self::fail($message);
        };
    }

    private static function no_expiry(): \Closure
    {
        return static fn (): float => 0.0;
    }

    public function test_configured_replica_and_disable(): void
    {
        $router = new ReadWriteRouter();
        $router->configure(['host' => 'replica']);
        $this->assertSame(['host' => 'replica'], $router->config(self::no_warning()));

        $router->disable();
        $this->assertNull($router->config(self::no_warning()));
    }

    public function test_write_pins_primary_until_seconds_pass(): void
    {
        $router = new ReadWriteRouter();
        $this->assertFalse($router->prefers_primary(self::no_expiry()));

        $router->wrote();
        $this->assertTrue($router->prefers_primary(static fn (): float => 60.0));
        $this->assertTrue($router->prefers_primary(self::no_expiry()), '0: süresiz');

        usleep(2000);
        $this->assertFalse($router->prefers_primary(static fn (): float => 0.001));
    }

    public function test_manual_pin_never_expires(): void
    {
        $router = new ReadWriteRouter();
        $router->pin(true);
        usleep(2000);
        $this->assertTrue($router->prefers_primary(static fn (): float => 0.001));

        $router->pin(false);
        $this->assertFalse($router->prefers_primary(self::no_expiry()));
    }

    public function test_dump_masks_replica_password(): void
    {
        $db = new Nsql(db: ':memory:', driver: 'sqlite');
        $db->set_read_replica(['host' => 'replica', 'pass' => self::SECRET]);

        $this->assertStringNotContainsString(self::SECRET, print_r($db, true));
    }

    public function test_clone_has_its_own_routing_state(): void
    {
        $db = new Nsql(db: ':memory:', driver: 'sqlite');
        $db->set_read_replica(['host' => 'replica']);
        $clone = clone $db;
        $clone->set_read_replica(null);

        $this->assertTrue($db->uses_read_replica());
        $this->assertFalse($clone->uses_read_replica());
    }
}
