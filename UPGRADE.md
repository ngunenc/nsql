# Yükseltme Rehberi

## 3.5 → 4.0

### `insert()` artık `false` döndürmez (#74)

```php
// 3.x (THROW_ON_ERROR=false)
if ($db->insert($sql, $params) === false) {
    echo $db->get_last_error();
}

// 4.0
try {
    $id = $db->insert($sql, $params);
} catch (\nsql\database\exceptions\QueryException $e) {
    echo $e->getMessage();
}
```

- Başarıda dönüş aynıdır; `insert_get_id()` `insert()` ile eşdeğerdir.
- `if (! $db->insert(...))` yazmayın: otomatik artan kolonu olmayan tabloda başarılı ekleme `0` döndürür.
- `insert()` metodunu ezen alt sınıf dönüş tipini `int|string` yapmalıdır (`|false` ölümcül hata verir).
- `update()`, `delete()` ve diğer metotların `THROW_ON_ERROR=false` davranışı değişmedi.

### Eski sınıf adları kaldırıldı

| Kaldırılan | Yerine |
|---|---|
| `nsql\database\security\{QueryAnalyzer, SensitiveDataFilter, SqlText}` | `nsql\database\sql\…` |
| `nsql\security\{IpResolver, PhpSecurityAdvisories}` | `nsql\database\support\…` |

### Güvenlik sınıfları ayrı pakette (#110)

`AuditLogger`, `Encryption`, `KeyManager`, `RateLimiter`, `RateLimiterInterface`, `RedisRateLimiter`, `SecurityManager`,
`Session` ve `SessionManager` artık `ngunenc/nsql` ile gelmez. Kullanıyorsanız:

```bash
composer require ngunenc/nsql-security
```

- Ad alanı (`nsql\security`), yapılandırma anahtarları, veritabanı tablosu ve şifreli veri biçimi aynıdır; kod değişikliği gerekmez.
- Anahtar dosyası yine uygulama kökünde (`storage/keys`) aranır.
- `vendor/bin/nsql key:generate` paket kurulu değilse hata verir.
- `ext-openssl` artık `ngunenc/nsql` gereksinimi değildir.

## 3.0 → 3.5

Geriye uyumsuz değişiklik yoktur: `composer update ngunenc/nsql` yeterlidir. Yeni metot adları alt sınıflarınızdaki
metotlarla çakışabilir:

| Sınıfınız | Artık kütüphanede olan adlar |
|---|---|
| `Model` alt sınıfı | `belongs_to_many`, `attach_related`, `detach_related`, `sync_related` (3.1); `paginate`, `cursor_paginate` (3.2) |
| `QueryBuilder` alt sınıfı | `cursor_paginate` (3.2) |
| `BaseMigration` alt sınıfı | `schema` (3.3) |
| `Nsql` alt sınıfı | `insert_get_id` (3.5) |

- `set_logger()` ile PSR-3 logger tanımlıysa model ve migration uyarıları `error_log` yerine ona yazılır (3.1).
- OpenTelemetry için `open-telemetry/api:^1.1` isteğe bağlı olarak ayrıca kurulur (3.4).
- 3.4.1'e güncelleyin: hata mesajı ve SQL maskelemesindeki açıkları kapatır (bkz. [CHANGELOG.md](CHANGELOG.md)).
- `nsql\security\IpResolver` ve `nsql\security\PhpSecurityAdvisories` artık `nsql\database\support` altında; eski adlar 4.0'a kadar çalışır (3.5).
- `insert()` yerine `insert_get_id()` kullanmaya başlayabilirsiniz; 4.0'da `insert()` hata durumunda `false` döndürmeyecek (3.5).

## 2.9 → 3.0

Geriye uyumsuz değişiklikler:

| Kaldırılan | Yerine |
|---|---|
| `ErrorHandlingTrait` ve `protected` yardımcıları (`safe_execute_operation()`, `execute_with_retry()`, `is_recoverable_error()`, `handle_*_exception()`, `handle_throwable()`, `convert_to_database_exception()`, `collect_error_context()`) | `safe_execute()` |
| `begin_transaction()` / `commit_transaction()` / `rollback_transaction()` | `begin()` / `commit()` / `rollback()` |
| `SecurityManager::enforce_prepared_statement()`, `check_query_security()`, `prepare_safe_query()` | bağlı parametre (`?` / `:ad`) ve QueryBuilder |
| `SecurityManager::sanitize_sql_params()` | `validate_sql_params()` |
| `SecurityManager::secure_session_start()` | `nsql\security\Session::start()` |
| `preload_query()`, `warm_cache_for_table()`, `warm_cache_all_tables()`, `set_cache_warming_strategy()` | `register_warm_query()` + `warm_cache()` |

