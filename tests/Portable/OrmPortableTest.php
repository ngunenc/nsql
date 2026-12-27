<?php

namespace Tests\Portable;

use nsql\database\Config;
use nsql\database\orm\Model;
use nsql\database\orm\ModelNotFoundException;
use nsql\database\orm\StaleModelException;
use Tests\Support\PortableTestCase;

class Author extends Model
{
    protected string $table = 'p_authors';
    protected array $fillable = ['name', 'settings', 'is_active', 'score', 'rating', 'born_at', 'joined_on'];
    protected array $casts = [
        'settings' => 'array',
        'is_active' => 'bool',
        'score' => 'int',
        'rating' => 'float',
        'born_at' => 'datetime',
        'joined_on' => 'date',
    ];

    /** @return list<Post> */
    public function posts(): array
    {
        return $this->has_many(Post::class, scope: fn ($q) => $q->order_by('id'));
    }

    public function profile(): ?Profile
    {
        return $this->has_one(Profile::class);
    }

    /** @return list<Tag> */
    public function tags(): array
    {
        return $this->belongs_to_many(Tag::class, scope: fn ($q) => $q->order_by('name'));
    }

    /** @return list<Tag> */
    public function first_tags(): array
    {
        return $this->belongs_to_many(Tag::class, scope: fn ($q) => $q->order_by('name')->limit(3));
    }

    /** OR içeren scope: yalnızca bu yazarın kayıtlarına uygulanmalı */
    /** @return list<Post> */
    public function featured_posts(): array
    {
        return $this->has_many(Post::class, scope: fn ($q) => $q->where('title', '=', 'ilk')->or_where('title', '=', 'başka')->order_by('id'));
    }
}

class Post extends Model
{
    protected string $table = 'p_posts';
    protected array $fillable = ['author_id', 'title'];
    protected bool $timestamps = false;
    protected bool $soft_deletes = true;

    public function author(): ?Author
    {
        return $this->belongs_to(Author::class);
    }
}

/** İş metodu (parametresiz, public) ilişki sanılıp `$model->ad` ile çalıştırılmamalı */
class Ledger extends Model
{
    protected string $table = 'p_authors';
    protected array $fillable = ['name'];

    public static int $closed = 0;

    public function close_account(): bool
    {
        self::$closed++;

        return $this->force_delete();
    }

    /** Dönüş tipi yok: ilişki sayılmaz */
    public function untyped()
    {
        return $this->has_many(Post::class, 'author_id');
    }

    /** @return list<Post> */
    public function posts(): array
    {
        return $this->has_many(Post::class, 'author_id');
    }
}

/** Açık liste: yalnızca listelenen metodlar ilişki */
class ListedAuthor extends Model
{
    protected string $table = 'p_authors';
    protected ?array $allowed_relations = ['posts'];

    /** @return list<Post> */
    public function posts(): array
    {
        return $this->has_many(Post::class, 'author_id');
    }

    /** @return list<Post> */
    public function drafts(): array
    {
        return $this->has_many(Post::class, 'author_id');
    }
}

class Profile extends Model
{
    protected string $table = 'p_profiles';
    protected array $guarded = ['id'];
    protected bool $timestamps = false;
}

class Tag extends Model
{
    protected string $table = 'p_tags';
    protected array $fillable = ['name'];
    protected bool $timestamps = false;
    protected bool $soft_deletes = true;

    /** @return list<Author> */
    public function authors(): array
    {
        return $this->belongs_to_many(Author::class, 'author_tag', scope: fn ($q) => $q->order_by('name'));
    }
}

/** Kendine referans: pivot anahtarları verilmeden ayırt edilemez */
class Person extends Model
{
    protected string $table = 'p_authors';

    public function friends(): array
    {
        return $this->belongs_to_many(Person::class);
    }
}

class BlogCategory extends Model
{
}

/** Olay kancaları ve optimistic locking (#113) */
class Article extends Model
{
    protected string $table = 'p_articles';
    protected array $fillable = ['title', 'slug', 'body'];
    protected bool $timestamps = false;
    protected bool $soft_deletes = true;
    protected ?string $lock_version_column = 'lock_version';

    /** @var list<string> */
    public array $events = [];
    public bool $block_delete = false;

    protected function on_saving(): ?bool
    {
        $this->events[] = 'saving';
        // Kanca attribute değiştirebilir
        $this->set_attribute('slug', strtolower(str_replace(' ', '-', (string) $this->get_attribute('title'))));

        return $this->get_attribute('title') === 'iptal' ? false : null;
    }

    protected function on_saved(): void
    {
        $this->events[] = 'saved';
    }

    protected function on_creating(): ?bool
    {
        $this->events[] = 'creating';

        return null;
    }

    protected function on_created(): void
    {
        $this->events[] = 'created';
    }

    protected function on_updating(): ?bool
    {
        $this->events[] = 'updating';

        return null;
    }

    protected function on_updated(): void
    {
        $this->events[] = 'updated';
    }

    protected function on_deleting(): ?bool
    {
        $this->events[] = 'deleting';

        return $this->block_delete ? false : null;
    }

    protected function on_deleted(): void
    {
        $this->events[] = 'deleted';
    }
}

/** Elle atanmış (UUID / doğal) birincil anahtarlı model (#88) */
class Voucher extends Model
{
    protected string $table = 'p_vouchers';
    protected string $primary_key = 'code';
    protected array $fillable = ['code', 'label', 'amount'];
    protected array $casts = ['amount' => 'decimal:2'];
    protected bool $timestamps = false;
    protected ?bool $track_exists = true;
}

