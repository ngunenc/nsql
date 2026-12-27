# 📚 nsql API Referansı v4.0

## 📑 İçindekiler

- [Ana Sınıflar](#-ana-sınıflar)
- [config Sınıfı](#config-sınıfı)
- [nsql Sınıfı](#nsql-sınıfı)
- [Query Builder](#-query-builder)
- [Security Sınıfları](#-security-sınıfları)
- [Migration Manager](#-migration-manager)
- [ORM: İlişkiler ve Eager Loading](#-orm-i̇lişkiler-ve-eager-loading)
- [Traits](#-traits)
- [Loglama, Sorgu Olayları ve Paylaşılan Cache](#-loglama-sorgu-olayları-ve-paylaşılan-cache-v1100)
- [Çoklu Bağlantı ve Okuma/Yazma Ayrımı](#-çoklu-bağlantı-ve-okumayazma-ayrımı-v1110)
- [Yeni İstatistik API'leri (v1.4)](#-yeni-istatistik-apileri-v14)

## 🏗 Ana Sınıflar

### config Sınıfı

Yapılandırma yönetimi için merkezi sınıf.

#### Metodlar

```php
// Ortam ayarlama
Config::set_environment(string $env): void

// .env dosyasının okunacağı uygulama kökü (autoload sonrası, ilk Config::get öncesi)
Config::set_project_root(?string $path): void

// Değer alma (.env ve ortam değişkeni anahtarları büyük harf: DB_HOST vb.)
Config::get(string $key, mixed $default = null): mixed

// Değer ayarlama
Config::set(string $key, mixed $value): void

// Değer kontrolü
Config::has(string $key): bool

// Tüm yapılandırma
Config::all(): array

// Proje kök dizini (bootstrap sonrası)
Config::get_project_root(): string

// .env önbelleğini sıfırlayıp yeniden yükler
Config::refresh(): void
```

#### Not — Veritabanı ve yapılandırma anahtarları

Veritabanı bilgileri `.env` içinde `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS`, `DB_CHARSET`, `DB_PORT`, `DB_DRIVER` olarak tanımlanır. Kodda `Config::get('db_host')` kullanılır (içeride `DB_HOST` okunur). Sayısal ve boolean sabitler `Config` sınıfının `public const` alanlarında tanımlıdır (ör. `Config::default_chunk_size`). Bağlantı bilgilerinin yerleşik varsayılanı yoktur (3.0): `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS` (SQLite'ta yalnızca `DB_NAME`) eksikse `ConnectionException` fırlatılır.

### nsql Sınıfı

Ana veritabanı sınıfı. PDO wrapper ve tüm özelliklerin merkezi.

#### Constructor

```php
new Nsql(
    ?string $host = null,
    ?string $db = null,
    ?string $user = null,
    ?string $pass = null,
    ?string $charset = null,
    ?bool $debug = null,
    ?string $driver = null
)
```

#### Temel Metodlar

```php
// Sorgu çalıştırma
query(string $query, ?int $fetch_mode = null, mixed ...$fetch_mode_args): PDOStatement|false
// Örnek: $stmt = $db->query("SELECT * FROM users WHERE id = ?", [1]);

// Veri ekleme (son insert ID döndürür; otomatik artan id yoksa satır yazılır ve 0 döner)
// Hata THROW_ON_ERROR'dan bağımsız QueryException olur (v4.0+; false dönmez)
insert(string $sql, array $params = [], ?string $sequence = null): int|string
// Örnek: $id = $db->insert("INSERT INTO users (name, email) VALUES (?, ?)", ['John', 'john@example.com']);
insert_get_id(string $sql, array $params = [], ?string $sequence = null): int|string   // v3.5+, insert() ile aynı

// Toplu veri ekleme
batch_insert(string $table, array $data, bool $use_transaction = true): int
// Örnek: $count = $db->batch_insert('users', [['name' => 'John'], ['name' => 'Jane']]);

// Veri güncelleme
update(string $sql, array $params = []): int|bool
// THROW_ON_ERROR=true: etkilenen satır sayısı, hata → QueryException; false: true/false (UPGRADE.md)
// Örnek: $db->update("UPDATE users SET name = ? WHERE id = ?", ['John Doe', 1]);

// Toplu veri güncelleme (başarısız satırda rollback + QueryException)
batch_update(string $table, array $data, string $key_column = 'id', bool $use_transaction = true): int
// Örnek: $count = $db->batch_update('users', [['id' => 1, 'name' => 'John'], ['id' => 2, 'name' => 'Jane']]);

// Veri silme (dönüş: update() ile aynı)
delete(string $sql, array $params = []): int|bool
// Örnek: $db->delete("DELETE FROM users WHERE id = ?", [1]);

// Tek satır alma ($output: Nsql::OBJECT (varsayılan), Nsql::ARRAY_A, Nsql::ARRAY_N)
get_row(string $query, array $params = [], string $output = Nsql::OBJECT): object|array|null
// Not: LIMIT 1 otomatik eklenir, last_results tek elemanlı dizi olarak set edilir
// Örnek: $user = $db->get_row("SELECT * FROM users WHERE id = ?", [1]);
// Örnek: $row = $db->get_row("SELECT * FROM users WHERE id = ?", [1], Nsql::ARRAY_A);

// Tüm sonuçları alma ($output: Nsql::OBJECT (varsayılan), Nsql::ARRAY_A, Nsql::ARRAY_N)
get_results(string $query, array $params = [], string $output = Nsql::OBJECT): array
// Not: last_results tüm sonuçlar olarak set edilir, debug paneli için
// Örnek: $users = $db->get_results("SELECT * FROM users WHERE active = ?", [1]);

// Tek değer alma (ilk satırın ilk sütunu; satır yoksa veya değer NULL ise null)
get_var(string $query, array $params = []): mixed
// Örnek: $count = $db->get_var("SELECT COUNT(*) FROM users WHERE active = ?", [1]);

// Tek sütun alma (0 tabanlı $x; negatif veya sütun sayısını aşan indeks InvalidArgumentException)
get_col(string $query, array $params = [], int $x = 0): array
// Örnek: $emails = $db->get_col("SELECT id, email FROM users", [], 1);

// Generator ile sonuçları alma (bellek dostu)
get_yield(string $query, array $params = [], ?bool $unbuffered = null): Generator
// unbuffered=true (veya YIELD_UNBUFFERED=true): tek sorgu, MySQL unbuffered, sabit bellek;
// akış sürerken aynı örnekte başka sorgu RuntimeException verir.
// unbuffered=false (1.x varsayılanı): LIMIT/OFFSET ile parça parça okuma.
// En dış seviyede LIMIT/OFFSET içeren sorgu kabul edilmez (subquery'deki LIMIT serbest).
// Örnek: foreach ($db->get_yield("SELECT * FROM users", [], true) as $user) { ... }

// Keyset chunk (v1.6.0+): OFFSET yok, satır atlama/tekrar yok, döngü içinde yazma serbest
chunk_by_id(string $query, array $params = [], string $column = 'id', int $size = 1000): Generator
// Sorgu türetilmiş tabloya sarılır: SELECT * FROM (<sorgu>) nsql_chunk WHERE id > ? ORDER BY id LIMIT n
// Kolon sonuç kümesinde olmalı ve benzersiz olmalı. Sorgunun kendi ORDER BY / LIMIT'i olmamalı.
// Örnek: foreach ($db->chunk_by_id("SELECT id, name FROM users", [], 'id', 500) as $rows) { ... }

// Chunked fetch (LIMIT/OFFSET; birincil anahtar varsa chunk_by_id tercih edin)
get_chunk(string $query, array $params = [], ?int $chunk_size = null): Generator
// Örnek: foreach ($db->get_chunk("SELECT * FROM users", [], 1000) as $chunk) { ... }
```

#### Transaction Metodları

```php
// Transaction başlatma (nested transaction destekler)
begin(): void

// Transaction commit
commit(): bool

// Transaction rollback
rollback(): bool
// commit()/rollback() sunucuda açık transaction yoksa (DDL implicit commit) exception fırlatmaz.

// Callable ile transaction (v1.8.0+): başarıda commit, exception'da rollback + yeniden fırlatma
transaction(callable $fn, ?int $attempts = null): mixed
// - İç içe çağrılar SAVEPOINT kullanır.
// - Callable içinde sorgu hataları her zaman QueryException (THROW_ON_ERROR geçici olarak açık).
// - 1213 (deadlock) / 1205 (lock wait timeout) / SQLSTATE 40001: en dış seviyede baştan tekrar
//   (attempts ?? TRANSACTION_RETRY_ATTEMPTS, varsayılan 1). Callable tekrar çalışabilir.
// Örnek:
// $order_id = $db->transaction(function (Nsql $db) use ($data) {
//     $id = $db->insert('INSERT INTO orders (user_id) VALUES (?)', [$data['user_id']]);
//     $db->update('UPDATE stock SET qty = qty - 1 WHERE product_id = ?', [$data['product_id']]);
//     return $id;
// }, attempts: 3);

// Örnek:
$db->begin();
try {
    $db->insert("INSERT INTO users (name) VALUES (?)", ['John']);
    $db->insert("INSERT INTO posts (user_id, title) VALUES (?, ?)", [$id, 'Post']);
    $db->commit();
} catch (Exception $e) {
    $db->rollback();
}
```

#### Utility Metodları

```php
// Son insert ID
insert_id(): int|string

// Son yazma sorgusunun etkilenen satır sayısı (insert/update/delete/statement/batch_*,
// yazma yapan query(), QueryBuilder insert_many/upsert: parçalı yazmada toplam)
// Başarısız yazmada 0; SELECT sorguları değeri değiştirmez; MySQL değişmeyen satırları saymaz
rows_affected(): int

// Son hata
get_last_error(): ?string

// Connection pool istatistikleri
get_pool_stats(): array

// Memory istatistikleri
get_memory_stats(): array

// Cache istatistikleri
get_all_cache_stats(): array
get_cache_stats(): array
get_statement_cache_stats(): array

// Tüm istatistikler
get_all_stats(): array

// Query Builder instance oluşturma
table(?string $table = null): query_builder

// Cache işlemleri
register_warm_query(string $query, array $params = [], array $tags = [], array $tables = []): void
warm_cache(bool $force = false): array

// Debug bilgileri
log_debug_info(string $message, mixed $data = null): void

// Hata yönetimi
handle_exception(Exception|Throwable $e, string $generic_message = 'Bir hata oluştu.'): string
safe_execute(callable $fn, string $generic_message = 'Bir hata oluştu.'): mixed
// Başarı: callable sonucu. Debug: orijinal exception. THROW_ON_ERROR=true: RuntimeException($generic_message)
// fırlatır (orijinal hata getPrevious()). THROW_ON_ERROR=false: aynı RuntimeException'ı döndürür (eski davranış).

// Hata modeli (v1.7.0+)
throw_on_error(): bool
set_throw_on_error(?bool $enabled): static   // null = THROW_ON_ERROR ayarı
```

#### Session / CSRF / XSS

> **4.0+:** Bu sınıflar ayrı pakettedir: `composer require ngunenc/nsql-security`. Ad alanı `nsql\security` değişmedi.

`Nsql` üzerinde değildir (3.0): `nsql\security\Session` ve `nsql\security\SecurityManager`.

```php
SecurityManager::escape_html(mixed $string): string
Session::start(array $config = []): void
Session::manager(array $config = []): SessionManager
Session::login(): void
Session::end(): void
Session::csrf_token(): string
Session::validate_csrf(mixed $token, bool $consume = false): bool
```

## 🔧 Query Builder

Fluent interface ile SQL sorguları oluşturma.

### Constructor

```php
new QueryBuilder(Nsql $db)
```

### Metodlar

```php
// SELECT clause
select(string ...$columns): self

// FROM clause
from(string $table): self

// WHERE clause
where(string|callable $column, ?string $operator = null, mixed $value = null): self
// 'IN' / 'NOT IN' + dizi, '=' / 'IS' + null => IS NULL, '!=' / '<>' / 'IS NOT' + null => IS NOT NULL
// callable => parantezli grup: ->where(fn ($q) => $q->where('a', '=', 1)->or_where('b', '=', 2))
or_where(string|callable $column, ?string $operator = null, mixed $value = null): self
where_in(string $column, array $values): self       // boş dizi => hiçbir satır
where_not_in(string $column, array $values): self   // boş dizi => tüm satırlar
or_where_in(string $column, array $values): self
where_null(string $column): self
where_not_null(string $column): self
or_where_null(string $column): self
where_between(string $column, mixed $min, mixed $max): self
where_not_between(string $column, mixed $min, mixed $max): self
or_where_between(string $column, mixed $min, mixed $max): self
when(mixed $condition, callable $callback, ?callable $default = null): self   // callback($builder, $condition)
allow_empty_strings(bool $allow = true): self       // varsayılan: QUERY_BUILDER_ALLOW_EMPTY_STRING (true)

// Açık raw ifade (v1.9.0+): where() değeri, insert/update/upsert değeri veya select() kolonu
QueryBuilder::raw(string $sql, array $bindings = []): raw_expression
// ->update(['qty' => QueryBuilder::raw('qty + :inc', ['inc' => 1])])
// Raw SQL doğrulanmaz; kullanıcı girdisi yalnızca $bindings ile verilmelidir.

// ORDER BY clause
order_by(string $column, string $direction = 'ASC'): self

// LIMIT / OFFSET
limit(int $limit): self
offset(int $offset): self   // LIMIT olmadan da çalışır

// JOIN clause
join(string $table, string $first, string $operator, string $second, string $type = 'INNER'): self
// full_join(): MySQL ve SQLite < 3.39'da LogicException (v2.2.3+)

// Tablo takma adı (v2.3.0+): table(), join*(), cross_join() için `ad AS t` veya `ad t`
// ->table('users u')->join('posts p', 'p.user_id', '=', 'u.id')   — takma adlı tabloda yazma desteklenmez

// v2.3.0+
distinct(bool $distinct = true): self                       // SELECT DISTINCT; count() alt sorgu üzerinden sayar
where_column(string $first, string $operator, ?string $second = null): self   // iki kolon; operatör verilmezse '='
or_where_column(string $first, string $operator, ?string $second = null): self
or_where_not_in(string $column, array $values): self
or_where_not_null(string $column): self
lock_for_update(): self      // FOR UPDATE (SQLite'ta yok sayılır); transaction içinde kullanın
shared_lock(): self          // MySQL LOCK IN SHARE MODE, PostgreSQL FOR SHARE, SQLite yok sayılır
chunk(int $size, callable $callback, string $column = 'id', ?string $alias = null): bool
// keyset sayfalama: callback(list<object> $rows, int $page); false dönerse durur

// Sorguyu çalıştırma
get(): array

// İlk sonucu alma
first(): ?object

// Yardımcılar (v1.9.0+)
count(string $column = '*'): int          // GROUP BY / UNION / LIMIT varsa alt sorgu üzerinden sayar
sum(string $column): int|float            // satır yoksa 0 (v2.9.0+); ondalık sonuç float döner, para için kesin değildir
avg(string $column): ?float               // satır yoksa null
min(string $column): mixed                // satır yoksa null; max() de aynı
max(string $column): mixed
exists(): bool
pluck(string $column, ?string $key = null): array
value(string $column): mixed              // ilk satırın değeri, yoksa null
paginate(int $per_page = 15, int $page = 1): array  // {data, total, per_page, current_page, last_page}
cursor_paginate(int $per_page = 15, ?string $cursor = null, string $column = 'id', string $direction = 'ASC', ?string $tiebreaker = null): array
// {data, per_page, next_cursor, prev_cursor, has_more} (v3.2+; prev_cursor v3.5+)

// Yazma işlemleri (v1.9.0+) — table() ile düz tablo gerekir; JOIN/UNION/GROUP/ORDER/LIMIT desteklenmez.
// Hata durumunda THROW_ON_ERROR'dan bağımsız olarak QueryException fırlatılır.
insert(array $data): int|string           // eklenen ID
insert_many(array $rows): int             // eklenen satır sayısı (büyük veri parçalanır, tek transaction)
update(array $data, bool $allow_without_where = false): int   // etkilenen satır
delete(bool $allow_without_where = false): int                // silinen satır
// WHERE olmadan update()/delete() LogicException verir; tüm tablo için ikinci parametre true olmalı.
upsert(array $rows, array $update_columns, array $unique_by = []): int
// MySQL: ON DUPLICATE KEY UPDATE; PostgreSQL/SQLite: ON CONFLICT ($unique_by) DO UPDATE ($unique_by zorunlu)
// $update_columns: ['name', 'qty'] (yeni değer) veya ['qty' => QueryBuilder::raw('qty + 1')]
// MySQL 8.0.19+: `VALUES (...) AS nsql_new ... kolon = nsql_new.kolon`; MariaDB / eski MySQL: VALUES(kolon) (v2.3.0+)
increment(string $column, int|float $amount = 1, array $extra = [], bool $allow_without_where = false): int
decrement(string $column, int|float $amount = 1, array $extra = [], bool $allow_without_where = false): int
// ->where('id', '=', 5)->increment('views', 1, ['seen_at' => $now])   — WHERE kuralı update() ile aynı

// SQL sorgusunu alma (test için)
get_query(): string
```

`Nsql::statement(string $sql, array $params = []): int` — yazma sorgusunu çalıştırıp etkilenen satır sayısını döndürür; hata durumunda her zaman `QueryException` (v1.9.0+).

### Örnek Kullanım

```php
$builder = new QueryBuilder($db);

$results = $builder
    ->select('id', 'name', 'email')
    ->from('users')
    ->where('active', '=', 1)
    ->order_by('created_at', 'DESC')
    ->limit(10)
    ->get();
```

## 🔒 Security Sınıfları

> **4.0+:** Bu bölümdeki sınıflar ayrı pakettedir: `composer require ngunenc/nsql-security`. Ad alanı `nsql\security` değişmedi.

### Security Manager

Güvenlik işlemlerinin merkezi yönetimi.

```php
// HTML escape
SecurityManager::escape_html(mixed $string): string

// CSRF token oluşturma
SecurityManager::generate_csrf_token(): string

// CSRF token doğrulama; $consume = true başarılı doğrulamadan sonra token'ı yeniler (tek kullanımlık, v2.2.0+)
SecurityManager::validate_csrf_token(mixed $token, bool $consume = false): bool

// SQL parametrelerini doğrulama
SecurityManager::validate_sql_params(array $params): array
```

> SQL injection koruması için bağlı parametre (`?` / `:ad`) ve QueryBuilder kullanın.

### Encryption

Veri şifreleme ve çözme.

```php
$encryption = new Encryption(?string $key = null, array $previous_keys = [], ?bool $allow_v1 = null);

// Veri şifreleme / çözme (AES-256-GCM, v2 biçimi)
$encrypted = $encryption->encrypt(string $data, string $context = ''): string
$decrypted = $encryption->decrypt(string $encrypted, string $context = ''): string

// Eski anahtar veya v1 biçimindeki veriyi mevcut anahtarla v2'ye taşıma
$encryption->needs_reencrypt(string $encrypted): bool
$encryption->reencrypt(string $encrypted, string $context = ''): string
```

**Bağlam (v2.4.0+):** `$context` doğrulanmış ek veri (AAD) olarak şifreli metne bağlanır. Değeri ait olduğu kayda bağlayın; şifreli değer başka bir satıra veya kolona kopyalanırsa çözülemez:

```php
$row->tckn = $encryption->encrypt($tckn, "users.tckn:{$row->id}");
$tckn = $encryption->decrypt($row->tckn, "users.tckn:{$row->id}");
```

Boş bağlam önceki sürümlerin biçimiyle birebir uyumludur. Bağlamla şifrelenen veri yalnızca aynı bağlamla çözülür.

**v1 biçimi:** 1.5.22 ve öncesinin biçimi varsayılan olarak hâlâ çözülür (`ENCRYPTION_ALLOW_V1=true`). Verileri `reencrypt()` ile taşıdıktan sonra `ENCRYPTION_ALLOW_V1=false` yapın; v1 verisi reddedilir.

### Rate Limiter

Rate limiting ve DDoS koruması.

```php
// options: table, max_requests, window, burst (varsayılan: RATE_LIMIT_* config)
$limiter = new RateLimiter(?Nsql $db = null, ?callable $clock = null, array $options = []);

// Token bucket kontrolü (satır SELECT ... FOR UPDATE ile kilitlenir)
$allowed = $limiter->check_rate_limit(string $identifier, string $request_type = 'default'): bool

// Tablo kurulumu
$limiter->install(): void
RateLimiter::schema_sql(string $table = 'rate_limits', string $driver = 'mysql'): string
RateLimiter::schema_statements(string $table = 'rate_limits', string $driver = 'mysql'): array // pgsql/sqlite: ifadeleri tek tek çalıştırın

// Saniyede eklenen token (max_requests / window)
$limiter->refill_rate(): float

// Eski kayıtları siler (v2.3.0+); süre en az pencere kadardır, null = pencerenin 2 katı
$limiter->purge(?int $older_than_seconds = null): int
// options['purge_probability'] / RATE_LIMIT_PURGE_PROBABILITY (0-100, varsayılan 0): check_rate_limit() başına temizlik olasılığı
```

**Redis arka ucu (v2.4.0+):** `RedisRateLimiter` aynı algoritmayı tek bir atomik Lua betiğiyle çalıştırır; veritabanına kilit ve transaction yükü bindirmez. Saat enjekte edilmezse Redis sunucu saati kullanılır. Kayıtlar pencerenin iki katı TTL ile kendiliğinden silinir (`purge()` 0 döner). Redis 5+ ve phpredis gerekir.

```php
use nsql\security\RateLimiter;
use nsql\security\RedisRateLimiter;

$limiter = RateLimiter::create($db);   // RATE_LIMIT_DRIVER=database (varsayılan) | redis
$limiter = new RedisRateLimiter(?\Redis $client = null, ?callable $clock = null, array $options = []);
// options: prefix (RATE_LIMIT_REDIS_PREFIX, varsayılan 'nsql_rl_'), max_requests, window, burst
// $client null ise REDIS_HOST / REDIS_PORT / REDIS_PASSWORD / REDIS_DATABASE ile bağlanılır
```

Her iki sınıf `nsql\security\RateLimiterInterface`'i uygular. Redis'e ulaşılamazsa `RuntimeException` fırlatılır; isteği reddetmek (fail-closed) veya geçirmek (fail-open) uygulamanın kararıdır.

### Audit Logger

Güvenlik olaylarını loglama.

```php
$logger = new AuditLogger(?string $log_file = null);

// Güvenlik olayı loglama
$logger->log_security_event(string $event_type, string $description, array $context = [], string $severity = 'info'): void

// SQL injection denemesi loglama
$logger->log_sql_injection_attempt(string $query, array $params = [], string $error = ''): void
```

### Validator: tamsayı kuralları (v2.9.0+)

`Validator::validate($value, ['integer' => true])` tamsayı değerini ya da tamsayı metnini (`42`, `"-5"`) kabul eder. `['type' => 'integer']` ise yalnızca PHP `int` türünü kabul eder.

## 📦 Migration Manager

Veritabanı migration'larını yönetme.

```php
// Yollar null ise MIGRATIONS_PATH / SEEDS_PATH veya <proje kökü>/database/{migrations,seeds}
$manager = new MigrationManager(Nsql $db, ?string $migrations_path = null, ?string $seeds_path = null);
$manager->set_migrations_table(string $table): void

// Migration'ları çalıştırma
$manager->migrate(): array

// Belirli versiyona migration
$manager->migrate_to(string $version): array

// Migration'ları geri alma
$manager->rollback(int $steps = 1): array

// Seed verilerini yükleme
$manager->seed(?string $class = null): void

// Yeni migration oluşturma
$manager->create_migration(string $name): string

// Yeni seeder oluşturma
$manager->create_seeder(string $name): string
```

### Eşzamanlılık kilidi ve transaction (v2.3.0+)

`migrate()`, `migrate_to()` ve `rollback*()` bir kilit içinde çalışır; aynı anda birden fazla sunucu/container `nsql migrate` çalıştırsa da migration'lar bir kez uygulanır. İkinci süreç kilidi `MIGRATION_LOCK_TIMEOUT` (varsayılan 60) saniye bekler, alamazsa `MigrationException` fırlatır.

| Sürücü | Kilit | Migration başına transaction |
|--------|-------|------------------------------|
| MySQL / MariaDB | `GET_LOCK('nsql_migrations_<tablo>')` | Hayır (DDL örtük commit yapar) |
| PostgreSQL | `pg_try_advisory_lock(hashtext(...))` | Evet: hata olursa yarım DDL ve log kaydı geri alınır |
| SQLite | Veritabanı dosyasına bağlı dosya kilidi (`sys_get_temp_dir()`) | Evet |

Kilitler oturum düzeyindedir; süreç ölürse veritabanı kilidi bırakır. Transaction içinde çalışamayan migration (ör. PostgreSQL `CREATE INDEX CONCURRENTLY`) `BaseMigration::within_transaction()` metodunu `false` döndürecek şekilde ezer.

### CLI (2.9+)

```bash
vendor/bin/nsql migrate --dry-run            # uygulanacakları listeler, çalıştırmaz (kayıt tablosu yoksa oluşturulur)
vendor/bin/nsql migrate:rollback --step=2    # batch yerine son 2 migration'ı geri alır
vendor/bin/nsql key:generate                 # ENCRYPTION_KEY=... yazar; dosyaya dokunmaz (ngunenc/nsql-security gerekir)
vendor/bin/nsql cache:clear                  # redis/memcached query cache'ini geçersiz kılar
```

Tanınmayan ya da komuta ait olmayan seçenek hata verir (çıkış kodu 1) ve komut çalışmaz. `cache:clear` yalnızca yapılandırılmış veritabanı bağlantısına ait kayıtları geçersiz kılar; `memory` sürücüsünde temizlenecek paylaşılan store yoktur.

## 🏗 Şema oluşturucu (v3.3+)

Migration içinde `$this->schema()`, dışında `new SchemaBuilder($db)`.

```php
$this->schema()->create('posts', function (TableBlueprint $t) {
    $t->id();                                   // otomatik artan BIGINT birincil anahtar
    $t->foreign_id('author_id');                // BIGINT
    $t->string('title', 200);
    $t->datetime('created_at')->default('CURRENT_TIMESTAMP');
    $t->index(['author_id', 'created_at']);
    $t->foreign('author_id', 'authors', on_delete: 'cascade');
});

$this->schema()->table('posts', function (TableBlueprint $t) {
    $t->string('slug', 100)->nullable();        // ekle
    $t->string('title', 300)->change();         // tanımın tamamını verin
    $t->rename_column('author_id', 'writer_id');
    $t->drop_index(['author_id', 'created_at']);
    $t->unique('slug');
    $t->foreign('writer_id', 'writers');        // var olan tabloya (v3.5+)
});
```

| Metod | Açıklama |
|-------|----------|
| `create($table, $fn)` / `table($table, $fn)` | Oluşturur / değiştirir |
| `drop($table)`, `drop_if_exists($table)`, `rename($from, $to)` | Tablo işlemleri |
| Kolonlar | `id`, `foreign_id`, `integer`, `string` (255), `text`, `boolean`, `decimal` (10,2), `float`, `date`, `datetime`, `time`, `json`, `binary`; `nullable()`, `default()`, `change()` |
| Kısıt ve indeks | `primary`, `unique`, `index`, `foreign` (`primary` yalnızca `create` içinde) |
| Silme ve adlandırma | `drop_column`, `rename_column`, `drop_index`, `drop_unique`, `drop_index_named`, `drop_foreign`, `drop_foreign_named` (v3.5+) |

- `default('CURRENT_TIMESTAMP' | 'CURRENT_DATE' | 'CURRENT_TIME')` yalnızca tarih/saat kolonlarında ifadedir, diğerlerinde sabit metindir. MySQL'de `text`, `json`, `binary` varsayılan alamaz.
- Var olan tabloya eklenen `NOT NULL` kolon varsayılan ister.
- İndeks adı `tablo_kolonlar_index` (benzersizde `_unique`) biçimindedir; tablo ya da kolon yeniden adlandırılınca **değişmez**, eski indeksi `drop_index_named()` ile silin.
- `table()` içinde `foreign()` mevcut satırları doğrular: kurala uymayan (yetim) satır varsa hata verir. MySQL/MariaDB'de denetimi nsql ekleme öncesinde kendisi yapar (bazı MariaDB sürümleri yetim satırla da anahtar ekler), `foreign_key_checks = 0` olsa da.
- `drop_foreign(['author_id'])` varsayılan adı (`tablo_kolonlar_foreign`) siler; elle adlandırılmış ya da yeniden adlandırma öncesinden kalan anahtar için `drop_foreign_named()`. MySQL'in anahtar için açtığı indeks kalır.
- MySQL DDL'de örtük commit yapar: yarıda kalan `table()` geri alınmaz. `change()` (`MODIFY COLUMN`) kolonun yorumunu ve collation'ını korumaz.
- PostgreSQL'de örtük dönüşemeyen tip değişimi hata verir.

### SQLite

- `change()`, `foreign()` ve `drop_foreign()` tabloyu yeniden kurar: veri, rowid, `AUTOINCREMENT` sayacı, indeksler, trigger'lar, view'lar, tablo düzeyi kısıtlar ve diğer kolonlar korunur.
- Anahtar silmede yalnızca `CONSTRAINT ad FOREIGN KEY …` biçimindeki tablo kısıtı bulunur (nsql'in ürettiği biçim); kolon tanımındaki `REFERENCES`, adsız kısıt ya da arada virgül olmadan başka kısıtla yazılmış anahtar reddedilir.
- `change()` için korunamayacağından reddedilenler: birincil anahtar kolonu; kendi tanımında `UNIQUE`, `CHECK`, `REFERENCES`, `COLLATE`, `ON CONFLICT` ya da üretilen (`GENERATED` / `AS`) ifade bulunan kolon; sanal tablo.
- Yabancı anahtarlar açıkken başka bir tablonun (ya da kendisinin) referans verdiği tablo açık transaction içinde kurulamaz. Migration `within_transaction(): false` döndürmelidir (`down()` için de geçerli); bu durumda migration adımları ile günlük kaydı birlikte atomik değildir.
- SQLite yeni tipe dönüşemeyen değeri hata vermeden olduğu gibi saklar (diğer sürücüler hata verir).
- `drop_column` SQLite 3.35+ ister.
- Yabancı anahtarlar açıkken üst tabloyu `drop()` etmek `ON DELETE CASCADE` ile çocuk satırları siler.

## 🧾 Şema Doğrulama (v2.1.0+)

Beklenen tablo/kolon yapısını PHP ile tanımlayıp canlı veritabanıyla karşılaştırır. Şema oluşturmaz veya değiştirmez; yalnızca farkları raporlar.

```php
use nsql\database\schema\Schema;
use nsql\database\schema\SchemaValidator;
use nsql\database\schema\TableDefinition;

$schema = new Schema();
$schema->table('users', function (TableDefinition $t) {
    $t->integer('id');
    $t->string('email', 100);                  // NOT NULL (varsayılan)
    $t->string('nickname', 50)->nullable();
    $t->string('status', 20)->default('draft');
    $t->decimal('balance', 10, 2)->nullable();
    $t->boolean('active')->default(true);
    $t->datetime('created_at')->nullable();
});

$report = (new SchemaValidator($db, strict: false))->validate($schema);
$report->is_valid();     // hata yoksa true
$report->errors();       // SchemaDifference[]
$report->warnings();     // SchemaDifference[] (strict=false iken fazla kolonlar)
echo $report->format();  // insan okunur özet
$report->to_array();     // JSON için
```

Tipler: `integer`, `string`, `text`, `boolean`, `decimal`, `float`, `date`, `datetime`, `time`, `json`, `binary`. Karşılaştırılanlar: tablo/kolon varlığı, tip ailesi, nullable, default (yalnızca `default()` çağrıldıysa), uzunluk (iki tarafta da varsa) ve decimal precision/scale. Şemada olmayan kolonlar varsayılan olarak uyarı, `strict: true` ile hatadır.

CLI (migration sonrası kontrol; geçersizse çıkış kodu 1):

```bash
vendor/bin/nsql schema:check                       # SCHEMA_PATH veya database/schema.php
vendor/bin/nsql schema:check --schema=db/schema.php --strict --json
```

Şema dosyası bir `Schema` örneği veya `function (Schema $schema) { ... }` döndürmelidir.

| Sürücü | Kaynak | Not |
|--------|--------|-----|
| MySQL / MariaDB | `information_schema.COLUMNS` | `tinyint(1)` → boolean; `integer` tanımı da `tinyint(1)`'i kabul eder (v2.2.0+); MariaDB JSON → `json` veya `text` kabul edilir |
| PostgreSQL | `information_schema.columns` (`current_schema()`) | `::tip` cast'leri default'tan temizlenir |
| SQLite | `PRAGMA table_info` | Tip ailesi bildirilen tipten çıkarılır |

Kapsam dışı: index, foreign key, unique, auto-increment, charset/collation, enum değerleri.

## 🧩 ORM: İlişkiler ve Eager Loading

İlişkiler alt sınıfta parametresiz public metot olarak tanımlanır; özellik gibi erişildiğinde bir kez yüklenir (lazy).

```php
class Post extends Model
{
    public function author(): ?Author { return $this->belongs_to(Author::class); }   // posts.author_id → authors.id
}

class Author extends Model
{
    public function posts(): array { return $this->has_many(Post::class, scope: fn ($q) => $q->order_by('id')); }
    public function profile(): ?Profile { return $this->has_one(Profile::class); }  // profiles.author_id
}
```

### Eager loading (v2.2.0+)

Liste üzerinde ilişkiye erişmek her model için ayrı sorgu çalıştırır (N+1). `with` / `eager_load()` ilişki başına **tek** `WHERE anahtar IN (...)` sorgusu çalıştırır ve sonuçları modellere dağıtır (`relation_loaded()` true olur):

```php
// 100 gönderi + yazarları: 2 sorgu
$posts = Post::get(fn ($q) => $q->order_by('id'), $db, with: ['author']);

// Birden fazla ilişki: ilişki başına 1 sorgu
$authors = Author::get(null, $db, with: ['posts', 'profile']);
$author = Author::first(fn ($q) => $q->where('id', '=', 5), $db, with: ['posts']);

// Elde olan modeller için
Post::eager_load($posts, 'author');
```

```php
Model::all(?Nsql $db = null): array            // model örnekleri (v3.0+)
Model::get(?callable $scope = null, ?Nsql $db = null, array $with = []): array
Model::first(?callable $scope = null, ?Nsql $db = null, array $with = []): ?static
Model::eager_load(array $models, string ...$relations): array
```

- `belongs_to`, `has_one`, `has_many`, `belongs_to_many` desteklenir; ilişki metodu bu yardımcılardan birini döndürmüyorsa `InvalidArgumentException`.
- `has_many` scope'u (sıralama, filtre) toplu sorguya uygulanır; scope içindeki `limit()` ebeveyn başına değil toplam sonuca uygulanır.
- 1000'den fazla anahtar parçalara bölünür (parça başına bir sorgu; `belongs_to_many` ebeveyn anahtarlarını böler ve parça başına pivot + ilişkili tablo olmak üzere iki sorgu çalıştırır, bağ sayısı scope sıralamasını ve limitini bozmaz). Soft delete'li ilişkili modellerde silinmişler hariç tutulur.
- Aynı yazara ait gönderiler aynı `Author` örneğini paylaşır.

#### İç içe yollar (v3.1+)

```php
// Seviye başına 1 sorgu: gönderiler, yazarlar, profiller
$posts = Post::get(null, $db, with: ['author.profile']);
$author->load('posts.comments');
```

### Sayfalama (v3.2+)

```php
$page = Post::paginate(20, 2, fn ($q) => $q->order_by('id'), with: ['author']);
$page['data'];       // list<Post>
$page['last_page'];  // toplam sayfa

// İmleçli sayfalama: büyük tablolarda sabit maliyet, eklenen/silinen satırlar kaymaya yol açmaz
$first = Post::cursor_paginate(20, column: 'created_at', direction: 'DESC');
$next = Post::cursor_paginate(20, $first['next_cursor'], column: 'created_at', direction: 'DESC');
```

- `next_cursor` ileri, `prev_cursor` geri gider (v3.5+); son sayfada `next_cursor`, ilk sayfada `prev_cursor` `null`'dur. İmleci aynı filtre, kolon ve yönle kullanın. Satırlar her iki yönde de sayfa sırasıyla döner.
- Komşu satırlar arada silinmişse imlecin gösterdiği sayfa boş gelebilir ve iki imleç de `null` olur; ilk sayfaya `null` imleçle dönün.
- **Sıralama kolonunda NULL olmamalı:** okunan satırlarda görülürse hata verilir, ama sonraki sayfalarda NULL satırlar sessizce atlanabilir. `created_at` gibi NULL olabilen kolonlarda buna dikkat edin.
- Sabit maliyet için `(column, tiebreaker)` üzerinde indeks gerekir.
- Sıralama kolonları `select()` listesinde bulunmalı; sorguda `order_by`, `limit`, `offset`, `union` kullanılamaz.
- `QueryBuilder`'da `$column` benzersiz değilse benzersiz bir `$tiebreaker` verin, yoksa eşit değerli satırlar atlanır. `Model::cursor_paginate()` birincil anahtarı kendisi ekler.
- İmleç istemciden gelir: imzalı ya da gizli değildir, sıralama kolonlarının son değerlerini okunabilir biçimde taşır. Gizli bir kolona göre sayfalamayın. Bozuk imleç `InvalidArgumentException` verir; tipi kolonla uyuşmayan değer sürücüye göre `QueryException` verebilir.
- `per_page`, `PAGINATE_MAX_PER_PAGE` ile sınırlanır.

### Çoktan çoğa: `belongs_to_many` (v3.1+)

```php
class User extends Model
{
    // pivot role_user(user_id, role_id)
    public function roles(): array { return $this->belongs_to_many(Role::class, scope: fn ($q) => $q->order_by('name')); }
}
```

```php
$this->belongs_to_many($class, $pivot_table, $foreign_pivot_key, $related_pivot_key, $local_key, $related_key, $scope);
```

Varsayılanlar: pivot tablo iki sınıfın snake_case adının alfabetik birleşimi, anahtarlar `<sınıf>_id`. Kendine referansta (`User` → `User`) iki pivot anahtarı da verilmelidir. Yükleme JOIN yerine iki sorgudur.

```php
$user->attach_related('roles', [1, 2], ['granted_by' => 9]); // eklenen bağ sayısı; var olanlar yinelenmez
$user->detach_related('roles', 1);                           // silinen satır sayısı
$user->detach_related('roles');                              // tüm bağlar ([] ise hiçbiri)
$user->sync_related('roles', [2, 3]);                        // ['attached' => [3], 'detached' => [1]]
```

Kaydedilmemiş kayıtta yazma `LogicException` verir. Yazmalar transaction içindedir; yazmadan sonra yüklü ilişki bırakılır ve sonraki erişimde yeniden okunur. Eşzamanlı yazmalara karşı pivot tabloya `(user_id, role_id)` benzersiz indeksi ekleyin.

### Değişiklik takibi ve `exists` (v2.3.0+)

`find()` / `get()` / `first()` / `hydrate()` ile yüklenen veya `save()` ile eklenen model `exists()` true döner ve yüklendiği değerleri hatırlar. `save()` yalnızca değişen kolonları (ve `updated_at`'i) yazar; değişiklik yoksa sorgu çalışmaz. Birincil anahtar değiştirilirse satır eski değeriyle bulunur.

```php
$author = Author::find_or_fail(5, $db);
$author->name = 'Fatma';
$author->is_dirty();            // true
$author->get_dirty();           // ['name' => 'Fatma']
$author->get_original('name');  // veritabanındaki eski değer
$author->save();                // UPDATE p_authors SET name = ?, updated_at = ? WHERE id = ?
$author->sync_original();       // mevcut değerleri kaydedilmiş say
```

Yüklenmemiş, birincil anahtarı elle atanmış model (UUID, doğal anahtar):

| Ayar | `save()` |
|------|----------|
| `ORM_TRACK_EXISTS=false` (varsayılan) | Anahtar doluysa UPDATE; satır yoksa `false` döner ve nedeni loglanır |
| `ORM_TRACK_EXISTS=true` veya modelde `protected ?bool $track_exists = true;` | INSERT (anahtar değeri korunur); `force_delete()` sonrası tekrar `save()` yeniden ekler |

UPDATE hiçbir satırı etkilemediyse ve satır veritabanında yoksa `save()` `false` döner; INSERT'e düşülmez (önceki sürümlerde `true` dönüyordu). Bu, `ORM_TRACK_EXISTS=false` iken var olmayan bir anahtarla kaydedilen yüklenmemiş modeli ve satırı arada silinmiş yüklenmiş modeli kapsar. Değeri değişmeyen satır (MySQL'de "0 satır etkilendi") başarı sayılmaya devam eder. Elle atanmış anahtarlı yeni kayıt eklemek için `ORM_TRACK_EXISTS=true` kullanın.

### Model olayları (v2.4.0+)

Alt sınıfta korumalı kancaları ezin. `on_saving`, `on_creating`, `on_updating`, `on_deleting` `false` döndürürse işlem yapılmaz ve `save()` / `delete()` `false` döner:

```php
class Post extends Model
{
    protected function on_saving(): ?bool
    {
        $this->set_attribute('slug', slugify((string) $this->get_attribute('title')));

        return null;            // false → kaydetme iptal
    }

    protected function on_deleted(): void
    {
        error_log('post_deleted: ' . $this->get_key());
    }
}
```

Sıra: `on_saving` → `on_creating` | `on_updating` → (sorgu) → `on_created` | `on_updated` → `on_saved`. Değişiklik olmayan yüklenmiş modelde yalnızca `on_saving` ve `on_saved` çağrılır. Silme: `on_deleting` → (soft delete veya DELETE) → `on_deleted`; `force_delete()` da aynı kancaları çağırır.

### Optimistic locking (v2.4.0+)

```php
class Order extends Model
{
    protected ?string $lock_version_column = 'lock_version';   // INT kolon
}

$order = Order::find_or_fail(5, $db);
$order->status = 'paid';
$order->save();   // UPDATE ... SET status = ?, lock_version = lock_version + 1 WHERE id = ? AND lock_version = ?
```

Yüklenmiş modelin `save()`, `delete()` (soft delete dahil), `restore()` ve `force_delete()` sorguları yüklendiği andaki sürümle koşullanır ve sürümü artırır. Satır arada başka bir işlem tarafından değiştirildi veya silindiyse `nsql\database\orm\StaleModelException` fırlatılır (`$e->model`, `$e->id`, `$e->expected_version`); modeli yeniden yükleyip işlemi tekrarlayın. Yeni kayıtlar sürüm 1 ile eklenir; sürüm kolonuna elle atanan değer yok sayılır.

### Cast tipleri

`int`, `float`, `decimal`, `bool`, `string`, `array` / `json`, `object`, `datetime`, `date` ve `decimal:N` (v2.3.0+). `decimal:N` değeri `N` ondalıklı **string** olarak döndürür ve saklar; float'a çevrilmeden yuvarlanır (yarım yukarı), para / oran için önerilir. Düz `decimal` geriye uyumluluk için `float` döner.

```php
protected array $casts = ['amount' => 'decimal:2'];   // '10.005' → '10.01', 0.1 + 0.2 → '0.30'
```

## 🧩 Traits

### Cache Trait

Query cache işlemleri.

```php
// Cache'i temizleme
clear_query_cache(): void

// Cache'den veri alma
get_from_query_cache(string $key): mixed

// Cache'e veri ekleme
add_to_query_cache(string $key, mixed $data): void
```

### Connection Trait

Bağlantı yönetimi.

```php
// Bağlantıyı başlatma
initialize_connection(): void

// Bağlantıyı kapatma
disconnect(): void

// Bağlantı kontrolü
ensure_connection(): void
```

### Transaction Trait

Transaction işlemleri.

```php
// Transaction başlatma
begin(): void

// Transaction commit
commit(): bool

// Transaction rollback
rollback(): bool

// Transaction seviyesi
getTransactionLevel(): int
```

### Debug Trait

Debug ve logging işlemleri.

```php
// Debug bilgisi loglama
log_debug_info(string $message, mixed $data = null): void

// Hata loglama
log_error(string $message): void

// Query interpolasyonu
interpolate_query(string $sql, array $params): string
```

## 📝 Örnekler

### Temel Kullanım

```php
use nsql\database\Nsql;
use nsql\database\Config;

// Yapılandırma
Config::set_environment('production');

// Veritabanı bağlantısı
$db = new Nsql();

// Veri ekleme
$id = $db->insert(
    "INSERT INTO users (name, email) VALUES (:name, :email)",
    ['name' => 'John Doe', 'email' => 'john@example.com']
);

// Veri okuma
$user = $db->get_row(
    "SELECT * FROM users WHERE id = :id",
    ['id' => $id]
);

// Veri güncelleme
$db->update(
    "UPDATE users SET name = :name WHERE id = :id",
    ['name' => 'Jane Doe', 'id' => $id]
);
```

### Transaction Kullanımı

```php
$db->begin();

try {
    $db->insert("INSERT INTO users (name) VALUES (:name)", ['name' => 'User 1']);
    $db->insert("INSERT INTO users (name) VALUES (:name)", ['name' => 'User 2']);
    
    $db->commit();
    echo "Transaction başarılı!";
} catch (Exception $e) {
    $db->rollback();
    echo "Transaction geri alındı: " . $e->getMessage();
}
```

### Query Builder Kullanımı

```php
use nsql\database\QueryBuilder;

$builder = new QueryBuilder($db);

$users = $builder
    ->select('id', 'name', 'email')
    ->from('users')
    ->where('active', '=', 1)
    ->where('created_at', '>', '2023-01-01')
    ->order_by('name', 'ASC')
    ->limit(50)
    ->get();
```

### Security Kullanımı

```php
use nsql\security\SecurityManager;

// XSS koruması
$safe_html = SecurityManager::escape_html('<script>alert("xss")</script>');

// CSRF koruması
$token = SecurityManager::generate_csrf_token();
$is_valid = SecurityManager::validate_csrf_token($token);

// Hassas işlem (şifre değişikliği, ödeme): token tek kullanımlık
$is_valid = SecurityManager::validate_csrf_token($_POST['csrf_token'] ?? '', consume: true);
```

Tek CSRF kaynağı `$_SESSION['csrf_token']`'dır (`SessionManager::get_csrf_token()`); v2.2.0'da oturum meta verisindeki ayrı `_token` kaldırıldı.

### Migration Kullanımı

```php
use nsql\database\MigrationManager;

$manager = new MigrationManager($db);

// Tüm migration'ları çalıştır
$executed = $manager->migrate();

// Seed verilerini yükle
$manager->seed();
```

## 🔧 Yapılandırma

### .env Dosyası

Anahtarlar **büyük harf** yazılmalıdır. Tam liste için depodaki `.env.example` dosyasına bakın.

Pool anahtarları: `DB_MIN_CONNECTIONS` ile `MIN_CONNECTIONS` (ve benzer `DB_*` alias'ları) birbirinin yerine kullanılabilir.

### Varsayılanlar (`Config::default_values()`)

| Anahtar | Default |
|---------|---------|
| `MIN_CONNECTIONS` / `DB_MIN_CONNECTIONS` | `2` |
| `MAX_CONNECTIONS` / `DB_MAX_CONNECTIONS` | `15` |
| `HEALTH_CHECK_INTERVAL` | `60` |
| `CONNECTION_IDLE_TIMEOUT` | `600` |
| `TRANSACTION_RETRY_ATTEMPTS` | `1` (`transaction()` için deadlock/lock wait'te toplam deneme) |
| `THROW_ON_ERROR` | `true` (sorgu metotları hata durumunda `QueryException`; `false` 1.x davranışı, bkz. `UPGRADE.md`) |
| `YIELD_UNBUFFERED` | `true` (`get_yield()` streaming; `false` 1.x davranışı) |
| `MEMORY_WARNING_RATIO` / `MEMORY_CRITICAL_RATIO` | `0.75` / `0.9` (`memory_limit` oranı) |
| `MEMORY_LIMIT_WARNING` / `MEMORY_LIMIT_CRITICAL` | ayarsız (ayarlanırsa oran yerine mutlak byte) |
| `CONNECTION_PING_IDLE_SECONDS` | `30` (bağlantı bu kadar saniye boşta kaldıysa sorgudan önce `SELECT 1`; aksi halde kopma 2006/2013 ile yakalanıp yeniden bağlanılır; negatif = hiç ping yok) |
| `CONNECTION_TIMEOUT` | `5` |
| `QUERY_CACHE_TIMEOUT` | `1800` |
| `STATEMENT_CACHE_LIMIT` | `150` |
| `MIN_CHUNK_SIZE` / `MAX_CHUNK_SIZE` | `200` / `15000` |

Kaynak: `Config` class constant'ları — tek doğruluk kaynağı (#27).

```ini
ENV=production

NSQL_PROJECT_ROOT=/var/www/myapp

DB_HOST=localhost
DB_PORT=3306
DB_NAME=my_database
DB_USER=username
DB_PASS=secret
DB_CHARSET=utf8mb4
DB_DRIVER=mysql

DB_MIN_CONNECTIONS=2
DB_MAX_CONNECTIONS=15

DEBUG_MODE=false
SECURITY_STRICT_MODE=true
ENCRYPTION_KEY=your_secret_key_here
# Production: php -r "echo base64_encode(random_bytes(32)), PHP_EOL;"
# storage/keys/encryption.key asla commit edilmemeli (bkz. storage/keys/README.md)

STATEMENT_CACHE_LIMIT=150
QUERY_CACHE_SIZE_LIMIT=200

LOG_FILE=app.log
```

## 🚨 Hata Yönetimi

### Exception Türleri

```php
// Veritabanı bağlantı hatası
RuntimeException: "Veritabanı bağlantı hatası"

// SQL hatası
PDOException: PDO hataları

// Migration hatası
RuntimeException: "Migration failed"

// Güvenlik hatası
SecurityException: "Güvenlik ihlali tespit edildi"
```

### Hata Yakalama

```php
try {
    $result = $db->query("SELECT * FROM users");
} catch (PDOException $e) {
    error_log("Veritabanı hatası: " . $e->getMessage());
    // Hata işleme
} catch (Exception $e) {
    error_log("Genel hata: " . $e->getMessage());
    // Hata işleme
}
```

## 🔌 Loglama, Sorgu Olayları ve Paylaşılan Cache (v1.10.0+)

### PSR-3 logger (Monolog)

```php
use Monolog\Handler\StreamHandler;
use Monolog\Logger;

$log = new Logger('nsql');
$log->pushHandler(new StreamHandler(__DIR__ . '/storage/logs/nsql.log', Logger::WARNING));

$db->set_logger($log);   // null = dahili dosya logger'ı (LOG_FILE)
```

Hatalar `error`, yavaş sorgular ve model/migration uyarıları (v3.1+) `warning`, debug çıktıları `debug` seviyesinde iletilir. Context içindeki parametreler maskelenmiştir (`SENSITIVE_KEYS`).

### Sorgu dinleyicileri

```php
use nsql\database\events\QueryEvent;

$db->on_query(function (QueryEvent $e): void {
    // $e->sql, $e->params (maskeli), $e->duration_ms, $e->row_count (unbuffered akışta null),
    // $e->success, $e->error (?Throwable), $e->driver
    $profiler->add($e->sql, $e->duration_ms);
});

$db->clear_query_listeners();
```

Olay yalnızca veritabanına giden sorgularda üretilir; cache'ten dönen sonuçlar için üretilmez. Dinleyicide fırlatılan exception sorgu çağrısına yayılır.

### OpenTelemetry (v3.4+)

```bash
composer require open-telemetry/api:^1.1   # span'leri dışa aktarmak için uygulamanızda SDK da gerekir
```

```php
use nsql\database\monitoring\OpenTelemetryListener;

$db->on_query(new OpenTelemetryListener($tracer));
```

Her sorgu bir `CLIENT` span'i olur; o anki bağlamdaki span'in altına eklenir ve sorgu süresini kaplar.

| Öznitelik | Değer |
|-----------|-------|
| `db.system.name` | `mysql` (MariaDB dahil), `postgresql`, `sqlite` |
| `db.query.text` | Maskelenmiş SQL |
| `db.query.summary` | İşlem ve ilk tablo (`SELECT users`); span adı da budur |
| `error.type`, `db.response.status_code` | Yalnızca hatalı sorguda (sürücü kodu; PostgreSQL'de SQLSTATE); durum `ERROR`, mesaj gönderilmez |

- Parametreler gönderilmez. Metin değerleri, sayılar ve yorumlar maskelenir; MySQL/SQLite'ta çift tırnaklı metinler de (bu yüzden SQLite'ta `"kolon"` yazımı da maskelenir; tablo adları korunur).
- Cache'ten dönen sonuçlar span üretmez.
- Dinleyicinin kendi hatası sorguya yayılmaz, `error_log`'a yazılır.

### Yavaş sorgu logu

```env
SLOW_QUERY_THRESHOLD_MS=250   # 0 = kapalı (varsayılan)
```

Eşiği aşan her sorgu `Yavaş sorgu` mesajıyla `warning` seviyesinde loglanır (`sql`, maskeli `params`, `duration_ms`, `threshold_ms`, `row_count`).

### PSR-16 query cache store

```php
// Herhangi bir PSR-16 uygulaması: symfony/cache Psr16Cache, Laravel Repository, vb.
$db->set_query_cache_store($psr16Cache, prefix: 'myapp_qc_');
```

`QUERY_CACHE_ENABLED=true` gerekir. Process içi LRU cache birinci seviye olarak kalır; ıskalamada paylaşılan store'a bakılır. Yazma sonrası tablo/tag/global geçersiz kılma tüm süreçlere yansır (store'da tutulan sürüm token'larıyla). Process içi isabette de sürüm token'ları doğrulanır (`QUERY_CACHE_LOCAL_VERIFY=true`, v2.3.0+). Transaction içindeki yazmalar commit sonrası tekrar geçersiz kılınır. Store hataları sorguyu bozmaz (okuma = miss, yazma = yok sayılır).

### Cache bağımlılıkları (v2.3.0+)

SQL metninden görülemeyen ilişkiler (view, FK CASCADE, trigger) için:

```php
$db->set_cache_dependency('v_users', ['users']);          // users yazması v_users cache'ini de temizler
$db->set_cache_dependency('order_items', ['orders']);     // ON DELETE CASCADE
$db->get_cache_dependencies();                            // ['users' => ['v_users'], 'orders' => ['order_items']]
```

Sınırlar ve öneriler: [teknik-detay.md](teknik-detay.md#geçersiz-kılmanın-sınırları).

## 🔀 Çoklu Bağlantı ve Okuma/Yazma Ayrımı (v1.11.0+)

### İsimlendirilmiş bağlantılar

```php
use nsql\database\ConnectionManager;
use nsql\database\Nsql;

ConnectionManager::add('reporting', [
    'host' => 'report-db', 'db' => 'reports', 'user' => 'ro', 'pass' => '...',
    // 'port', 'driver', 'charset', 'debug', 'read' (replica ayarı) da verilebilir
]);

$main = Nsql::connection();            // 'default' → DB_* değerleri
$reports = Nsql::connection('reporting');
```

- Her isim için süreçte tek örnek tutulur (ilk kullanımda açılır); transaction, hata durumu ve statement cache bağlantılar arasında paylaşılmaz.
- `add()` yapılmamış isimler ortamdan okunur: `DB_REPORTING_HOST`, `DB_REPORTING_NAME`, `DB_REPORTING_USER`, `DB_REPORTING_PASS`, `DB_REPORTING_PORT`, `DB_REPORTING_DRIVER`, `DB_REPORTING_CHARSET`. Tanımlı olmayan alanlar `DB_*` değerlerinden gelir; hiçbiri yoksa `InvalidArgumentException`.
- `ConnectionManager::set($name, $nsql)` hazır örneği kaydeder, `purge($name)` bağlantıyı bırakır, `reset()` her şeyi sıfırlar.
- `new Nsql(...)` artık `port:` parametresi de alır.

### Okuma/yazma ayrımı

```env
READ_WRITE_SPLIT=true
DB_READ_HOST=replica1,replica2   # birden fazlaysa rastgele seçilir
# DB_READ_PORT / DB_READ_USER / DB_READ_PASS / DB_READ_NAME (verilmezse DB_* kullanılır)
READ_WRITE_STICKY=true
READ_WRITE_STICKY_SECONDS=0      # >0: yazmadan N sn sonra okumalar tekrar replica'ya (v2.4.0+)
```

veya örnek bazında:

```php
$db->set_read_replica(['host' => ['replica1', 'replica2'], 'user' => 'ro', 'pass' => '...']);
$db->set_read_replica(null);   // ayrımı kapat
```

Yönlendirme kuralları:

| Sorgu | Hedef |
|-------|-------|
| `SELECT`, `WITH` (DML içermeyen), `SHOW`, `DESCRIBE`, `EXPLAIN`; `get_yield()` dahil | replica |
| `INSERT` / `UPDATE` / `DELETE` / DDL | primary |
| Transaction içindeki her sorgu | primary |
| `FOR UPDATE`, `FOR SHARE`, `LOCK IN SHARE MODE` | primary |
| Bu örnekte yazma yapıldıktan sonraki okumalar (`READ_WRITE_STICKY=true`; `READ_WRITE_STICKY_SECONDS` > 0 ise o süre boyunca) | primary |

- `stick_to_primary(true|false)` sticky durumunu elle yönetir (ör. istek başında `false`).
- Query cache, `on_query()` dinleyicileri, PSR-3 logger ve `THROW_ON_ERROR` primary'de kalır; replica'daki hata `get_last_error()` / `QueryException` olarak primary üzerinden görünür.
- Replica'ya bağlanılamazsa `warning` loglanır ve sorgular primary'de çalışır (`uses_read_replica()` false döner).
- Replica bağlantısı çalışma sırasında kopar ve yeniden kurulamazsa da aynı şekilde: o okuma primary'de tekrarlanır, sonraki okumalar primary'de çalışır; `set_read_replica()` ile yeniden açılır (v2.3.0+).

## 📊 Yeni İstatistik API'leri (v1.4)

### Tüm İstatistikleri Alma

```php
// Tüm istatistikleri tek API'de alma
$allStats = $db->get_all_stats();

// Dönen yapı:
[
    'memory' => [...],           // Bellek istatistikleri
    'cache' => [...],           // Cache istatistikleri
    'query_analyzer' => [...],  // Query analyzer istatistikleri
    'connection_pool' => [...]  // Connection pool istatistikleri
]
```

### Cache İstatistikleri

```php
// Tüm cache istatistikleri
$cacheStats = $db->get_all_cache_stats();

// Query cache istatistikleri
$queryCacheStats = $cacheStats['query_cache'];
echo "Query Cache Hit Rate: " . $queryCacheStats['hit_rate'] . "%\n";
echo "Query Cache Size: " . $queryCacheStats['size'] . "/" . $queryCacheStats['limit'] . "\n";

// Statement cache istatistikleri
$statementCacheStats = $cacheStats['statement_cache'];
echo "Statement Cache Hit Rate: " . $statementCacheStats['hit_rate'] . "%\n";
```

### Query Analyzer İstatistikleri

Query analyzer regex kalıplarıyla riskli (WHERE'siz DELETE, DROP …), yavaş ve şüpheli sorguları raporlayan bir **tanı aracıdır**; sorgu yürütmeye otomatik bağlı değildir ve SQL injection'ı engellemez. Kullanıcı girdisini her zaman parametre olarak bağlayın.

```php
// Sorguyu çalıştırmadan denetle
$report = $db->analyze_sql('DELETE FROM users');
// ['issues' => [['type' => 'delete_without_where', 'risk_level' => 'critical', ...]], 'risk_score' => ..., 'recommendations' => [...]]
```

```php
// Query analyzer istatistikleri
$analyzerStats = $db->get_query_analyzer_stats();

echo "Analysis Enabled: " . ($analyzerStats['enabled'] ? 'Yes' : 'No') . "\n";
echo "Cache Size: " . $analyzerStats['cache_size'] . "\n";
echo "Cache Hit Rate: " . $analyzerStats['cache_hit_rate'] . "%\n";
echo "Total Analyses: " . $analyzerStats['total_analyses'] . "\n";

// Query analyzer cache'ini temizle
$db->clear_query_analyzer_cache();
```

### Memory İstatistikleri

```php
// Bellek istatistikleri
$memoryStats = $db->get_memory_stats();

echo "Current Memory: " . $memoryStats['current_usage'] . " bytes\n";
echo "Peak Memory: " . $memoryStats['peak_usage'] . " bytes\n";
echo "Current Chunk Size: " . $memoryStats['current_chunk_size'] . "\n";
echo "Warning Count: " . $memoryStats['warning_count'] . "\n";
echo "Critical Count: " . $memoryStats['critical_count'] . "\n";
```

### Connection Pool İstatistikleri

```php
// Connection pool istatistikleri
$poolStats = $db->get_pool_stats();

echo "Total Connections: " . $poolStats['total_connections'] . "\n";
echo "Active Connections: " . $poolStats['active_connections'] . "\n";
echo "Idle Connections: " . $poolStats['idle_connections'] . "\n";
echo "Peak Connections: " . $poolStats['peak_connections'] . "\n";
echo "Connection Errors: " . $poolStats['connection_errors'] . "\n";
```

---

Bu API referansı nsql kütüphanesinin tüm özelliklerini kapsamlı bir şekilde açıklamaktadır. Daha fazla bilgi için [Kullanım Klavuzu](kullanim-klavuzu.md) ve [Teknik Detaylar](teknik-detay.md) dokümantasyonlarına bakın.
