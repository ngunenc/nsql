<?php

namespace Tests\Integration;

use Tests\Support\DatabaseTestCase;
use nsql\database\Nsql;

class SecurityIntegrationTest extends DatabaseTestCase
{
    public function testSQLInjectionProtection()
    {
        // SQL injection denemesi
        $maliciousInput = "'; DROP TABLE test_table; --";

        $id = $this->db->insert(
            "INSERT INTO test_table (name) VALUES (:name)",
            ['name' => $maliciousInput]
        );

        $this->assertTrue($id > 0);

        // Tablonun hala var olduğunu kontrol et
        $result = $this->db->get_results("SELECT COUNT(*) as count FROM test_table");
        $this->assertNotEmpty($result);

        // Kaydın güvenli şekilde eklendiğini kontrol et
        $row = $this->db->get_row(
            "SELECT * FROM test_table WHERE id = :id",
            ['id' => $id]
        );
        $this->assertNotNull($row);
        $this->assertEquals($maliciousInput, $row->name);
    }
}