/** Zaman damgasız, ORM_TRACK_EXISTS varsayılanını (false) kullanan model: anahtar doluysa UPDATE */
class UntrackedVoucher extends Model
{
    protected string $table = 'p_vouchers';
    protected string $primary_key = 'code';
    protected array $fillable = ['code', 'label', 'amount'];
    protected bool $timestamps = false;
}

class OrmPortableTest extends PortableTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $bool = self::driver() === 'mysql' ? 'TINYINT(1)' : 'BOOLEAN';
        $this->create_table('p_authors', [
            'name VARCHAR(50) NOT NULL',
            'settings TEXT NULL',
            "is_active {$bool} NULL",
            'score INT NULL',
            'rating DECIMAL(5,2) NULL',
            'born_at TIMESTAMP NULL',
            'joined_on DATE NULL',
            'created_at TIMESTAMP NULL',
            'updated_at TIMESTAMP NULL',
        ]);
        $this->create_table('p_posts', ['author_id INT NOT NULL', 'title VARCHAR(100) NOT NULL', 'deleted_at TIMESTAMP NULL']);
        $this->create_table('p_profiles', ['author_id INT NOT NULL', 'bio VARCHAR(200) NULL']);
        $this->create_table('p_tags', ['name VARCHAR(30) NOT NULL', 'deleted_at TIMESTAMP NULL']);
        $this->db->query('DROP TABLE IF EXISTS author_tag');
        $this->db->query('CREATE TABLE author_tag (author_id INT NOT NULL, tag_id INT NOT NULL, note VARCHAR(50) NULL)');
        $this->create_table('p_articles', [
            'title VARCHAR(100) NOT NULL',
            'slug VARCHAR(100) NULL',
            'body TEXT NULL',
            'lock_version INT NULL',
            'deleted_at TIMESTAMP NULL',
        ]);
        $this->db->query('DROP TABLE IF EXISTS p_vouchers');
        $this->db->query('CREATE TABLE p_vouchers (code VARCHAR(36) PRIMARY KEY, label VARCHAR(50) NOT NULL, amount DECIMAL(15,2) NULL)');
    }

    /**
     * @return list<string> Callback süresince çalışan sorgular
     */
    private function capture_queries(callable $fn): array
    {
        $queries = [];
        $listener = function ($event) use (&$queries): void {
            $queries[] = $event->sql;
        };
        $this->db->on_query($listener);
        try {
            $fn();
        } finally {
            (fn () => $this->query_listeners = array_values(array_filter(
                $this->query_listeners,
                fn ($l) => $l !== $listener
            )))->call($this->db);
        }

        return $queries;
    }

    public function test_dirty_tracking_updates_only_changed_columns(): void
    {
        $id = $this->author()->get_key();
        $author = Author::find_or_fail($id, $this->db);

        $this->assertTrue($author->exists());
        $this->assertFalse($author->is_dirty());

        $author->score = 42;  // veritabanındaki '42' ile aynı: değişiklik sayılmaz
        $this->assertFalse($author->is_dirty('score'));
        $this->assertSame([], $this->capture_queries(fn () => $this->assertTrue($author->save())));

        $author->name = 'Fatma';
        $this->assertSame(['name'], array_keys($author->get_dirty()));
        $queries = $this->capture_queries(fn () => $this->assertTrue($author->save()));

        $this->assertCount(1, $queries);
        $this->assertStringContainsString('name', $queries[0]);
        $this->assertStringContainsString('updated_at', $queries[0]);
        $this->assertStringNotContainsString('score', $queries[0]);
        $this->assertStringNotContainsString('settings', $queries[0]);
        $this->assertFalse($author->is_dirty());
        $this->assertSame('Fatma', Author::find_or_fail($id, $this->db)->name);
    }

    public function test_assigned_key_model_is_inserted_and_tracked(): void
    {
        $voucher = new Voucher($this->db, ['code' => 'c5b1e2f0-0001', 'label' => 'Hoş geldin', 'amount' => '10.005']);
        $this->assertFalse($voucher->exists());
        $this->assertTrue($voucher->save());
        $this->assertTrue($voucher->exists());
        $this->assertSame('c5b1e2f0-0001', $voucher->get_key());

        $loaded = Voucher::find_or_fail('c5b1e2f0-0001', $this->db);
        $this->assertSame('Hoş geldin', $loaded->label);
        $this->assertSame('10.01', $loaded->amount);

        $loaded->label = 'Yeni';
        $this->assertTrue($loaded->save());
        $this->assertSame(1, $this->db->table('p_vouchers')->count());

        $this->assertTrue($loaded->force_delete());
        $this->assertFalse($loaded->exists());
        $this->assertTrue($loaded->save());
        $this->assertSame('Yeni', Voucher::find_or_fail('c5b1e2f0-0001', $this->db)->label);
    }

    public function test_unloaded_model_with_key_updates_by_default(): void
    {
        $id = $this->author()->get_key();

        // ORM_TRACK_EXISTS=false (2.x varsayılanı): anahtarı dolu yüklenmemiş model UPDATE edilir
        $author = new Author($this->db);
        $author->set_attribute('id', $id)->set_attribute('name', 'Elif');
        $this->assertTrue($author->save());
        $this->assertSame(1, $this->db->table('p_authors')->count());
        $this->assertSame('Elif', Author::find_or_fail($id, $this->db)->name);
    }

    /**
     * Hiçbir satırı etkilemeyen UPDATE başarı sayılıyordu: kayıt yokken save() true dönüyordu.
     */
    public function test_unloaded_model_with_unknown_key_returns_false_without_insert(): void
    {
        $voucher = new UntrackedVoucher($this->db, ['code' => 'yok-boyle-kod', 'label' => 'x']);

        $this->assertFalse($voucher->save());
        $this->assertFalse($voucher->exists());
        $this->assertSame(0, $this->db->table('p_vouchers')->count());
    }

    public function test_unmatched_update_explains_track_exists(): void
    {
        $log = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nsql_orm_' . uniqid('', true) . '.log';
        $previous = ini_set('error_log', $log);
        try {
            (new UntrackedVoucher($this->db, ['code' => 'yok-kod', 'label' => 'gizli']))->save();
            $message = is_file($log) ? (string) file_get_contents($log) : '';
        } finally {
            ini_set('error_log', (string) $previous);
            @unlink($log);
        }

        $this->assertStringContainsString('UntrackedVoucher', $message);
        $this->assertStringContainsString('track_exists', $message);
        $this->assertStringNotContainsString('yok-kod', $message);
        $this->assertStringNotContainsString('gizli', $message);
    }

    public function test_unmatched_update_warning_goes_to_psr_logger(): void
    {
        $logger = new \Tests\Support\ArrayLogger();
        $this->db->set_logger($logger);

        (new UntrackedVoucher($this->db, ['code' => 'yok-kod', 'label' => 'gizli']))->save();

        $this->assertCount(1, $logger->matching('warning', 'track_exists'));
    }

    public function test_unloaded_key_only_model_with_unknown_key_returns_false(): void
    {
        $voucher = new UntrackedVoucher($this->db, ['code' => 'yalniz-anahtar']);

        $this->assertFalse($voucher->save());
        $this->assertFalse($voucher->exists());
    }

    public function test_unloaded_model_with_unchanged_values_still_saves(): void
    {
        (new Voucher($this->db, ['code' => 'ayni-kod', 'label' => 'x']))->save();

        // MySQL değeri değişmeyen satırı "etkilenmedi" sayar: satır varsa save() yine başarılıdır
        $voucher = new UntrackedVoucher($this->db, ['code' => 'ayni-kod', 'label' => 'x']);

        $this->assertTrue($voucher->save());
        $this->assertSame(1, $this->db->table('p_vouchers')->count());
    }

    public function test_loaded_model_whose_row_was_deleted_returns_false(): void
    {
        (new Voucher($this->db, ['code' => 'silinen-kod', 'label' => 'x']))->save();
        $voucher = UntrackedVoucher::find_or_fail('silinen-kod', $this->db);
        $this->db->delete('DELETE FROM p_vouchers WHERE code = ?', ['silinen-kod']);

        $voucher->label = 'y';

        $this->assertFalse($voucher->save());
        $this->assertSame(0, $this->db->table('p_vouchers')->count());
    }

    public function test_changed_primary_key_updates_original_row(): void
    {
        (new Voucher($this->db, ['code' => 'old-code', 'label' => 'x']))->save();

        $voucher = Voucher::find_or_fail('old-code', $this->db);
        $voucher->set_attribute('code', 'new-code');
        $this->assertTrue($voucher->save());

        $this->assertNull(Voucher::find('old-code', $this->db));
        $this->assertSame('x', Voucher::find_or_fail('new-code', $this->db)->label);
    }

    public function test_model_event_hooks(): void
    {
        $article = new Article($this->db, ['title' => 'Merhaba Dünya']);
        $this->assertTrue($article->save());
        $this->assertSame(['saving', 'creating', 'created', 'saved'], $article->events);
        $this->assertSame('merhaba-dünya', Article::find_or_fail($article->get_key(), $this->db)->slug);

        $article->events = [];
        $this->assertTrue($article->save());
        $this->assertSame(['saving', 'saved'], $article->events, 'Değişiklik yok: yalnızca saving/saved');

        $article->events = [];
        $article->body = 'içerik';
        $this->assertTrue($article->save());
        $this->assertSame(['saving', 'updating', 'updated', 'saved'], $article->events);

        $cancelled = new Article($this->db, ['title' => 'iptal']);
        $this->assertFalse($cancelled->save());
        $this->assertFalse($cancelled->exists());
        $this->assertSame(1, $this->db->table('p_articles')->count());

        $article->events = [];
        $article->block_delete = true;
        $this->assertFalse($article->delete());
        $this->assertSame(['deleting'], $article->events);
        $this->assertFalse($article->trashed());

        $article->block_delete = false;
        $article->events = [];
        $this->assertTrue($article->delete());
        $this->assertSame(['deleting', 'deleted'], $article->events);
        $this->assertTrue($article->trashed());
    }

    public function test_optimistic_locking(): void
    {
        $article = new Article($this->db, ['title' => 'Sürüm']);
        $article->save();
        $this->assertSame(1, (int) $article->lock_version);

        $first = Article::find_or_fail($article->get_key(), $this->db);
        $second = Article::find_or_fail($article->get_key(), $this->db);

        $first->body = 'ilk';
        $this->assertTrue($first->save());
        $this->assertSame(2, (int) $first->lock_version);
        $this->assertSame(2, (int) Article::find_or_fail($article->get_key(), $this->db)->lock_version);

        $second->body = 'ikinci';
        try {
            $second->save();
            $this->fail('Eski sürümle kayıt StaleModelException vermeli');
        } catch (StaleModelException $e) {
            $this->assertSame(Article::class, $e->model);
            $this->assertSame(1, (int) $e->expected_version);
        }
        $this->assertSame('ilk', Article::find_or_fail($article->get_key(), $this->db)->body);

        // Elle verilen sürüm yok sayılır
        $first->set_attribute('lock_version', 99);
        $first->body = 'üçüncü';
        $first->save();
        $this->assertSame(3, (int) Article::find_or_fail($article->get_key(), $this->db)->lock_version);

        // Soft delete ve kalıcı silme de sürümü kontrol eder
        $this->expectException(StaleModelException::class);
        $second->force_delete();
    }

    public function test_soft_delete_bumps_version(): void
    {
        $article = new Article($this->db, ['title' => 'Silinecek']);
        $article->save();
        $loaded = Article::find_or_fail($article->get_key(), $this->db);

        $this->assertTrue($loaded->delete());
        $this->assertSame(2, (int) $loaded->lock_version);
        $this->assertTrue($loaded->restore());
        $this->assertSame(3, (int) $loaded->lock_version);
        $this->assertTrue($loaded->force_delete());
        $this->assertSame(0, $this->db->table('p_articles')->count());
    }

    public function test_decimal_cast_rounds_without_float_error(): void
    {
        $cases = [
            '10.005' => '10.01',
            '0.1' => '0.10',
            '9.995' => '10.00',
            '-0.004' => '0.00',
            '-2.345' => '-2.35',
            '1234567890123.455' => '1234567890123.46',
            '7' => '7.00',
        ];
        foreach ($cases as $input => $expected) {
            $voucher = new Voucher($this->db, ['amount' => (string) $input]);
            $this->assertSame($expected, $voucher->amount, "decimal:2 ← {$input}");
        }

        $this->assertSame('0.30', (new Voucher($this->db, ['amount' => 0.1 + 0.2]))->amount);
        $this->assertSame('1000.00', (new Voucher($this->db, ['amount' => '1e3']))->amount);

        $this->expectException(\InvalidArgumentException::class);
        new Voucher($this->db, ['amount' => 'abc']);
    }

    protected function tearDown(): void
    {
        Config::set('orm_table_naming', Config::orm_table_naming);
        parent::tearDown();
    }

    private function author(string $name = 'Ayşe'): Author
    {
        $author = new Author($this->db, [
            'name' => $name,
            'settings' => ['theme' => 'dark', 'tags' => ['a', 'b']],
            'is_active' => true,
            'score' => '42',
            'rating' => 4.5,
            'born_at' => new \DateTimeImmutable('1990-05-06 07:08:09'),
            'joined_on' => '2024-01-02',
        ]);
        $this->assertTrue($author->save());

        return $author;
    }

    public function test_casts_round_trip_through_database(): void
    {
        $id = $this->author()->get_key();

        $author = Author::find_or_fail($id, $this->db);

        $this->assertSame(['theme' => 'dark', 'tags' => ['a', 'b']], $author->settings);
        $this->assertTrue($author->is_active);
        $this->assertSame(42, $author->score);
        $this->assertSame(4.5, $author->rating);
        $this->assertInstanceOf(\DateTimeImmutable::class, $author->born_at);
        $this->assertSame('1990-05-06 07:08:09', $author->born_at->format('Y-m-d H:i:s'));
        $this->assertSame('2024-01-02', $author->joined_on->format('Y-m-d'));

        $array = $author->to_array();
        $this->assertSame('1990-05-06 07:08:09', $array['born_at']);
        $this->assertSame('2024-01-02', $array['joined_on']);
        $this->assertSame(['theme' => 'dark', 'tags' => ['a', 'b']], $array['settings']);
        $this->assertSame('dark', json_decode((string) json_encode($author), true)['settings']['theme']);
    }

    public function test_false_and_null_casts(): void
    {
        $author = new Author($this->db, ['name' => 'Can', 'is_active' => false, 'settings' => null]);
        $author->save();

        $loaded = Author::find_or_fail($author->get_key(), $this->db);
        $this->assertFalse($loaded->is_active);
        $this->assertNull($loaded->settings);
        $this->assertNull($loaded->born_at);
    }

    public function test_has_many_belongs_to_and_has_one(): void
    {
        $author = $this->author();
        $other = $this->author('Mehmet');
        foreach (['ilk', 'ikinci'] as $title) {
            (new Post($this->db, ['author_id' => $author->get_key(), 'title' => $title]))->save();
        }
        (new Post($this->db, ['author_id' => $other->get_key(), 'title' => 'başka']))->save();
        (new Profile($this->db, ['author_id' => $author->get_key(), 'bio' => 'yazar']))->save();

        $posts = $author->posts;
        $this->assertCount(2, $posts);
        $this->assertContainsOnlyInstancesOf(Post::class, $posts);
        $this->assertSame(['ilk', 'ikinci'], array_map(fn (Post $p) => $p->title, $posts));
        $this->assertTrue($author->relation_loaded('posts'));

        $owner = $posts[0]->author;
        $this->assertInstanceOf(Author::class, $owner);
        $this->assertSame('Ayşe', $owner->name);

        $this->assertSame('yazar', $author->profile->bio);
        $this->assertNull($other->profile);

        $array = $author->to_array();
        $this->assertSame('ikinci', $array['posts'][1]['title']);
        $this->assertSame('yazar', $array['profile']['bio']);
    }

    public function test_relations_are_cached_until_reloaded(): void
    {
        $author = $this->author();
        $this->assertSame([], $author->posts);

        (new Post($this->db, ['author_id' => $author->get_key(), 'title' => 'yeni']))->save();
        $this->assertSame([], $author->posts);

        $author->load('posts');
        $this->assertCount(1, $author->posts);

        $this->expectException(\InvalidArgumentException::class);
        $author->load('save');
    }

    public function test_soft_delete_restore_and_force_delete(): void
    {
        $author = $this->author();
        $post = new Post($this->db, ['author_id' => $author->get_key(), 'title' => 'silinecek']);
        $post->save();
        $id = $post->get_key();

        $this->assertTrue($post->delete());
        $this->assertTrue($post->trashed());
        $this->assertNull(Post::find($id, $this->db));
        $this->assertSame([], Post::get(null, $this->db));
        $this->assertSame(1, (new Post($this->db))->query_with_trashed()->count());

        $this->assertTrue($post->restore());
        $this->assertFalse($post->trashed());
        $this->assertNotNull(Post::find($id, $this->db));

        $this->assertTrue($post->force_delete());
        $this->assertSame(0, (new Post($this->db))->query_with_trashed()->count());
    }

    public function test_soft_delete_and_relation_key_survive_or_where_scope(): void
    {
        $author = $this->author();
        $other = $this->author('Mehmet');
        (new Post($this->db, ['author_id' => $author->get_key(), 'title' => 'ilk']))->save();
        $trashed = new Post($this->db, ['author_id' => $author->get_key(), 'title' => 'başka']);
        $trashed->save();
        $trashed->delete();
        (new Post($this->db, ['author_id' => $other->get_key(), 'title' => 'başka']))->save();

        $titles = fn (array $posts) => array_map(fn (Post $p) => $p->title . '#' . $p->author_id, $posts);
        $scope = fn ($q) => $q->where('title', '=', 'ilk')->or_where('title', '=', 'başka')->order_by('id');

        // Silinmiş kayıt or_where ile geri gelmez
        $this->assertSame(['ilk#' . $author->get_key(), 'başka#' . $other->get_key()], $titles(Post::get($scope, $this->db)));
        $this->assertSame('ilk', Post::first(fn ($q) => $q->where('title', '=', 'yok')->or_where('title', '=', 'ilk'), $this->db)?->title);

        // has_many scope'undaki or_where başka yazarın kaydını getirmez (tembel ve toplu yükleme)
        $this->assertSame(['ilk#' . $author->get_key()], $titles($author->featured_posts));
        $authors = Author::eager_load([$author, $other], 'featured_posts');
        $this->assertSame(['ilk#' . $author->get_key()], $titles($authors[0]->featured_posts));
        $this->assertSame(['başka#' . $other->get_key()], $titles($authors[1]->featured_posts));
    }

    public function test_static_query_helpers(): void
    {
        $this->author('A');
        $this->author('B');
        $this->author('C');

        $names = array_map(fn (Author $a) => $a->name, Author::get(fn ($q) => $q->where('name', '!=', 'B')->order_by('name', 'DESC'), $this->db));
        $this->assertSame(['C', 'A'], $names);

        $this->assertSame('B', Author::first(fn ($q) => $q->where('name', '=', 'B'), $this->db)?->name);
        $this->assertNull(Author::first(fn ($q) => $q->where('name', '=', 'Z'), $this->db));

        $hydrated = Author::hydrate([['id' => 9, 'score' => '7']], $this->db);
        $this->assertSame(7, $hydrated[0]->score);

        $this->expectException(ModelNotFoundException::class);
        Author::find_or_fail(999, $this->db);
    }

    public function test_guarded_allows_everything_except_listed(): void
    {
        $profile = new Profile($this->db, ['id' => 5, 'author_id' => 1, 'bio' => 'x']);

        $this->assertNull($profile->id);
        $this->assertSame(1, (int) $profile->author_id);
        $this->assertTrue($profile->is_fillable('anything'));
        $this->assertFalse($profile->is_fillable('id'));
    }

    /**
     * MySQL / SQLite kolon adları harf duyarsız: `guarded = ['id']` iken `ID`, `Id` korumayı aşıyordu.
     */
    public function test_guarded_and_fillable_are_case_insensitive(): void
    {
        $author = $this->author();

        // Constructor, fill() ve __set: ID / Id / iD birincil anahtara yazılamaz
        $profile = new Profile($this->db, ['ID' => 99, 'Id' => 98, 'author_id' => $author->get_key(), 'bio' => 'ilk']);
        $profile->fill(['iD' => 97, 'BIO' => 'güncel']);
        $profile->ID = 96;

        $this->assertFalse($profile->is_fillable('ID'));
        $this->assertSame(['author_id', 'bio'], array_keys($profile->get_attributes()), 'Farklı yazım ikinci attribute oluşturmaz');
        $this->assertSame('güncel', $profile->bio);

        $this->assertTrue($profile->save());
        $row = $this->db->table('p_profiles')->where('bio', '=', 'güncel')->first();
        $this->assertNotNull($row);
        $this->assertNotContains((int) $row->id, [96, 97, 98, 99]);

        // Fillable modu: yazım fillable'daki ada çevrilir, listede olmayan reddedilir
        $named = new Author($this->db, ['NAME' => 'Büyük', 'Score' => 5, 'IS_ACTIVE' => true, 'IS_ADMIN' => 1]);
        $this->assertSame(['name', 'score', 'is_active'], array_keys($named->get_attributes()));
        $this->assertSame('Büyük', $named->name);
    }

    public function test_strict_assignment_rejects_non_fillable_property(): void
    {
        $author = $this->author();
        Config::set('orm_strict_assignment', true);
        try {
            $loaded = Author::find($author->get_key(), $this->db);
            $this->assertNotNull($loaded, 'Satırdan yükleme strict moddan etkilenmez');
            $loaded->name = 'yeni';
            $this->assertSame('yeni', $loaded->name);

            $this->expectException(\InvalidArgumentException::class);
            $loaded->is_admin = 1;
        } finally {
            Config::set('orm_strict_assignment', null);
        }
    }

    /**
     * `$model->{$alan}` erişimi parametresiz iş metodunu çalıştırıyordu (ör. hesap silme).
     */
    public function test_property_access_never_runs_non_relation_methods(): void
    {
        $author = $this->author();
        (new Post($this->db, ['author_id' => $author->get_key(), 'title' => 'ilk']))->save();
        Ledger::$closed = 0;

        $ledger = Ledger::find($author->get_key(), $this->db);
        $this->assertNotNull($ledger);
        $field = 'close_account';
        $this->assertNull($ledger->$field);
        $this->assertNull($ledger->untyped);
        $this->assertArrayNotHasKey('close_account', $ledger->to_array());
        $this->assertSame(0, Ledger::$closed);
        $this->assertSame(1, $this->db->table('p_authors')->count());

        // Gerçek ilişki çalışmaya devam eder
        $this->assertCount(1, $ledger->posts);

        foreach (['load', 'eager'] as $path) {
            try {
                $path === 'load' ? $ledger->load('close_account') : Ledger::eager_load([$ledger], 'close_account');
                $this->fail("{$path}: InvalidArgumentException bekleniyordu");
            } catch (\InvalidArgumentException) {
            }
        }
        $this->assertSame(0, Ledger::$closed);
    }

    public function test_allowed_relations_list_is_authoritative(): void
    {
        $author = $this->author();
        (new Post($this->db, ['author_id' => $author->get_key(), 'title' => 'ilk']))->save();

        $listed = ListedAuthor::find($author->get_key(), $this->db);
        $this->assertNotNull($listed);
        $this->assertCount(1, $listed->posts);
        $this->assertNull($listed->drafts);
        $this->assertCount(1, ListedAuthor::eager_load([$listed], 'posts')[0]->posts);
    }

    public function test_eager_loading_uses_one_query_per_relation(): void
    {
        $authors = [$this->author('A'), $this->author('B'), $this->author('C')];
        foreach ($authors as $i => $author) {
            for ($j = 0; $j <= $i; $j++) {
                (new Post($this->db, ['author_id' => $author->get_key(), 'title' => "p{$i}{$j}"]))->save();
            }
        }
        (new Profile($this->db, ['author_id' => $authors[1]->get_key(), 'bio' => 'B bio']))->save();

        $queries = [];
        $this->db->on_query(function (...$args) use (&$queries) {
            $queries[] = $args;
        });

        $posts = Post::get(fn ($q) => $q->order_by('id'), $this->db, with: ['author']);
        $this->assertCount(6, $posts);
        $this->assertCount(2, $queries, 'gönderiler + yazarlar');
        foreach ($posts as $post) {
            $this->assertTrue($post->relation_loaded('author'));
            $this->assertSame((int) $post->author_id, (int) $post->author->get_key());
        }
        $this->assertSame('C', $posts[5]->author->name);
        $this->assertCount(2, $queries, 'erişim ek sorgu çalıştırmaz');

        $queries = [];
        $loaded = Author::get(fn ($q) => $q->order_by('id'), $this->db, with: ['posts', 'profile']);
        $this->assertCount(3, $queries, 'yazarlar + gönderiler + profiller');
        $this->assertSame([1, 2, 3], array_map(fn (Author $a) => count($a->posts), $loaded));
        $this->assertSame(['p20', 'p21', 'p22'], array_map(fn (Post $p) => $p->title, $loaded[2]->posts));
        $this->assertNull($loaded[0]->profile);
        $this->assertSame('B bio', $loaded[1]->profile->bio);
        $this->assertCount(3, $queries);

        $this->db->clear_query_listeners();
    }

    public function test_nested_eager_loading_uses_one_query_per_level(): void
    {
        $first = $this->author('A');
        $second = $this->author('B');
        foreach ([[$first, 'a1'], [$first, 'a2'], [$second, 'b1']] as [$author, $title]) {
            (new Post($this->db, ['author_id' => $author->get_key(), 'title' => $title]))->save();
        }
        (new Profile($this->db, ['author_id' => $first->get_key(), 'bio' => 'A bio']))->save();

        $posts = [];
        $queries = $this->capture_queries(function () use (&$posts): void {
            $posts = Post::get(fn ($q) => $q->order_by('id'), $this->db, with: ['author', 'author.profile', 'author.posts']);
        });
        $this->assertCount(4, $queries, 'gönderiler + yazarlar + profiller + yazarların gönderileri');

        $lazy = $this->capture_queries(function () use ($posts): void {
            $this->assertSame('A bio', $posts[1]->author->profile->bio);
            $this->assertNull($posts[2]->author->profile);
            $this->assertCount(2, $posts[0]->author->posts);
        });
        $this->assertSame([], $lazy);
        $this->assertSame($posts[0]->author, $posts[1]->author);
    }

    public function test_load_supports_nested_paths(): void
    {
        $author = $this->author('A');
        (new Post($this->db, ['author_id' => $author->get_key(), 'title' => 'a1']))->save();

        $queries = $this->capture_queries(fn () => $author->load('posts.author', 'posts'));

        $this->assertCount(2, $queries);
        $this->assertSame('A', $author->posts[0]->author->name);
    }

    public function test_nested_eager_loading_with_empty_level_and_errors(): void
    {
        $author = $this->author('A');

        $queries = $this->capture_queries(fn () => Author::eager_load([$author], 'posts.author'));
        $this->assertCount(1, $queries, 'boş ara seviye için sorgu çalışmaz');
        $this->assertSame([], $author->posts);

        (new Post($this->db, ['author_id' => $author->get_key(), 'title' => 'a1']))->save();
        foreach (['posts.save', 'posts.', '.posts'] as $path) {
            try {
                Author::eager_load([$author], $path);
                $this->fail("Geçersiz ilişki yolu kabul edildi: {$path}");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_eager_load_on_existing_models_and_errors(): void
    {
        $author = $this->author();
        $orphan = new Post($this->db);
        $orphan->force_fill(['id' => 99, 'author_id' => 12345, 'title' => 'yetim']);

        Post::eager_load([$orphan], 'author');
        $this->assertTrue($orphan->relation_loaded('author'));
        $this->assertNull($orphan->author);

        $first = Author::first(fn ($q) => $q->where('id', '=', $author->get_key()), $this->db, with: ['posts']);
        $this->assertSame([], $first->posts);
        $this->assertTrue($first->relation_loaded('posts'));

        $this->expectException(\InvalidArgumentException::class);
        Author::eager_load([$author], 'save');
    }

    /** @return array<string, Tag> */
    private function tags(string ...$names): array
    {
        $tags = [];
        foreach ($names as $name) {
            $tags[$name] = new Tag($this->db, ['name' => $name]);
            $tags[$name]->save();
        }

        return $tags;
    }

    /**
     * @param list<Model> $models
     * @return list<string>
     */
    private static function names(array $models): array
    {
        return array_map(fn (Model $m) => (string) $m->name, $models);
    }

    public function test_belongs_to_many_lazy_loads_in_scope_order_without_soft_deleted(): void
    {
        $author = $this->author('A');
        $tags = $this->tags('c', 'a', 'b', 'silinen');
        $author->attach_related('tags', array_values($tags));
        $tags['silinen']->delete();

        $this->assertSame(['a', 'b', 'c'], self::names($author->tags));
        $this->assertSame(['A'], self::names($tags['a']->authors));
        $this->assertSame([], $this->author('B')->tags);
        $this->assertSame([], (new Author($this->db))->tags());
    }

    public function test_belongs_to_many_eager_loads_with_two_queries(): void
    {
        $first = $this->author('A');
        $second = $this->author('B');
        $third = $this->author('C');
        $tags = $this->tags('z', 'x', 'y');
        $first->attach_related('tags', [$tags['z'], $tags['x']]);
        $second->attach_related('tags', [$tags['y'], $tags['x']]);

        $authors = [];
        $queries = $this->capture_queries(function () use (&$authors): void {
            $authors = Author::get(fn ($q) => $q->order_by('id'), $this->db, with: ['tags']);
        });

        $this->assertCount(3, $queries, 'yazarlar + pivot + etiketler');
        $this->assertSame([['x', 'z'], ['x', 'y'], []], array_map(fn (Author $a) => self::names($a->tags), $authors));
        $this->assertSame($authors[0]->tags[0], $authors[1]->tags[0], 'paylaşılan ilişkili örnek');

        Author::eager_load($authors, 'tags.authors');
        $this->assertSame(['A', 'B'], self::names($authors[0]->tags[0]->authors));
    }

    /** 1000'den fazla bağda anahtarlar parçalanıp scope sıralaması ve limit bozuluyordu */
    public function test_belongs_to_many_keeps_scope_order_and_limit_above_chunk_size(): void
    {
        $author = $this->author('A');
        $names = array_map(fn (int $i) => sprintf('t%04d', $i), range(1100, 1));
        $this->db->table('p_tags')->insert_many(array_map(fn (string $name) => ['name' => $name], $names));
        $author->attach_related('tags', array_map(fn (object $row) => (int) $row->id, $this->db->table('p_tags')->get()));
        $sorted = array_reverse($names);

        $this->assertSame($sorted, self::names($author->tags));
        $this->assertSame(array_slice($sorted, 0, 3), self::names($author->first_tags()));
    }

    /** Fark, başka süreçte yazılan pivot satırını görmeli (query cache'ten okunmamalı) */
    public function test_sync_related_sees_rows_written_by_another_connection(): void
    {
        Config::set('query_cache_enabled', true);
        $this->db = $this->connect();
        $author = $this->author('A');
        $tags = $this->tags('a', 'b');
        $this->assertSame(1, $author->attach_related('tags', $tags['a']));
        $this->assertSame(['a'], self::names($author->tags));

        $this->connect()->table('author_tag')->insert_many([['author_id' => $author->get_key(), 'tag_id' => $tags['b']->get_key()]]);

        $changes = $author->sync_related('tags', [$tags['a']]);
        $this->assertEquals([$tags['b']->get_key()], $changes['detached']);
    }

    public function test_attach_and_detach_related(): void
    {
        $author = $this->author('A');
        $tags = $this->tags('a', 'b', 'c');
        $id = fn (string $name): int => (int) $tags[$name]->get_key();

        $this->assertSame([], $author->tags);
        $this->assertSame(2, $author->attach_related('tags', [$id('a'), $id('b'), $id('a')], ['note' => 'ilk']));
        $this->assertFalse($author->relation_loaded('tags'), 'yazma sonrası eski ilişki düşer');
        $this->assertSame(1, $author->attach_related('tags', [$id('a'), $id('c')]));
        $this->assertSame(0, $author->attach_related('tags', $id('c')));
        $this->assertSame(3, $this->db->table('author_tag')->count());
        $this->assertSame(2, $this->db->table('author_tag')->where('note', '=', 'ilk')->count());

        $this->assertSame(0, $author->detach_related('tags', []), 'boş dizi hiçbir şey silmez');
        $this->assertSame(1, $author->detach_related('tags', $tags['a']));
        $this->assertSame(['b', 'c'], self::names($author->tags));

        $other = $this->author('B');
        $other->attach_related('tags', $id('a'));
        $this->assertSame(2, $author->detach_related('tags'));
        $this->assertSame(1, $this->db->table('author_tag')->count(), 'başka ebeveynin bağı durur');
    }

    public function test_sync_related(): void
    {
        $author = $this->author('A');
        $tags = $this->tags('a', 'b', 'c');
        $id = fn (string $name): int => (int) $tags[$name]->get_key();
        $author->attach_related('tags', [$id('a'), $id('b')]);

        $changes = $author->sync_related('tags', [$id('b'), $id('c')]);

        $this->assertEquals([$id('c')], $changes['attached']);
        $this->assertEquals([$id('a')], $changes['detached']);
        $this->assertSame(['b', 'c'], self::names($author->tags));
        $this->assertSame(['attached' => [], 'detached' => []], $author->sync_related('tags', [$id('c'), $id('b')]));

        $author->sync_related('tags', []);
        $this->assertSame([], $author->tags);
    }

    public function test_related_writes_reject_invalid_input(): void
    {
        $author = $this->author('A');
        $tag = $this->tags('a')['a'];
        $cases = [
            'kaydedilmemiş ebeveyn' => [\LogicException::class, fn () => (new Author($this->db))->attach_related('tags', 1)],
            'çoktan çoğa olmayan ilişki' => [\InvalidArgumentException::class, fn () => $author->attach_related('posts', 1)],
            'ilişki olmayan metod' => [\InvalidArgumentException::class, fn () => $author->sync_related('save', [1])],
            'boş anahtar' => [\InvalidArgumentException::class, fn () => $author->attach_related('tags', [''])],
            'null anahtar' => [\InvalidArgumentException::class, fn () => $author->sync_related('tags', [null])],
            'yanlış sınıf' => [\InvalidArgumentException::class, fn () => $author->attach_related('tags', $author)],
            'kaydedilmemiş ilişkili' => [\InvalidArgumentException::class, fn () => $author->attach_related('tags', new Tag($this->db))],
            'kendine referans' => [\InvalidArgumentException::class, fn () => Person::find($author->get_key(), $this->db)->friends()],
        ];
        foreach ($cases as $name => [$expected, $call]) {
            try {
                $call();
                $this->fail("Kabul edildi: {$name}");
            } catch (\LogicException $e) {
                $this->assertInstanceOf($expected, $e, $name);
            }
        }
        $this->assertSame(0, $this->db->table('author_tag')->count());

        // Ek kolon anahtarları ezemez; hatalı kolon hiçbir şey bırakmaz
        $author->attach_related('tags', $tag, ['author_id' => 999]);
        $this->assertSame(1, $this->db->table('author_tag')->where('author_id', '=', $author->get_key())->count());
        $author->detach_related('tags');
        try {
            $author->attach_related('tags', $tag, ['olmayan_kolon' => 1]);
            $this->fail('Olmayan kolon hata vermeli');
        } catch (\nsql\database\exceptions\QueryException) {
            $this->assertSame(0, $this->db->table('author_tag')->count());
        }
    }

    public function test_table_name_resolution_modes(): void
    {
        $this->assertSame('blog_categories', (new BlogCategory($this->db))->get_table());

        Config::set('orm_table_naming', 'legacy');
        $this->assertSame('blogcategorys', (new BlogCategory($this->db))->get_table());
    }

    public function test_model_paginate_hydrates_excludes_soft_deleted_and_eager_loads(): void
    {
        $author = $this->author();
        foreach (['a', 'b', 'c', 'd'] as $title) {
            (new Post($this->db, ['author_id' => $author->get_key(), 'title' => $title]))->save();
        }
        Post::first(fn ($q) => $q->where('title', '=', 'b'), $this->db)?->delete();

        $result = null;
        $queries = $this->capture_queries(function () use (&$result): void {
            $result = Post::paginate(2, 2, fn ($q) => $q->order_by('id'), $this->db, ['author']);
        });

        $this->assertSame([3, 2, 2, 2], [$result['total'], $result['per_page'], $result['current_page'], $result['last_page']]);
        $this->assertContainsOnlyInstancesOf(Post::class, $result['data']);
        $this->assertSame(['d'], array_map(fn (Post $p) => $p->title, $result['data']));
        $this->assertSame('Ayşe', $result['data'][0]->author?->name);
        if (getenv('NSQL_TEST_QUERY_CACHE') !== '1') {
            $this->assertCount(3, $queries);
        }
    }

    public function test_model_cursor_paginate_walks_models_with_relations(): void
    {
        $author = $this->author();
        foreach (['b', 'a', 'b', 'c'] as $title) {
            (new Post($this->db, ['author_id' => $author->get_key(), 'title' => $title]))->save();
        }
        Post::first(fn ($q) => $q->where('title', '=', 'c'), $this->db)?->delete();

        $first = Post::cursor_paginate(2, null, null, $this->db, ['author']);
        $this->assertContainsOnlyInstancesOf(Post::class, $first['data']);
        $this->assertSame(['b', 'a'], array_map(fn (Post $p) => $p->title, $first['data']));
        $this->assertSame('Ayşe', $first['data'][1]->author?->name);
        $second = Post::cursor_paginate(2, $first['next_cursor'], null, $this->db);
        $this->assertSame(['b'], array_map(fn (Post $p) => $p->title, $second['data']));
        $this->assertFalse($second['has_more']);

        // Yinelenen değerli kolonda birincil anahtar kendiliğinden eşitlik bozucu olur
        $seen = [];
        $cursor = null;
        do {
            $mine = fn ($q) => $q->where('author_id', '=', $author->get_key());
            $page = Post::cursor_paginate(1, $cursor, $mine, $this->db, column: 'title', direction: 'DESC');
            $seen[] = $page['data'][0]->title;
            $cursor = $page['next_cursor'];
        } while ($cursor !== null && count($seen) < 10);
        $this->assertSame(['b', 'b', 'a'], $seen);
    }
}