**Yerleşik veritabanı varsayılanları kaldırıldı.** 2.x, ayar yoksa `localhost` / `nsql` / `root` / boş parola deniyordu.
Artık `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS` değerlerini `.env` veya ortam değişkeni olarak tanımlayın (parolasız
kullanıcı için `DB_PASS=`; SQLite'ta yalnızca `DB_NAME`). Eksikse `ConnectionException` eksik anahtarları listeler.
Constructor'a veya DSN'e verilen değerler için ayar gerekmez.

`Model::all()` artık satır nesneleri (`stdClass`) yerine model örnekleri döndürür (`get()` ile aynı). `$row->kolon` erişimi çalışmaya devam eder, ancak cast ve accessor uygulanır; `json_encode()` `to_array()` çıktısını verir; `(array) $row` veya `get_object_vars($row)` kullanan kod `$model->to_array()` kullanmalıdır.

**1.x `snake_case` sınıf adları kaldırıldı** (`nsql\database\query_builder`, `nsql\security\session_manager` vb.); eski → yeni
tablosu "Sınıf adları (PascalCase)" bölümündedir. `new nsql()` ve `config::get()` yazımlarını da `Nsql` / `Config` yapın:
sınıf dosyası henüz yüklenmemişse, büyük/küçük harf duyarlı dosya sistemlerinde (Linux) küçük harfli ad bulunamaz.

**`nsql\database\security` → `nsql\database\sql`:** `QueryAnalyzer`, `SensitiveDataFilter` ve `SqlText` taşındı. Eski adlar
3.x boyunca takma ad olarak çalışır, 4.0'da kaldırılacak; `use` satırlarını güncelleyin.

**Session / CSRF / XSS kısayolları `Nsql`'den çıkarıldı:**

| 2.x | 3.0 |
|---|---|
| `Nsql::secure_session_start($config)` | `nsql\security\Session::start($config)` |
| `Nsql::session($config)` | `Session::manager($config)` |
| `Nsql::session_login()` | `Session::login()` |
| `Nsql::end_session()` | `Session::end()` |
| `Nsql::csrf_token()` | `Session::csrf_token()` |
| `Nsql::validate_csrf($token, $consume)` | `Session::validate_csrf($token, $consume)` |
| `Nsql::escape_html($value)` | `nsql\security\SecurityManager::escape_html($value)` |

`$db->csrf_token()` gibi örnek üzerinden yapılan çağrıları ve `Nsql` alt sınıflarındaki `static::` çağrılarını da arayın.

**Dağıtım:** `src/` altında dosyalar taşındı ve silindi. Güncellerken eski `src/` dizinini temizleyip yeniden kopyalayın (`scripts/sync_production.php` hedefteki fazla dosyaları silmez), ardından `composer dump-autoload` çalıştırın.

`SecurityManager::validate_sql_params()` içindeki şüpheli kalıp denetimi (strict modda istisna) bilerek korunur. Yalnızca tespit ve audit içindir; SQL injection koruması bağlı parametre ve QueryBuilder ile sağlanır.

## 2.8 → 2.9

Kod değişikliği gerekmez. Davranış değişiklikleri:

- `Validator` `integer` kuralı negatif tamsayı metnini (`"-5"`) kabul eder.
- Birden çok tabloyu okuyan sorgunun cache süresi artık tabloların en kısa TTL'idir.
- CLI bilinmeyen seçenekte hata verir (çıkış kodu 1). `vendor/bin/nsql` çağıran betiklerdeki fazladan seçenekleri kaldırın.
- `get_yield()` / `get_chunk()` döngüleri `gc_collect_cycles()` çağırmaz; döngüsel başvuru üreten uzun akışlarda gerekiyorsa kendiniz çağırın.
- `scripts/sync_production.php` kopyalama hatasında 1 koduyla çıkar.

3.0'da kaldırılacak (2.9'da `@deprecated` işaretli):

| Kaldırılacak | Yerine |
|---|---|
| `ErrorHandlingTrait` yardımcıları | `safe_execute()` |
| `begin_transaction()` / `commit_transaction()` / `rollback_transaction()` | `begin()` / `commit()` / `rollback()` |
| `SecurityManager::enforce_prepared_statement()`, `check_query_security()`, `prepare_safe_query()`, `sanitize_sql_params()` | bağlı parametre ve QueryBuilder |
| `preload_query()`, `warm_cache_for_table()`, `warm_cache_all_tables()` | `register_warm_query()` + `warm_cache()` |

## 2.8.1 → 2.8.2

Kod değişikliği gerekmez. `sql_injection_attempt` ve `SecurityManager` SQL uyarı audit kayıtları daha fazla maskelenir; bu kayıtları ayrıştıran araçlarınız varsa kontrol edin.

## 2.8.0 → 2.8.1

Kod değişikliği gerekmez. Dikkat edilecekler:

- `warm_cache*()` artık başarısız sorguda `success: false` döner.
- `union()` veya takma adlı `having()` sorgusunda `pluck()` / `value()` yalnızca `select()` listesindeki kolonları okur. İstenen kolon sonuçta yoksa `InvalidArgumentException` atılır.
- `SecurityManager` artık yapılandırılan rate limiter sürücüsünü kullanır (Redis seçiliyse sınırlar Redis'te tutulur).
- `composer test` ve `test:setup` / `test:cleanup`, `DB_NAME` `_test` ile bitmiyor veya `_test_` içermiyorsa durur.

## 2.7.0 → 2.8.0

Davranış değişikliği içerir (öneri: minor sürüm). Ayrıntı: [CHANGELOG.md](CHANGELOG.md).

| Değişiklik | Etkilenen | Yapılacak |
|------------|-----------|-----------|
| ORM `save()`: UPDATE 0 satır etkiler ve satır yoksa `false` (önceden `true`) | `ORM_TRACK_EXISTS=false` iken var olmayan anahtarla kaydedilen yüklenmemiş model; satırı arada silinmiş model | Dönüş değerini kontrol edin; yeni kayıt için `ORM_TRACK_EXISTS=true` veya `protected ?bool $track_exists = true;` |
| Production kimlik bilgisi denetimi | `ENV=production` (veya `ENV` yokken `APP_ENV=production`) ile boş kullanıcı ya da `root` + boş parola kullanan kurulumlar | `DB_USER` / `DB_PASS` ayarlayın; bilinçli kullanım için `DB_ALLOW_INSECURE_CREDENTIALS=true` |
| `Config::default_values()` artık `DB_PORT` / `DB_CHARSET` içermez | Ayarlanmamışken `Config::get('db_port')` / `Config::get('db_charset')` değerine güvenen kod (`null` döner) | Varsayılanı kendiniz verin: `Config::get('db_port', 3306)` |
| QueryBuilder `join()` operatör kümesi daraldı | `join(..., 'LIKE' / 'IN' / 'IS' ...)` çağrıları | Closure biçimini kullanın |
| `chunk()` / `chunk_by_id()` NULL anahtarda `InvalidArgumentException` | NULL içeren kolonla parçalama (önceden sonsuz döngü) | NULL olmayan benzersiz kolon seçin |
| `batch_update()` satırları gruplayıp tek ifadede yazar | `on_query` dinleyicisinde satır başına UPDATE bekleyen kod | Olay sayısına değil sonuca güvenin |
| `var_dump($db)` / `print_r($db)` parolayı maskeler | Dump çıktısını ayrıştıran kod | Gerek yok |
| `ext-pdo`, `ext-openssl`, `ext-mbstring` Composer gereksinimi | Bu eklentiler olmadan kurulum yapan ortamlar | Eklentileri etkinleştirin |
| Deprecated: `SecurityManager::sanitize_sql_params()`, `prepare_safe_query()`; protected `safe_execute_operation()`, `execute_with_retry()`, `is_recoverable_error()` | Bu metotları çağıran kod | Bağlı parametre / `validate_sql_params()` / `safe_execute()`; 3.0'da kaldırılacak |
| `src/database/templates/debug_template.php` silindi | Dosyayı doğrudan `include` eden kod (kütüphane kullanmıyordu) | `$db->debug()` kullanın |

## 2.6.0 → 2.7.0

Minor sürüm; geriye uyumlu, yalnızca yeni API eklendi. Kontrol edilecek noktalar:

| Değişiklik | Etkilenen | Yapılacak |
|------------|-----------|-----------|
| `get_row()` / `get_results()` üçüncü parametre `$output` (`Nsql::OBJECT` varsayılan) | Üçüncü parametreye `PDO::FETCH_*` geçen kod (önceden yok sayılıyordu) | Davranış değişmedi, yine nesne döner. Dizi için `Nsql::ARRAY_A` / `Nsql::ARRAY_N` kullanın |
| `get_row()` dönüş tipi `object\|array\|null` | `Nsql`'i genişletip `get_row()`'u override eden alt sınıflar | İmzayı `(string $query, array $params = [], string\|int $output = self::OBJECT): object\|array\|null` olarak güncelleyin |
| Yeni public metodlar: `get_var`, `get_col`, `rows_affected` | `Nsql` alt sınıfında aynı adla metod tanımlayan kod | Çakışan metodu yeniden adlandırın |

## 2.5.3 → 2.6.0

Minor sürüm; iki uyumluluk değişikliği:

| Değişiklik | Etkilenen | Yapılacak |
|------------|-----------|-----------|
| Asgari PHP 8.2 | PHP 8.1 kullananlar | PHP'yi 8.2.35+ sürümüne yükseltin; yükseltemiyorsanız `^2.5.3`'te kalın |
| QueryBuilder `?` placeholder üretir; `get_params()` / `compile()[1]` liste döndürür | `get_query()` çıktısını `:__p0` içeren metinle karşılaştıran testler; `get_params()[':__p0']` gibi anahtarla erişen kod | Parametrelere sırayla erişin (`get_params()[0]`). `$db->get_results($qb->get_query(), $qb->get_params())` değişmeden çalışır |
| Raw SQL'de çıplak `?` → `InvalidArgumentException` | `where_raw('id = ?')` gibi (zaten çalışmayan) kullanım; PostgreSQL jsonb `?` operatörü | Değerleri isimli binding ile verin (`where_raw('id = :id', ['id' => 1])`); jsonb için `??` (PHP 8.4+) veya `jsonb_exists()` |

## 2.5.2 → 2.5.3

Patch sürüm. Kontrol edilecek davranış farkları:

| Değişiklik | Etkilenen | Yapılacak |
|------------|-----------|-----------|
| `paginate()` `per_page`'i `PAGINATE_MAX_PER_PAGE` (1000) ile sınırlar | 1000'den büyük sayfa isteyen kod | `PAGINATE_MAX_PER_PAGE` değerini artırın veya `0` (sınırsız) yapın; dönen `per_page` uygulanan değeri gösterir |
| Son sayfadan sonraki sayfa boş `data` döndürür | Taşan sayfa numarasında exception bekleyen kod | İşlem gerekmez |
| `upsert()` büyük veride birden çok ifade ve transaction kullanır | Etkilenen satır sayısını tek ifadeden bekleyen kod | Dönüş değeri parçaların toplamıdır |
| Log dosyaları 0640, dizinler 0750 | Logları web sunucusundan farklı, gruba dahil olmayan bir kullanıcıyla okuyan araçlar | Okuyucu kullanıcıyı dosyanın grubuna ekleyin |
| Süresi dolmuş cache taraması en az 60 sn arayla | `CACHE_CLEANUP_PROBABILITY=100` ile her yazmada tarama bekleyen testler | `CACHE_CLEANUP_INTERVAL=0` |

## 2.5.1 → 2.5.2

Patch sürüm; kütüphane API'si değişmedi. Asıl yapılacak iş sunucu tarafında:

| Değişiklik | Etkilenen | Yapılacak |
|------------|-----------|-----------|
| PHP2Shell (CVE-2026-109618 / 109619): PHP yorumlayıcısında RCE | 8.2.35, 8.3.36, 8.4.27, 8.5.12 öncesi tüm PHP kurulumları | PHP'yi güncelleyin, PHP-FPM / Apache'yi yeniden başlatın; gerekmiyorsa `session.upload_progress.enabled=0` |
| PHP 8.1 güvenlik desteği bitti | 8.1 kullananlar | 8.2+ sürümüne geçin; 8.1 desteği sonraki minor sürümde bırakılacak |
| `HealthCheck::check()` yanıtında yeni `checks.php` alanı | Yanıt anahtarlarını birebir karşılaştıran izleme araçları | Alanı kabul edin; genel `status` bu alandan etkilenmez |
| Yamasız PHP'de pgsql + `ATTR_EMULATE_PREPARES` WARNING | Emülasyonu bilerek açan PostgreSQL kullanıcıları | Emülasyonu kapatın veya PHP'yi 8.2.30 / 8.3.29 / 8.4.16 / 8.5.1+ sürümüne güncelleyin |
| Docker imajı `php:8.4.27-fpm` | `docker-compose` ile geliştirme yapanlar | `docker compose build --pull` |

## 2.5.0 → 2.5.1

Patch sürüm; güvenlik ve hata düzeltmeleri. Kontrol edilecek davranış farkları:

| Değişiklik | Etkilenen | Yapılacak |
|------------|-----------|-----------|
| `$fillable` / `$guarded` harf büyüklüğüne duyarsız; anahtar fillable'daki yazıma çevrilir | `['Name' => …]` ile atayıp attribute'u `Name` adıyla okuyan kod | Attribute'u fillable'daki adla okuyun (`$m->name`) |
| İlişki metodu: dönüş tipi bildirilmiş ve gövdede `belongs_to(` / `has_one(` / `has_many(` çağrısı | Dönüş tipi olmayan veya ilişkiyi yardımcı metodla kuran modeller (`$m->posts` `null` döner, `load()` `InvalidArgumentException`) | Dönüş tipi ekleyin (`: array`, `: ?Author`) veya `protected ?array $allowed_relations = ['posts'];` |
| `enable_query_analysis()` WHERE'li DELETE/UPDATE'i engellemez; `UNION SELECT` ve `OR 1=1` artık `high` (kritik değil) | Analizin bu sorguları engellemesine güvenen kod | Koruma parametre bağlamadır; analiz tanı aracıdır |
| `batch_update()` anahtarsız satırda `QueryException` | Anahtarı olmayan satırların atlanmasına güvenen kod | Satırları göndermeden önce filtreleyin |
| `debug()` debug modu kapalıyken HTML basmaz, `E_USER_NOTICE` verir | Uyarı kutusunu sayfada bekleyen kod; notice'i exception'a çeviren hata işleyicileri | Debug modunu açın veya `debug()` çağrısını kaldırın |
| Memcached tag listesi JSON string | Tag anahtarlarını doğrudan okuyan araçlar | Eski dizi biçimi okunmaya devam eder; işlem gerekmez |
| Paylaşılan query cache store'a yazılamazsa WARNING ve süreç store'u geçici olarak kullanmaz | Redis/Memcached kesintisi | İşlem gerekmez; store geri gelince bekleyen geçersiz kılmalar yazılır |

Yeni ve isteğe bağlı: `ORM_STRICT_ASSIGNMENT`, `Model::$allowed_relations`, `Nsql::get_query_stats()`, `ConnectionManager::add()` `options` / `dsn_params`.

## 2.4.1 → 2.5.0

Minor sürüm; güvenlik düzeltmeleri bazı davranışları değiştirir. Kontrol edilecek farklar:

| Değişiklik | Etkilenen | Yapılacak |
|------------|-----------|-----------|
| `Validator` liste / parametreli kuralları (`['required','email']`, `'min:18'`) uygular | Bu biçimi kullanan ve (hatalı olarak) her girdiyi kabul eden formlar | Girdi artık gerçekten doğrulanır; boş bırakılabilen alanlara `nullable` ekleyin |
| Bilinmeyen `Validator` kuralı `LogicException` | Yazım hatalı kural adı veya `'kural' => 'strlen'` gibi string callable kullanan kod | Kural adını düzeltin; özel kural için closure / invokable nesne verin. `validate_many()` bu hatayı yakalamaz |
| `url` kuralı yalnızca http/https | `ftp://`, `mailto:` vb. kabul etmesi gereken alanlar | `'url' => ['http', 'https', 'ftp']` |
| `secure_session_start()` oturum kontrollerini otomatik uygular | 30 dk boşta kalan, 12 saati aşan veya User-Agent'ı değişen oturumlar | Kullanıcı yeni (boş) oturumla devam eder. Süreleri `lifetime` / `max_lifetime` ile ayarlayın; eski davranış: `'auto_validate' => false` |
| `session.use_strict_mode=1` | Sunucuda olmayan oturum ID'sini kendisi üreten / ileten entegrasyonlar | ID'yi PHP'ye üretin (`session_create_id()`) |
| `Nsql::session()` farklı ayarla tekrar çağrılınca `LogicException` | Ayarları birden fazla yerde veren kod | Ayarları ilk `secure_session_start()` çağrısında verin |
| Anahtar `ENCRYPTION_KEY` / `.env`'den geliyorsa `rotate_key()` `LogicException` | Bu durumda `rotate_key()` çağıran betikler | Elle döndürün: yeni anahtar `ENCRYPTION_KEY`, eskiler `ENCRYPTION_PREVIOUS_KEYS` (bkz. `storage/keys/README.md`). Önceki rotasyonlarda dosyaya yazılan anahtar otomatik olarak çözme listesine eklenir |
| `Nsql::connect()` DSN parametrelerini korur | `sslmode=require` vb. DSN'i olup TLS'siz çalışan bağlantılar | Sunucu TLS desteklemiyorsa DSN'den kaldırın; bağlantı artık istenen modda kurulur |
| `Nsql::connect()` argüman verilmezse DSN'deki `user`/`password`'ü kullanır | DSN'de kimlik bilgisi olup `DB_USER`/`DB_PASS`'in kullanılmasına güvenen kod | İstenen kimliği argüman olarak verin |
| DSN değerinde `;` → `InvalidArgumentException` | `;` içeren veritabanı / host adı | Adı değiştirin (PDO DSN'inde kaçış yoktur) |
| `.env` önce giriş betiğinin dizininden aranır; herkesin yazabildiği CWD atlanır | Betiği başka bir projenin dizininden çalıştırıp CWD'deki `.env`'e güvenen kurulumlar | `NSQL_PROJECT_ROOT` veya `Config::set_project_root()` kullanın |
| Monitoring token'ı en az 16 karakter | Kısa `NSQL_MONITORING_TOKEN` | Uzun rastgele token üretin: `php -r "echo bin2hex(random_bytes(24));"` |
| Audit log `SID` alanı `sha256:` özeti | Audit satırındaki session ID'yi oturum deposuyla eşleştiren araçlar | `substr(hash('sha256', $id), 0, 16)` ile karşılaştırın |
| Sürücü hata mesajı / yavaş sorgu SQL'i log'da maskeli | Log'daki değerden hata ayıklayan süreçler | Değer `QueryException` mesajında ve `get_last_error()`'da duruyor |
| `get_yield(unbuffered: false)` ORDER BY yoksa WARNING loglar | Sırasız buffered akış | Benzersiz kolona göre `ORDER BY` ekleyin veya `chunk_by_id()` kullanın |
| `GET_LOCK`, `pg_advisory_*`, `nextval`, `LAST_INSERT_ID` içeren SELECT primary'de | Read replica kullananlar | İşlem gerekmez; kilitler ve sequence'ler artık doğru sunucuda |
| RateLimiter: 128 karakterden uzun kimlik özetlenir; yeni MySQL tablosunda büyük/küçük harf duyarlı | Uzun kimlik veya kimliği yalnızca harf büyüklüğüyle ayrılan istemciler | Uzun kimliklerin kovası bir kez sıfırlanır. Mevcut tabloda harf duyarlılığı için: `ALTER TABLE rate_limits MODIFY identifier VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL` |
| Docker örneği: web kökü `docker/public`, nginx `127.0.0.1:8080` | `docker-compose.yml` ile geliştirme yapanlar | Adres `http://localhost:8080`; uygulama dosyalarınızı `docker/public` altından çağırın |

Yeni ve isteğe bağlı: `where_like()`, `Nsql::session_login()`, `DB_SSLMODE` / `DB_SSL_CA` ailesi, `ENCRYPTION_PREVIOUS_KEYS`, `TRUSTED_PROXY_HEADERS`, `Validator` `nullable`.

## 2.4.0 → 2.4.1

Patch sürüm; hata ve güvenlik düzeltmeleri. Kontrol edilecek davranış farkları:

| Değişiklik | Etkilenen | Yapılacak |
|------------|-----------|-----------|
| Soft delete ve ilişki anahtarı koşulları kullanıcı koşullarından ayrı AND'lenir: `(deleted_at IS NULL) AND (a OR b)` | Soft delete'li modelde `or_where()` ile silinmiş kayıtları (hatalı davranışla) alan kod; derlenen SQL'i metin olarak karşılaştıran testler | Silinmişler dahil sorgu için `query_with_trashed()` kullanın; SQL'de kısıtlar artık parantezli ve en başta |
| Raw SQL'de geçmeyen binding `InvalidArgumentException` verir | `where_raw()`, `having_raw()`, `QueryBuilder::raw()` çağrısına SQL'de kullanılmayan binding veren kod | Kullanılmayan binding'i kaldırın (önceden sorgu çalışırken PDO hatası veriyordu) |
| Aynı raw binding adı her geçişte ayrı placeholder alır | `get_params()` çıktısının sayısını kontrol eden testler | İşlem gerekmez |
| `enable_query_analysis()` her sorgudan önce çalışır | Analizi açık bırakıp DDL / WHERE'siz `DELETE` çalıştıran kod (migration dahil) | Analizi yalnızca gerekli bölümde açın veya `disable_query_analysis()` ile kapatın |
| `Model::to_json()` kodlama hatasında `JsonException` fırlatır | Geçersiz UTF-8 içeren attribute'larda boş string bekleyen kod | Veriyi düzeltin veya exception'ı yakalayın |
| `commit()` exception'ında açık transaction geri alınır | Başarısız commit sonrası aynı bağlantıda transaction'a devam etmeye çalışan kod | İşlemi baştan tekrarlayın (`transaction()` deadlock'ta bunu zaten yapar) |

## 2.3.0 → 2.4.0

Minor sürüm; yeni özellikler isteğe bağlıdır. Kontrol edilecek davranış farkları:

| Değişiklik | Etkilenen | Yapılacak |
|------------|-----------|-----------|
| `.env`'de tırnaksız değerdeki ` #` yorum sayılır (#93) | Değerinde boşluk + `#` geçen tırnaksız satırlar (ör. `DB_PASS=abc #123`) | Değeri tırnak içine alın: `DB_PASS="abc #123"`. Boşluksuz `#` (`ab#cd`) değişmedi |
| `export ANAHTAR=...` satırları okunur (#93) | `.env`'de `export` önekli satır bulunduran ve bunların yok sayılmasına güvenen kurulumlar | İşlem gerekmez; önceden `EXPORT ANAHTAR` adıyla yükleniyordu |
| `migrate_to('X')` X'i de çalıştırır | `migrate_to()`'yu "X'ten öncekiler" anlamında kullanan betikler | Bir önceki migration adını verin |
| Log satırlarında `\r` / `\n` kaçırılır | Metin formatlı log'u (`Logger` structured=false, `AuditLogger`) satır satır ayrıştıran araçlar | Çok satırlı mesajlar artık tek satırda `\n` olarak görünür |
| ORM kanca adları (`on_saving`, `on_deleted` …) (#113) | Modelinde bu adlarla farklı imzalı metot tanımlayan sınıflar | Metotları yeniden adlandırın veya kanca imzasına uyun (`?bool` / `void`) |

Yeni ve isteğe bağlı: `Encryption` bağlam parametresi ve `ENCRYPTION_ALLOW_V1` (#112), `RedisRateLimiter` / `RATE_LIMIT_DRIVER` (#111), `READ_WRITE_STICKY_SECONDS` (#90), `ENV_OVERRIDES_DOTENV` (#93), `$lock_version_column` (#113).

## 2.2.3 → 2.3.0

Minor sürüm; yeni özellikler isteğe bağlıdır. Kontrol edilecek davranış farkları:

| Değişiklik | Etkilenen | Yapılacak |
|------------|-----------|-----------|
| ORM `save()` yüklenmiş modelde yalnızca değişen kolonları yazar; değişiklik yoksa sorgu çalışmaz (#88) | Değişiklik olmadan `save()` çağırıp `updated_at`'in güncellenmesine ("touch") güvenen kod | `updated_at`'i açıkça atayın: `$model->set_attribute('updated_at', date('Y-m-d H:i:s'))->save()` |
| `Model::exists()` metodu eklendi (#88) | Kendi modelinde `exists()` adlı metot tanımlayan sınıflar | Metodu yeniden adlandırın (imza uyuşmazlığı fatal error verir) |
| `ORM_TRACK_EXISTS` (varsayılan `false`) (#88) | UUID / doğal anahtarlı modeller | Yeni modelin INSERT edilmesi için `ORM_TRACK_EXISTS=true` veya modelde `protected ?bool $track_exists = true;`. `true` iken var olan satırı güncellemek için önce `find()` kullanın |
| Paylaşılan cache'te süreç içi isabet doğrulanır (#103) | `QUERY_CACHE_DRIVER=redis` / `memcached` / `set_query_cache_store()` kullananlar | Her isabet store'a bir `getMultiple` yapar. Kısa ömürlü FPM isteklerinde ek maliyeti istemiyorsanız `QUERY_CACHE_LOCAL_VERIFY=false` |
| Replica koptuğunda primary'ye düşme (#105) | Replica hatasını exception olarak bekleyen kod | Hata artık `warning` loglanıp okuma primary'de çalışır; `uses_read_replica()` false olur. Yeniden açmak için `set_read_replica()` |
| Migration kilidi ve transaction (#87) | PostgreSQL/SQLite'ta `CREATE INDEX CONCURRENTLY` gibi transaction dışı işlem yapan migration'lar; MySQL'de `GET_LOCK` yetkisi | İlgili migration'da `within_transaction()` metodunu `false` döndürecek şekilde ezin. Eşzamanlı ikinci migrate `MIGRATION_LOCK_TIMEOUT` (60 sn) bekler |
| `table('ad takma_ad')` takma ad olarak yorumlanır (#106) | Boşluk içeren tablo argümanını hata olarak bekleyen kod | Takma adlı tabloda `insert/update/delete/upsert/increment` `LogicException` verir |
| MySQL 8.0.19+ upsert sözdizimi (#91) | `upsert()` sonucu SQL'i (`get_query()` / log) metin olarak karşılaştıran testler | `VALUES(kolon)` yerine `AS nsql_new(...)` ve `nsql_cN` görülür; raw ifadelerdeki çıplak kolon adı yine mevcut satırı gösterir |
| `env.example` kaldırıldı (#95) | Bu dosyayı kopyalayan kurulum betikleri | `.env.example` kullanın |
| CLI hataları STDERR'e yazılır (#95) | `nsql` çıktısını yalnızca STDOUT'tan okuyan betikler | `2>&1` ile birleştirin; çıkış kodu değişmedi (1) |

## 2.2.2 → 2.2.3

Patch sürümü; public API kırılmadı.

| Değişiklik | Etkilenen | Yapılacak |
|------------|-----------|-----------|
| `query()` statement cache'i kullanmaz (#96) | `query()` ile her çağrıda aynı `PDOStatement` nesnesinin döndüğüne güvenen kod | Her çağrı yeni statement döndürür; nesne kimliğine güvenmeyin. `get_results()` / `get_row()` cache'i kullanmaya devam eder |
| `Nsql` constructor'ına `?array $options = null` eklendi (#98) | `Nsql`'i genişletip constructor'ı override eden ve `Nsql::connect()` kullanan alt sınıflar | `connect()` örneği `options:` adlı argümanla oluşturur; constructor'ınıza `?array $options = null` ekleyip `parent::__construct()`'a iletin |
| `connect()` seçenekleri bağlantıdan önce uygulanır (#98) | `connect()`'e yalnızca bağlantı sonrası ayarlanabilen seçenek verenler | İşlem gerekmez; seçenekler artık etkili. Farklı seçenekler ayrı havuz kullanır |
| PDO öznitelikleri doğru anahtarla geçer (#98) | `CONNECTION_TIMEOUT` ayarına güvenen uygulamalar | Zaman aşımı artık gerçekten uygulanır; çok düşük değerleri kontrol edin |
| `connect('sqlite:…')` tam yolu kullanır (#98) | `connect()` ile SQLite'a tam yolla bağlanan uygulamalar | Önceden veritabanı çalışma dizininde aynı adla açılıyordu; o dosyada veri varsa doğru yola taşıyın |
| `full_join()` desteklenmeyen sürücüde `LogicException` (#101) | MySQL / eski SQLite'ta `full_join()` çağıran kod | Önceden de SQL hatası alıyordunuz; LEFT/RIGHT JOIN + `union()` kullanın |

## 2.2.1 → 2.2.2

Patch sürümü; public API değişmedi.

| Değişiklik | Etkilenen | Yapılacak |
|------------|-----------|-----------|
| Türetilmiş tablolu sorgular cache'lenir (#89) | `QUERY_CACHE_ENABLED=true` ve `FROM (SELECT ...)` / `count()` + `group_by` kullanan uygulamalar | İşlem gerekmez; bu sorgular artık cache'ten döner ve tablo yazmalarında geçersiz olur |
| Sorgu başı ayarlar örnek bazında önbellekte (#89) | Ayarı `putenv()` ile çalışma anında değiştiren kod | `Config::set()` veya `Config::refresh()` kullanın; yalnızca `putenv()` mevcut `Nsql` örneğine yansımaz |
| `CacheTrait` `get_transaction_level()` ister (#94) | Dahili trait'i kendi sınıfında kullanan kod (desteklenen API değil) | Sınıfa `get_transaction_level(): int` ekleyin |

## 2.2.0 → 2.2.1

Patch sürümü; public API kırılmadı. Aşağıdaki davranış değişikliklerini kontrol edin:

| Değişiklik | Etkilenen | Yapılacak |
|------------|-----------|-----------|
| Session fingerprint'te `Accept-Language` yok (#86) | `SessionManager` / `secure_session_start()` kullanan uygulamalar | Yükseltme sonrası mevcut oturumlar ilk `validate()` çağrısında bir kez sonlanır (kullanıcı yeniden giriş yapar). Bunu istemiyorsanız geçiş süresince `fingerprint_fields`'e `HTTP_ACCEPT_LANGUAGE`'i ekleyin |
| Tırnaklı `.env` değerleri string kalır (#77) | `DEBUG_MODE="false"`, `DB_PORT="3306"` gibi tırnaklı bool/sayı değerleri | Bool ve sayıları tırnaksız yazın; tırnaklı `"false"` artık string'tir |
| Kimlik bilgisi anahtarları dönüştürülmez (#77) | `*_PASS`, `*_USER`, `*_NAME`, `*_TOKEN`, `*_SECRET`, `*_KEY` değerini int/bool bekleyen kod | Değer her zaman string döner; gerekiyorsa açıkça dönüştürün |
| `batch_insert()` kolon uyumsuzluğunda hata verir (#84) | Satırları farklı kolon kümeleriyle gönderen kod | Eksik kolonlara açıkça `null` verin; kolon sırası farklı olabilir |
| Yazma sorguları bağlantı kopmasında tekrar denenmez (#80) | Kopan bağlantıda `INSERT`/`UPDATE`'in otomatik tekrarına güvenen kod | Hata çağırana iletilir; gerekirse idempotent yazmaları uygulamada tekrar deneyin |
| Havuz istatistik etiketi değişti (#83) | `get_stats()['pools']` anahtarlarını saklayan izleme | Etiketler DSN + kullanıcıdan türetilir; aynı DSN/kullanıcılı havuzlar `-2`, `-3` ekiyle ayrılır |

## 2.1.1 → 2.2.0

Minor sürüm; yeni özellikler isteğe bağlıdır. Kontrol edilecekler:

| Değişiklik | Etkilenen | Yapılacak |
|------------|-----------|-----------|
| `$_SESSION['_token']` artık yok (#70) | Bu anahtarı CSRF veya başka amaçla okuyan kod | `SessionManager::get_csrf_token()` kullanın. Eski oturumlardaki `_token` değeri zararsızdır, kendiliğinden temizlenmez |
| `validate_csrf_token()` dizi / sayı token'ı reddeder | Token'ı string dışında gönderen istemciler | Token'ı form/başlıktan string olarak iletin |
| Havuz doluluk uyarısı (#71) | Aynı süreçte çok sayıda `Nsql` örneği açan uygulamalar | Log'da uyarı görürseniz örnekleri yeniden kullanın (`Nsql::connection()`); README "Bağlantı yaşam döngüsü" |
| `schema:check` `integer` ↔ `tinyint(1)` (#73) | MySQL'de durum kodu için `tinyint(1)` kullanan şemalar | İşlem gerekmez; önceki yanlış alarm kalkar |

## 2.1.0 → 2.1.1

Patch sürümü; public API kırılmadı. Aşağıdaki davranış değişikliklerini kontrol edin:

| Değişiklik | Etkilenen | Yapılacak |
|------------|-----------|-----------|
| `KeyManager` production'da anahtar üretmez (#56) | `ENCRYPTION_KEY` tanımlamadan `Encryption` kullanan kurulumlar. `ENV` tanımlı değilse ortam **production** sayılır | `ENCRYPTION_KEY` tanımlayın; geliştirmede `ENV=development` veya bilerek `ENCRYPTION_KEY_AUTO_GENERATE=true`. Daha önce `storage/keys` altında üretilmiş anahtar dosyası varsa okunmaya devam eder |
| Session ID ilk güvenli kurulumda yenilenir (#55) | Session ID'yi kendisi saklayan / karşılaştıran kod | `secure_session_start()` sonrasında `session_id()` değerini yeniden okuyun |
| Memcached kayıt formatı ve anahtar öneki (#57) | `MemcachedAdapter` | Eski kayıtlar bir kez cache miss olur; işlem gerekmez. Aynı sunucuyu paylaşan uygulamalar için `prefix` parametresi verin |
| Redis `clear()` yalnızca önekli anahtarları siler (#57) | `clear()` ile tüm veritabanını boşalttığını varsayan kod | Gerekirse `FLUSHDB`'yi kendiniz çağırın |
| Query cache store öneki bağlantıya göre (#58) | `set_query_cache_store()` / `QUERY_CACHE_STORE` | Yükseltme sonrası paylaşılan store'daki eski kayıtlar bir kez miss olur |
| `QueryOptimizer::optimize()` SQL'i yeniden yazmaz (#59) | `rewrite` çıktısına güvenen kod | Sorgu artık olduğu gibi döner; index hint'lerde tablo/index adı geçersizse `InvalidArgumentException` |
| `nsql\database\seeds\UserSeeder` kaldırıldı (#67) | Demo seeder'ı doğrudan kullanan kod | `examples/database/seeds/UserSeeder.php`'yi kendi seeds dizininize kopyalayın; şifreleri değiştirin |
| `HealthCheck` yanıtında hata ayrıntısı yok (#68) | Yanıttaki `message` / `error` alanını okuyan izleme | Ayrıntı için `new HealthCheck($db, $logger)` ile PSR-3 logger verin |
| `insert()` / `insert_id()` dönüş tipi `int\|string` (#60) | Sonucu `int` tip ipucuyla karşılayan kod | PHP int aralığı dışındaki ve sayısal olmayan id'ler `string` döner; `(int)` dönüşümü gerekiyorsa açıkça yapın |
| `SELECT ... INTO` primary'de çalışır (#65) | Read/write split | İşlem gerekmez |

## 1.x → 2.0.0

2.0.0, 1.x boyunca bayrak ve takma adlarla duyurulan kırıcı değişiklikleri varsayılan yapar. Metot adları ve
imzaları değişmedi.

### Özet

| Değişiklik | 1.x | 2.0 | 1.x davranışına dönmek |
|------------|-----|-----|------------------------|
| Sorgu hataları ([ayrıntı](#hata-modeli-throw_on_error)) | `null` / `[]` / `false` döner | `QueryException` fırlatılır; `update()`/`delete()` `int` döner | `THROW_ON_ERROR=false` |
| `get_yield()` ([ayrıntı](#get_yield-unbuffered-varsayılan-yield_unbuffered)) | LIMIT/OFFSET parçaları | Tek sorgu, unbuffered akış | `YIELD_UNBUFFERED=false` |
| ORM tablo adı ([ayrıntı](#orm-tablo-adları-orm_table_naming)) | `BlogPost` → `blogposts` | `BlogPost` → `blog_posts` | `ORM_TABLE_NAMING=legacy` |
| Sınıf adları ([ayrıntı](#sınıf-adları-pascalcase)) | `query_builder` | `QueryBuilder` | Gerekmez: eski adlar 2.x boyunca çalışır |
| 1.x takma adları ([ayrıntı](#web-güvenlik-katmanı-namespacei)) | `nsql\database\security\session_manager` | Kaldırıldı | `nsql\security\SessionManager` kullanın |
| `model_not_found_exception` | takma ad | Kaldırıldı | `ModelNotFoundException` kullanın |

### Hızlı geçiş

1. `composer require ngunenc/nsql:^2.0`
2. Önce `.env`'e üç bayrağı `false` / `legacy` olarak ekleyip uygulamanın çalıştığını doğrulayın:
   ```env
   THROW_ON_ERROR=false
   YIELD_UNBUFFERED=false
   ORM_TABLE_NAMING=legacy
   ```
3. Bayrakları tek tek kaldırıp aşağıdaki bölümlere göre kodu uyarlayın.
4. `use nsql\database\security\{security_manager, session_manager, rate_limiter, ip_resolver, encryption, key_manager, audit_logger}`
   satırlarını `nsql\security\...` olarak değiştirin (bu takma adlar artık yok).
5. İsteğe bağlı: `use` satırlarında sınıf adlarını `PascalCase`'e çevirin (3.0'a kadar zorunlu değil).

## Hata modeli (`THROW_ON_ERROR`)

2.0.0'da sorgu hataları varsayılan olarak exception'dır (`THROW_ON_ERROR=true`). Bayrak v1.7.0'dan beri vardır;
`THROW_ON_ERROR=false` 2.x'te 1.x davranışını geri getirir.

### Ne değişiyor?

| Metot | `THROW_ON_ERROR=false` (1.x davranışı) | `THROW_ON_ERROR=true` (2.0 varsayılanı) |
|-------|------------------------------------------|------------------------------------------|
| `query()` | `QueryException` | `QueryException` |
| `get_row()` | `null` | `QueryException` |
| `get_results()` | `[]` | `QueryException` |
| `insert()` | `false` | `QueryException` |
| `update()` / `delete()` | `true` / `false` | etkilenen satır sayısı (`int`) / `QueryException` |
| `get_yield()` / `get_chunk()` / `chunk_by_id()` | sessizce biter | `QueryException` |
| `batch_insert()` / `batch_update()` | `QueryException` (rollback) | `QueryException` (rollback) |
| `safe_execute()` | `RuntimeException` **döndürür** | `RuntimeException` **fırlatır** |

Her iki modda da hata mesajı `get_last_error()` ile okunabilir ve log'a yazılır.
`QueryException::getPrevious()` orijinal `PDOException`'ı, `get_params()` maskelenmiş parametreleri verir.

### Kapatma (1.x davranışı)

```env
THROW_ON_ERROR=false
```

veya örnek bazında:

```php
$db->set_throw_on_error(false);  // null = .env ayarına dön
```

### Kodunuzu uyarlama

```php
// Önce
if ($db->update($sql, $params) === false) {
    log_it($db->get_last_error());
}

// Sonra
try {
    $affected = $db->update($sql, $params); // int
} catch (\nsql\database\exceptions\QueryException $e) {
    log_it($e->getMessage());
}
```

- `update()` / `delete()` dönüşünü `=== true` ile kontrol eden kod `THROW_ON_ERROR=true` iken
  `int` alır. `!== false` veya `try/catch` kullanın. `0` = hata değil, "eşleşen satır yok".
- `safe_execute()` sonucunu `instanceof \Throwable` ile kontrol eden kod `try/catch`'e geçmeli.
- `batch_update()` artık başarısız bir satırı atlamıyor; tüm işlem geri alınıp `QueryException` fırlatılıyor
  (iki modda da).

## Web güvenlik katmanı namespace'i

Veritabanı dışı yardımcılar v1.13.0'da opsiyonel `nsql\security` namespace'ine taşındı. 1.x'teki
`nsql\database\security\*` takma adları **2.0.0'da kaldırıldı**.

| Kaldırıldı (1.x) | 2.0 |
|------------------|------|
| `nsql\database\security\security_manager` | `nsql\security\SecurityManager` |
| `nsql\database\security\session_manager` | `nsql\security\SessionManager` |
| `nsql\database\security\rate_limiter` | `nsql\security\RateLimiter` |
| `nsql\database\security\ip_resolver` | `nsql\security\IpResolver` (3.5+: `nsql\database\support\IpResolver`) |
| `nsql\database\security\encryption` | `nsql\security\Encryption` |
| `nsql\database\security\key_manager` | `nsql\security\KeyManager` |
| `nsql\database\security\audit_logger` | `nsql\security\AuditLogger` |

`QueryAnalyzer` ve `SensitiveDataFilter` çekirdeğin parçası olarak `nsql\database\security` altında kalır.
Geçiş: `use` satırlarında `nsql\database\security\` → `nsql\security\` (yalnızca yukarıdaki sınıflar için).

## Sınıf adları (PascalCase)

İsimlendirme politikası [CONTRIBUTING.md](CONTRIBUTING.md)'de. 2.0'da tüm sınıf/interface/trait adları ve dosya
adları `PascalCase`'e taşındı; metot ve özellik adları `snake_case` kaldı.

| 1.x | 2.0 |
|-----|-----|
| `nsql\database\nsql` | `nsql\database\Nsql` |
| `nsql\database\config` | `nsql\database\Config` |
| `nsql\database\query_builder` | `nsql\database\QueryBuilder` |
| `nsql\database\migration_manager` / `base_migration` | `MigrationManager` / `BaseMigration` |
| `nsql\database\orm\model` | `nsql\database\orm\Model` |
| `nsql\security\session_manager` | `nsql\security\SessionManager` |

Tam liste: `v2.9.0` etiketindeki `src/legacy_class_map.php`.

- Eski adlar 2.x boyunca `class_alias` ile çalışır; **3.0'da kaldırıldı** (yukarıdaki 2.9 → 3.0 bölümü).
- `ReflectionClass::getName()` ve `get_class()` artık yeni adı döndürür; sınıf adını string olarak karşılaştıran
  kodu (`get_class($x) === 'nsql\database\query_builder'`) `instanceof` ile değiştirin.
- `nsql\database\orm\model_not_found_exception` takma adı kaldırıldı → `ModelNotFoundException`
  (`DatabaseException` alt sınıfı).

## get_yield() unbuffered varsayılan (`YIELD_UNBUFFERED`)

2.0'da `get_yield()` sorguyu tek seferde çalıştırır ve satırları sunucudan okundukça döndürür (MySQL'de unbuffered;
PostgreSQL/SQLite'ta sürücü buffered okur). Bellek sabittir ve LIMIT/OFFSET kaynaklı tekrar/atlama olmaz.

- Akış sürerken **aynı `Nsql` örneğinde başka sorgu çalıştırılamaz** (MySQL kısıtı; açık bir `RuntimeException`
  alırsınız). Döngü içinde yazma/okuma yapıyorsanız `chunk_by_id()` kullanın veya o çağrıda
  `get_yield($sql, $params, false)` ile buffered moda geçin.
- Sorgunun kendi `LIMIT`/`OFFSET`'i artık kabul edilir (buffered modda hâlâ reddedilir).
- 1.x davranışı: `YIELD_UNBUFFERED=false`.

## ORM tablo adları (`ORM_TABLE_NAMING`)

`$table` belirtilmeyen modellerde tablo adı 1.x'te `strtolower(Sınıf) . 's'` idi, 2.0'da `Inflector` ile türetilir
(bayrak v1.12.0'dan beri vardır):

| Sınıf | 1.x (`legacy`) | 2.0 (`inflector`) |
|-------|----------------|-------------------|
| `User` | `users` | `users` |
| `BlogPost` | `blogposts` | `blog_posts` |
| `Category` | `categorys` | `categories` |
| `Person` | `persons` | `people` |

1.x adlarını korumak için `ORM_TABLE_NAMING=legacy`; kalıcı çözüm olarak modelde tablo adını sabitleyin:
`protected string $table = '...';`.

### v1.12.0 ORM davranış değişiklikleri (1.x içinde)

- `has_many()` / `has_one()` / `belongs_to()` model örnekleri döndürür (`has_many()` önceden satır nesneleri döndürüyordu).
  `$item->kolon` erişimi aynı çalışır; `(array) $item` yerine `$item->to_array()` kullanın.
- `belongs_to()` artık `$owner_key` parametresine uyar (önceden her zaman ilişkili modelin birincil anahtarıyla arıyordu).
- `$db` verilmeyen modeller her seferinde yeni `nsql` açmak yerine `nsql::connection()` örneğini paylaşır.
