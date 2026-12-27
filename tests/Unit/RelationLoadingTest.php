<?php

namespace Tests\Unit;

use nsql\database\Nsql;
use nsql\database\orm\Model;
use nsql\database\orm\RelationLoader;
use nsql\database\QueryBuilder;
use PHPUnit\Framework\TestCase;

class TenantNote extends Model
{
    protected string $table = 'rl_notes';
    protected bool $timestamps = false;

    public function query(): QueryBuilder
    {
        return parent::query()->constrain(fn (QueryBuilder $q) => $q->where('tenant_id', '=', 1));
    }
}

class TenantOwner extends Model
{
    protected string $table = 'rl_owners';
    protected bool $timestamps = false;

    /** @return list<TenantNote> */
    public function notes(): array
    {
        return $this->has_many(TenantNote::class, 'owner_id', scope: fn ($q) => $q->order_by('id'));
    }
}

class RelationLoadingTest extends TestCase
{
    private Nsql $db;

    protected function setUp(): void
    {
        $this->db = new Nsql(db: ':memory:', driver: 'sqlite');
        $this->db->query('CREATE TABLE IF NOT EXISTS rl_owners (id INTEGER PRIMARY KEY, name TEXT)');
        $this->db->query('CREATE TABLE IF NOT EXISTS rl_notes (id INTEGER PRIMARY KEY, owner_id INTEGER, tenant_id INTEGER)');
        $this->db->query('DELETE FROM rl_owners');
        $this->db->query('DELETE FROM rl_notes');
        $this->db->query("INSERT INTO rl_owners (id, name) VALUES (1, 'a'), (2, 'b')");
        $this->db->query('INSERT INTO rl_notes (id, owner_id, tenant_id) VALUES (1, 1, 1), (2, 1, 2), (3, 2, 2), (4, 2, 1)');
    }

    public function test_eager_load_goes_through_overridden_query(): void
    {
        $owners = TenantOwner::get(fn ($q) => $q->order_by('id'), $this->db, with: ['notes']);

        $ids = array_map(
            static fn (TenantOwner $owner): array => array_map(
                static fn (TenantNote $note): int => (int) $note->get_raw_attribute('id'),
                $owner->notes
            ),
            $owners
        );
        $this->assertSame([[1], [4]], $ids);
    }

    public function test_loader_groups_rows_by_key_through_model_query(): void
    {
        $groups = RelationLoader::fetch_grouped(new TenantNote($this->db), 'owner_id', [1, 2], null);

        $this->assertSame([1, 2], array_keys($groups));
        $this->assertCount(1, $groups[1]);
        $this->assertSame(4, (int) $groups[2][0]->id);
    }

    public function test_loader_without_keys_runs_no_query(): void
    {
        $queries = 0;
        $this->db->on_query(function () use (&$queries): void {
            $queries++;
        });

        $this->assertSame([], RelationLoader::fetch_grouped(new TenantNote($this->db), 'owner_id', [], null));
        $this->assertSame(0, $queries);
    }
}
