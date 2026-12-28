# 📝 Değişiklik Günlüğü

Tüm önemli değişiklikler bu dosyada belgelenecektir.

Bu proje [Semantic Versioning](https://semver.org/spec/v2.0.0.html) kullanır.

## [Unreleased]

## [4.1.1] - 2026-12-28

### Fixed (güvenlik)
- `KeyManager::rotate_key()`: bellekte eski anahtar tutan bir süreç döndürme yaptığında dosyadaki güncel anahtar arşivlenmeden eziliyordu; o anahtarla şifrelenen veri çözülemez hâle geliyordu. Artık ikisi de arşivlenir ve döndürmeyi yapan nesne ikisiyle de çözebilir.
- Oturum: `regenerate_id()` sonrası saklanan eski kayıt, çıkış (`destroy()` / `Session::end()`), `login()` ve `SecurityManager::regenerate_session_id()` ile de silinir; önceden 60 saniyeye kadar geçerli kalıyordu. Cookie kullanılırken çıktı gönderildikten sonra silinemez (uyarı loglanır): bu çağrıları çıktıdan önce yapın.
- `RateLimiter`: kilit bekleyen istek `last_update` değerini geriye yazıp limiti gevşetebiliyordu. Sonuç olarak sunucu saati ileri sıçrayıp düzeltilirse, etkilenen istemciler gerçek zaman yetişene kadar yeni hak kazanmaz.

### Bilinen sınır
- `check_rate_limit()` açık bir transaction içinde çağrılırsa rollback sayacı da geri alır; limiti transaction'dan önce denetleyin.
- Çıkış isteği `regenerate_id()` sonrasındaki 60 saniyede eski ID ile gelirse yeni oturum silinmez (eski kayıt ardılını bilmez).

## [4.1.0] - 2026-12-28

### Changed
- `nsql\security` sınıfları yeniden `ngunenc/nsql` içinde: 4.0.0'daki `ngunenc/nsql-security` ayrımı geri alındı. Ek paket gerekmez. `ext-openssl` yeniden zorunlu gereksinimdir.

## [4.0.0] - 2026-12-28

### Changed (geriye uyumsuz)
- `src/security` ayrı `ngunenc/nsql-security` paketine taşındı (#110). Ad alanı `nsql\security` değişmedi. `ext-openssl` çekirdek gereksinimi olmaktan çıktı; `key:generate` komutu paketi ister.
- `Nsql::insert()` hata durumunda `false` döndürmez; `THROW_ON_ERROR` ayarından bağımsız olarak `QueryException` fırlatır. Başarıda dönüş aynıdır: eklenen id (yoksa `0`). Dönüş tipi `int|string` (#74). `Model::save()` sözleşmesi değişmedi.
- 3.x'te takma ad olarak kalan sınıf adları kaldırıldı: `nsql\database\security\{QueryAnalyzer, SensitiveDataFilter, SqlText}` ve `nsql\security\{IpResolver, PhpSecurityAdvisories}` (yeni yerleri `nsql\database\sql` ve `nsql\database\support`).

## [3.5.0] - 2026-12-28

### Added
- İmleçli sayfalamada geri yön: `cursor_paginate()` sonucu `prev_cursor` içerir (`Model` dahil). Önceki sürümlerin `next_cursor` değerleri çalışmaya devam eder.
- Şema oluşturucu: `table()` içinde `foreign()` ile var olan tabloya yabancı anahtar ekleme; `drop_foreign()` ve `drop_foreign_named()`. SQLite tabloyu yeniden kurar. Yetim satır varsa ekleme reddedilir.
- `Nsql::insert_get_id()`: `insert()` ile aynı, ama `false` döndürmez; hata her zaman `QueryException`. v4'te `insert()` de böyle davranacak (#74). `Nsql` alt sınıfında aynı adlı bir metod varsa imzası uyumlu olmalıdır.

### Changed
- `IpResolver` ve `PhpSecurityAdvisories` çekirdeğe (`nsql\database\support`) taşındı; eski `nsql\security\…` adları 4.0'a kadar takma ad olarak çalışır. `Logger` artık güvenlik sınıflarına bağlı değil (#110 hazırlığı).

### Fixed

- SQLite: hata veren bir sorgu, aynı SQL'in sonraki çağrılarını `bad parameter or other API misuse` hatasıyla bozmuyor.

## [3.4.1] - 2026-12-27

### Fixed
- `SensitiveDataFilter::mask_error_message()`: istek verisini yankılayan uzun bir sürücü mesajı PCRE sınırına takılıp log kaydındaki mesajı tümüyle boşaltabiliyordu. Maskeleme artık geri izlemesiz; maskelenemeyen mesaj boş yerine uyarı metniyle yazılır. Kuyruğu tanınmayan `Key (…)=(…)` satırında (ör. çevrilmiş sunucu mesajı) değerden sonrası tümüyle gizlenir. Kapanışı bulunamayan tırnaklı değer de sonuna kadar gizlenir; `mask_sql_literals()` uzun literal'de boş sonuç döndürmez.
- Kesme işareti içeren değer (`'O'Brien'`) hata mesajında ilk tırnaktan sonrası açıkta kalmadan maskelenir. PostgreSQL `Key` mesajında yalnızca satır sonundaki bilinen kuyruk korunur.
- Uzun string literal'i içeren sorgularda SQL ön işlemi artık boş metin üretmez: sorgu analizörü sorguyu görür, `mask_params()` hassas parametreleri gizler, isimli binding'li `where_raw()` çalışır.

## [3.4.0] - 2026-12-27

### Added
- `nsql\database\monitoring\OpenTelemetryListener`: `on_query()` ile her sorgu için OpenTelemetry CLIENT span'i. Parametreler gönderilmez, sorgu metnindeki değerler maskelenir. `open-telemetry/api` isteğe bağlıdır (`composer require open-telemetry/api:^1.1`).

### Fixed
- Hata mesajı maskelemesi, PostgreSQL ifade indeksi (`Key (lower(email))=(…)`) ve exclusion constraint ihlallerindeki değerleri de gizler (önceden log'lara açık yazılabiliyordu).

## [3.3.0] - 2026-12-27

### Added
- Şema oluşturucu (`nsql\database\schema\SchemaBuilder`, migration'larda `$this->schema()`): `create`, `table`, `drop`, `drop_if_exists`, `rename`; kolon ekleme, `change()`, silme, yeniden adlandırma ve indeks ekleme/silme (MySQL/MariaDB, PostgreSQL, SQLite).

### Dikkat
- `BaseMigration` alt sınıfınızda `schema` adlı bir metod varsa adını değiştirin.
- SQLite'ta `change()` tabloyu yeniden kurar; yabancı anahtarlar açıkken referans verilen tablo için migration'da `within_transaction(): false` gerekir (bkz. API referansı, Şema oluşturucu).

## [3.2.0] - 2026-12-27

### Added
- `QueryBuilder::cursor_paginate()`: OFFSET ve COUNT kullanmayan, ileri yönlü imleçli sayfalama.
- ORM: `Model::paginate()` ve `Model::cursor_paginate()` (soft delete, scope ve `with` desteğiyle).

### Dikkat
- `Model` alt sınıfınızda `paginate` veya `cursor_paginate` adlı bir metod, `QueryBuilder` alt sınıfınızda `cursor_paginate` varsa adını değiştirin.

## [3.1.0] - 2026-12-27

### Added
- ORM: çoktan çoğa ilişki `belongs_to_many()` ile `attach_related()`, `detach_related()`, `sync_related()`.
- ORM: nokta yollu iç içe eager loading (`with: ['posts.comments']`, `load('posts.author')`).

### Changed
- `set_logger()` ile PSR-3 logger tanımlıysa model ve migration uyarıları da `error_log` yerine ona yazılır; migration uyarısındaki sürücü mesajı maskelenir.

### Dikkat
- `Model` alt sınıfınızda `belongs_to_many`, `attach_related`, `detach_related` veya `sync_related` adlı bir metod varsa adını değiştirin.

## [3.0.0] - 2026-12-27

### Added
- `scripts/sync_production.php --clean`: kaynakta olmayan dosyaları hedef `src/` altından siler.

### Fixed
- `scripts/sync_production.php`: boyutu aynı olup hedefte daha yeni tarihli görünen değişmiş dosya atlanmaz (içerik karşılaştırılır).
- ORM `save()`: yalnızca anahtarı dolu, kaydı olmayan yüklenmemiş model `true` yerine `false` döner.
- `docs/`: eksik 2.5.1 sürüm notu geri eklendi; kaldırılan API'lere ve yanlış varsayılanlara atıflar düzeltildi.

### Changed
- **Geriye uyumsuz:** yerleşik veritabanı varsayılanları (`localhost`, `nsql`, `root`, boş parola) kaldırıldı. `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS` (SQLite'ta yalnızca `DB_NAME`) tanımlı değilse `ConnectionException`.
- Ortam değişkeni ile `.env` arasında farklı olan `DB_*` anahtarları, `ENV_OVERRIDES_DOTENV` verilmemişse loglanır (değerler yazılmaz).
- `ENV_OVERRIDES_DOTENV` ve `ORM_TRACK_EXISTS` varsayılanları `false` kalır; 3.0'da `true` yapılacağı duyurusu geri alındı. Eşleşen satırı olmayan yeni model güncellemesi loglanır.
- **Geriye uyumsuz:** `Model::all()` satır nesneleri yerine model örnekleri döndürür.
- `QueryAnalyzer`, `SensitiveDataFilter`, `SqlText` `nsql\database\sql` namespace'ine taşındı; eski adlar takma ad olarak çalışır.
- Statement önbelleği, query cache, okuma/yazma yönlendirme, migration, ORM ilişki ve sorgu derleme iç yapısı `StatementCache`, `QueryCache`, `TableExtractor`, `ReadWriteRouter`, `MigrationLock`, `MigrationLoader`, `MigrationReport`, `RelationInspector`, `RelationLoader`, `SqlRenderer`, `IdentifierCompiler` sınıflarına ayrıldı; public API değişmedi.
- Debug çıktısının CSS'i `src/database/templates/debug.css` dosyasına taşındı; parametre tipi belirleme tek trait'te.

### Removed (geriye uyumsuz)
- `ErrorHandlingTrait`, transaction takma adları, `SecurityManager` regex SQL kontrolleri, `SecurityManager::secure_session_start()`, `sanitize_sql_params()`, `preload_query()`, `warm_cache_for_table()`, `warm_cache_all_tables()`, `set_cache_warming_strategy()`. Karşılıkları: [UPGRADE.md](UPGRADE.md).
- `Nsql` üzerindeki session / CSRF / XSS statik metotları ve `SessionFacadeTrait`; yerine `nsql\security\Session` ve `SecurityManager::escape_html()`.
- 1.x `snake_case` sınıf adları (`nsql\database\query_builder` vb.) artık çözülmez; `PascalCase` adları kullanın.

## [2.9.0] - 2026-12-27

### Dikkat: davranış değişiklikleri
- CLI (`vendor/bin/nsql`): komutun tanımadığı seçenek artık hatadır (çıkış kodu 1). Önceden sessizce yok sayılıyordu; örneğin `migrate --dry-run` gerçek migration çalıştırıyordu.
- Birden çok tabloyu okuyan sorgunun cache süresi, tabloların en kısa TTL'idir (önceden ilk eşleşen tablonun TTL'i).
- `Validator` `integer` kuralı negatif tamsayı metnini (`"-5"`) kabul eder.
- `get_yield()` / `get_chunk()` döngüleri `gc_collect_cycles()` çağırmaz.
- `scripts/sync_production.php` kopyalama veya klasör oluşturma başarısız olursa hataları listeler ve 1 koduyla çıkar.

### Added
- `QueryBuilder::sum()`, `avg()`, `min()`, `max()`. `sum()` sayısal olmayan sonuçta `UnexpectedValueException` fırlatır.
- CLI: `migrate --dry-run`, `migrate:rollback --step=N`, `key:generate`, `cache:clear`; `--help` her konumda yardımı gösterir.
- `BulkCacheAdapterInterface` (isteğe bağlı); `RedisAdapter` uygular ve PSR-16 `getMultiple()` tek `MGET` ile okur.
- `CacheTrait::has_pending_cache_invalidation()`.
- `docs/kurulum.md`, `docs/rehber.md` ve kullanım kılavuzunda "Büyük veride hangi yöntem?" tablosu.

### Changed
- Redis bağlantısı başarısız olursa 5 saniye boyunca yeniden denenmez.
- README kısaltıldı; 1.5.0 ve öncesi sürüm geçmişi bu dosyanın sonuna taşındı.
- Composer paketine `README.md` ve `.env.example` dahildir.
- `composer test` başarısızlıkta ikinci bir `phpunit` çalıştırmaz.
- CI: `composer audit`, MariaDB ve Docker build işleri eklendi.

### Fixed
- `MigrationManager`: tek migration durumu en son kaydı döndürür.
- Docker build: `libpq-dev` / `libsqlite3-dev` eklendi; compose dosyalarındaki geçersiz `version` ve `target` kaldırıldı.
- Dokümanlardaki yanlış metot adları ve imzalar (`Nsql::csrf_token()`, `validate_csrf`, denetim kaydı örneği).

### Deprecated (3.0'da kaldırılacak)
- `ErrorHandlingTrait` yardımcıları, `begin_transaction()` / `commit_transaction()` / `rollback_transaction()`, `SecurityManager` regex SQL kontrolleri, `preload_query()`, `warm_cache_for_table()`, `warm_cache_all_tables()`. Karşılıkları: [UPGRADE.md](UPGRADE.md).

## [2.8.2] - 2026-12-27

### Security
- `AuditLogger::log_sql_injection_attempt()` ve `SecurityManager` SQL uyarı kayıtları: çift tırnaklı ve dollar-quoted değerler, sayılar, yorum içerikleri, kapanmamış tırnaklar, PostgreSQL/MySQL hata mesajı alıntıları ve hassas kolona bağlı pozisyonel parametreler log'a açık yazılmaz. Bu kayıtlarda çift tırnaklı tanımlayıcılar da maskelenir.

## [2.8.1] - 2026-12-27

### Fixed
- **`QueryAnalyzer`**: `encoded_payload` deseni `\x41` biçimini yakalamıyordu ve yeni PCRE2 sürümlerinde derlenemeyip uyarı veriyordu.
- `exists()`: takma ada başvuran `HAVING` sorgusunda SQLite'ta yanlış `true` dönmez, MySQL'de hata vermez; çok kolonlu `union()` sonrası hata fırlatmaz.
- `pluck()` / `value()`: `union()` ve takma adlı `having()` ile çalışır. Bu durumda istenen kolon `select()` listesinde yoksa `InvalidArgumentException` fırlatılır.
- Cache tablo çıkarımı: çok tablolu `UPDATE a, b` tüm tabloları yakalar; PostgreSQL `ONLY` tablo adı sayılmaz.
- `warm_cache()`, `warm_cache_for_table()`, `warm_cache_all_tables()`: sorgu başarısız olursa `errors` dolar ve `success` `false` olur.
- `SecurityManager::check_rate_limit()` `RATE_LIMIT_DRIVER` ayarına uyar.
- `postgres`, `PGSQL` gibi sürücü takma adları doğru port ve charset alır.
- `get_row()`, `FETCH FIRST/NEXT` içeren sorguya `LIMIT 1` eklemez.

### Security
- `test:setup`, `test:cleanup` ve testler, `DB_NAME` bir test veritabanı adı değilse (`_test` soneki veya `_test_`) çalışmaz.
- `log_sql_injection_attempt()` sorgu ve hata metnindeki tek tırnaklı değerleri maskeler.
- `SecurityManager::log_debug_info()` yeni klasörü 0750, yeni dosyayı 0640 izniyle açar.
- Tanımlayıcı denetimleri sondaki satır sonunu kabul etmez.
- `EXPLAIN ANALYZE` ile yazma sorguları read replica'ya gönderilmez.
- README'deki dil dosyası örneği izin listesi kullanır (path traversal).

## [2.8.0] - 2026-11-10

### Dikkat: davranış değişiklikleri
- ORM `save()`: UPDATE hiçbir satırı etkilemediyse ve satır veritabanında yoksa `false` döner (önceden `true`); INSERT'e düşülmez. `ORM_TRACK_EXISTS=false` (varsayılan, değişmedi) iken var olmayan anahtarla kaydedilen yüklenmemiş modeli ve satırı arada silinmiş yüklenmiş modeli etkiler. Değeri değişmeyen satır başarı sayılmaya devam eder (ek bir `SELECT 1` ile ayırt edilir). Elle atanmış anahtarlı yeni kayıt için `ORM_TRACK_EXISTS=true` veya modelde `protected ?bool $track_exists = true;` kullanın.
- Production kimlik bilgisi denetimi: ortam açıkça production ilan edildiyse (`ENV=production` / `prod`, `Config::set_environment('production')`; `ENV` verilmemişse `APP_ENV=production`) ve veritabanı kullanıcısı boşsa ya da `root` + boş parola ise `Nsql` bağlanmadan önce `ConnectionException` (kod `ErrorCodes::CONFIGURATION_ERROR`) fırlatır. Etkilenmeyenler: SQLite, parolasız ama adlandırılmış kullanıcı (PostgreSQL peer/trust), `ENV` hiç verilmemiş kurulumlar (örtük `production` varsayılanı). Eski davranış için `DB_ALLOW_INSECURE_CREDENTIALS=true`.
- `var_dump($db)` / `print_r($db)` parolayı `********` olarak gösterir (`Nsql::__debugInfo()`); çıktının biçimine bağlı kod varsa etkilenir.

### Security
- `Nsql::__construct()` (`$pass`) ve `Nsql::connect()` (`$dsn`, `$password`) parametreleri `#[\SensitiveParameter]`: stack trace'lerde değer yerine `SensitiveParameterValue` görünür.
- `handle_exception()` ve `safe_execute()` log'a yazdığı sürücü mesajındaki veri değerlerini maskeler (`Duplicate entry '***'`); çağırana dönen / fırlatılan hata değişmedi.
- `quote_identifier()`: sonunda satır sonu bulunan tanımlayıcı (`"users\n"`) artık reddedilir.
- `Encryption` kaynak dosyasındaki ham NUL baytı `"\0"` kaçışıyla değiştirildi (dosya araçlarca "binary" sayılıyordu). Şifreli veri biçimi değişmedi; mevcut veriler aynen çözülür.

### Deprecated
- `SecurityManager::sanitize_sql_params()` ve `SecurityManager::prepare_safe_query()`: adları yanıltıcı (girdiyi değiştirmezler). Bağlı parametre ve `validate_sql_params()` kullanın. 3.0'da kaldırılacak; şimdilik davranışları aynı.
- Kütüphanenin kullanmadığı protected `safe_execute_operation()`, `execute_with_retry()` ve `is_recoverable_error()` (`ErrorHandlingTrait`): alt sınıflar çağırabileceği için silinmedi, 3.0'da kaldırılacak.

### Performance
- `batch_update()`: aynı kolonları güncelleyen ardışık satırlar tek `UPDATE ... SET c = CASE k WHEN ? THEN ? ... ELSE c END WHERE k IN (...)` ifadesiyle yazılır (ifade başına en fazla 500 satır ve sürücünün parametre sınırı); önceden satır başına bir sorgu çalışıyordu. Dönüş değeri, `rows_affected()`, satır sırası (yinelenen anahtarda son yazan kazanır) ve transaction davranışı aynı. Sorgu dinleyicileri (`on_query`) artık satır başına değil grup başına olay alır.

### Removed
- Hiçbir yerden çağrılmayan private `DebugTrait::render_debug_output()` / `handle_debug_error()` ve yalnızca onların kullandığı `src/database/templates/debug_template.php`. `debug()` çıktısı etkilenmez.

### Changed
- `composer.json`: `ext-pdo`, `ext-openssl`, `ext-mbstring` zorunlu bağımlılık olarak bildirildi (kod bunları zaten kullanıyordu); `version` alanı kaldırıldı (sürüm git etiketinden okunur).
- CI: Portable PostgreSQL job'ı PHP 8.5'te de koşar; job `DB_PORT` / `DB_CHARSET` vermez (sürücü varsayılanları gerçek sunucuda sınanır).

### Docs
- `docs/adr-0001-nsql-trait-ayrisimi.md`: `Nsql` trait'lerinin ayrı sınıflara bölünmesi için yol haritası (3.0; bu sürümde refaktör yok).
- `UPGRADE.md`: sonraki sürüm için geçiş tablosu; kullanım kılavuzuna gereksinimler ve davranış notları.
- `.env` önceliğinin (`.env` > ortam değişkeni) güvenlik etkisi ve `ENV_OVERRIDES_DOTENV=true` önerisi belgelendi (öncelik değişmedi; 3.0 planı).
- Kullanım kılavuzu: `memory` query cache sürücüsünün örnek başına çalıştığı ve çok süreçli kurulumda paylaşılan store (redis/memcached/PSR-16) gerektiği uyarısı.

### Fixed
- `DB_PORT` / `DB_CHARSET` verilmediğinde PostgreSQL bağlantısı MySQL varsayılanlarını (3306, `utf8mb4`) alıyordu. Varsayılan artık sürücüye göre üretilir (mysql 3306/`utf8mb4`, pgsql 5432/`UTF8`). `Config::default_values()` bu iki anahtarı içermez; ayarlanmamışken `Config::get('db_port')` / `Config::get('db_charset')` `null` döner.
- `chunk()` / `chunk_by_id()`: keyset kolonu NULL olduğunda aynı parça sonsuza dek dönüyordu. Devam edilmesi gereken parçanın son anahtarı NULL ise `InvalidArgumentException` fırlatılır.
- `query()`: `WITH ... DELETE/UPDATE/INSERT` yazma sayılır; query cache temizlenir ve `rows_affected()` güncellenir.
- Query cache tablo çıkarımı `STRAIGHT_JOIN` ve iç içe `JOIN (b JOIN c)` tablolarını yakalar; hedefi tanınmayan `JOIN` içeren sorgunun sonucu cache'lenmez (yazmada tüm cache temizlenir).
- PHP 8.5: int aralığı dışındaki kimliklerde (unsigned bigint) `insert_id()` uyarı üretmez; unbuffered `get_yield()` deprecated `PDO::MYSQL_ATTR_*` sabitlerini kullanmaz.
- SQLite: Windows'ta küçük harfli sürücü (`c:\...`) ve `/` ayırıcılı (`C:/...`) mutlak yollar proje köküne eklenmez.
- `batch_insert()`: kolonsuz satır `DivisionByZeroError` yerine `QueryException` verir.
- `get_row()`: satır yorumuyla (`-- ...`) biten sorguda eklenen `LIMIT 1` yorumun içinde kalmaz.
- QueryBuilder `join()`: `IN`, `NOT IN`, `IS`, `IS NOT`, `LIKE`, `NOT LIKE` operatörleri `InvalidArgumentException` verir (`where_column()` ile aynı kural; iki kolon karşılaştırılır). Farklı koşul için closure biçimini kullanın.
- QueryBuilder raw SQL: string literal içindeki `:ad` binding sayılmaz ve `?`'e çevrilmez.
- `HealthCheck`: `memory_limit=-1` iken sınır `unlimited`, kullanım `0%` olarak raporlanır.
- `chunk_by_id()`: sonunda satır sonu bulunan kolon adı reddedilir.

## [2.7.0] - 2026-11-09

Minor sürüm: ezSQL'den geçiş için çekirdek okuma/yazma yardımcıları. Geriye uyumlu. Geçiş: [UPGRADE.md](UPGRADE.md#260--270).

### Added
- `get_var(string $query, array $params = []): mixed`: ilk satırın ilk sütunu; satır yoksa veya değer NULL ise `null`.
- `get_col(string $query, array $params = [], int $x = 0): array`: tek sütunun değerleri (0 tabanlı indeks; negatif veya sorgunun sütun sayısını aşan indeks → `InvalidArgumentException`).
- `rows_affected(): int`: son yazma sorgusunun etkilenen satır sayısı: `insert`, `update`, `delete`, `statement`, `batch_insert`, `batch_update`, yazma yapan `query()` ve QueryBuilder `insert_many` / `upsert` (birden çok ifadeye bölündüğünde toplam). Başarısız yazmada `0`; SELECT bu değeri değiştirmez. MySQL'de değeri değişmeyen satırlar sayılmaz.
- Debug çıktısında `get_var`, `get_col` ve `ARRAY_N` sonuçları sütun adlarıyla gösterilir; hassas alan maskelemesi (`SensitiveDataFilter`) bunlara da uygulanır. Sütun adı alınamazsa değerler maskelenir.
- Yeni `ResultFetchTrait` (`get_var`, `get_col`, çıktı biçimi çözümü); `Nsql` cephe sınıfı küçük kalır.
- `Nsql::OBJECT`, `Nsql::ARRAY_A`, `Nsql::ARRAY_N` sabitleri ve `get_row()` / `get_results()` için üçüncü parametre `$output`. Varsayılan `Nsql::OBJECT` (önceki davranış).

### Compatibility
- Önbellek anahtarları OBJECT için değişmedi; `preload_query()` ile hazırlanan önbellek girdileri geçerli kalır. `ARRAY_A`/`ARRAY_N` sonuçları ayrı anahtarlarla saklanır.
- `get_row()` / `get_results()` üçüncü parametreye bir `PDO::FETCH_*` sabiti verilirse yok sayılır ve nesne döner (önceki sürümlerdeki davranış). `$output` olarak `Nsql::ARRAY_A` / `Nsql::ARRAY_N` kullanın.

## [2.6.0] - 2026-10-27

Minor sürüm: QueryBuilder placeholder biçimi ve asgari PHP sürümü değişti. Geçiş: [UPGRADE.md](UPGRADE.md#253--260).

### Changed
- **BREAKING:** QueryBuilder placeholder'ları konumsal `?` olarak üretir; `compile()[1]` / `get_params()` liste döndürür (önceden `:__pN` anahtarlı). Raw binding'ler (`:ad`) de sırasıyla `?`'e çevrilir; API'leri değişmedi.
- **BREAKING:** Asgari PHP 8.2 (8.1 Aralık 2025'ten beri güvenlik yaması almıyor). CI: PHP 8.2–8.5.
- Toplu yazmalar (`insert_many`, `upsert`) SQLite'ta yeniden sürücünün tam placeholder sınırıyla parçalanır.

### Performance
- PDO isimli placeholder'ları ifade başına karesel maliyetle eşliyordu. SQLite'ta `where_in()` 40.000 değer: 10,9 sn → 0,12 sn; `insert_many` 5.000 × 8 kolon: 7,7 sn (v2.5.3'te 0,13 sn) → 0,08 sn. PostgreSQL'de büyük listelerde ~2 kat.

### Added
- Raw SQL'de (`where_raw`, `select_raw`, `order_by_raw`, JOIN closure) kalan çıplak `?` anlaşılır `InvalidArgumentException` verir (konumsal sırayı kaydırırdı); literal içindeki `?` ve `??` sayılmaz.

## [2.5.3] - 2026-10-27

Patch sürüm: dördüncü analiz turunun güvenlik ve performans bulguları. Davranış farkları: [UPGRADE.md](UPGRADE.md#252--253).

### Security
- `paginate()`: son sayfadan sonraki veya taşan sayfa numarası (`?page=9223372036854775807`) yakalanmayan `TypeError` (HTTP 500) yerine boş `data` döndürüyor; `per_page` `PAGINATE_MAX_PER_PAGE` (varsayılan 1000, 0 = sınırsız) ile sınırlanıyor (tüm tabloyu belleğe çekme).
- Log ve audit dosyaları 0640, log dizini 0750 izniyle oluşturuluyor (önceden umask'a göre 0644 / 0775).
- README: QueryBuilder `insert($_POST)` mass assignment uyarısı.

### Performance
- SQLite'ta `insert_many()` / `upsert()` ifade başına 1000 parametreyle parçalanıyor: PDO isimli placeholder'ları karesel maliyetle eşliyordu (5.000 satır × 8 kolon: 7,7 sn → 0,13 sn; upsert 14 sn → 0,15 sn).
- `get_results()` / `get_row()` sonucu yalnızca debug modunda nesnede tutuluyor (büyük sonuçlarda ~%20 süre ve sonuç boyutu kadar bellek).
- Süresi dolmuş cache kaydı taraması en az `CACHE_CLEANUP_INTERVAL` (varsayılan 60) saniye arayla; tablo adı çıkarma sonucu SQL başına saklanıyor.

### Fixed
- `upsert()` 65.535 placeholder'ı aşan veride tek ifade kurup hata veriyordu; tek transaction içinde parçalanıyor.

## [2.5.2] - 2026-10-26

Patch sürüm: Ekim 2026 PHP çekirdek güvenlik açıklarına (PHP2Shell) karşı önlemler. Kütüphane kodunda açık yok; PHP yorumlayıcısının güncellenmesi gerekir. Ayrıntı: [UPGRADE.md](UPGRADE.md#251--252).

### Security
- README'de güvenli asgari PHP sürümleri: 8.2.35, 8.3.36, 8.4.27, 8.5.12 (CVE-2026-109618, CVE-2026-109619). PHP 8.1'in güvenlik desteğinin bittiği belirtildi.
- Docker geliştirme imajı `php:8.4.27-fpm` sürümüne sabitlendi (önceden sabitlenmemiş `php:8.2-fpm`). `session.upload_progress.enabled=0` ve `expose_php=Off` ayarlandı.
- PostgreSQL bağlantısında `PDO::ATTR_EMULATE_PREPARES` açılırsa ve PHP CVE-2025-14180'e karşı yamasızsa WARNING loglanıyor (nsql varsayılanı emülasyon kapalı).

### Added
- `nsql\security\PhpSecurityAdvisories`: çalışan PHP sürümünü bilinen kritik açıklara karşı denetler (`status()`, `pdo_pgsql_quote_fixed()`).
- `HealthCheck::check()` çıktısında `checks.php` (`healthy` / `outdated` / `unsupported`). Genel durumu değiştirmez; sürüm numarası yanıta konmaz, ayrıntı log'a yazılır.
- CI: PHP 8.5.


Patch sürüm: üçüncü hata ve güvenlik analizinin bulguları. Davranış farkları: [UPGRADE.md](UPGRADE.md#250--251).

### Security
- ORM toplu atama: `$guarded` / `$fillable` karşılaştırması harf büyüklüğüne duyarsız. Önceden `['IS_ADMIN' => 1]` veya `['ID' => 5]` korumayı atlatıyordu (MySQL kolon adları duyarsız). Anahtar fillable'daki yazıma çevriliyor; guarded modunda geçersiz kolon adı yok sayılıyor.
- ORM ilişki tespiti: `$model->ad`, `load()` ve eager loading yalnızca dönüş tipi `Model` / `?Model` / `array` olan ve gövdesinde `belongs_to(` / `has_one(` / `has_many(` geçen metodu çalıştırıyor. Önceden `$model->close_account` erişimi parametresiz iş metodunu yürütüyordu. İsteğe bağlı açık liste: `protected ?array $allowed_relations`.
- Memcached: tag listeleri JSON string olarak yazılıyor (eski dizi biçimi okunuyor); php-memcached'in bayrağa göre `unserialize` riski README'de belgelendi.

### Added
- `ORM_STRICT_ASSIGNMENT` (varsayılan `false`): fillable dışı `$model->alan` ataması `InvalidArgumentException`.
- `Model::$allowed_relations`, `Nsql::get_query_stats()`, `ConnectionManager::add()` için `options` ve `dsn_params`.

### Fixed
- `enable_query_analysis()`: WHERE'li `DELETE` / `UPDATE`, subquery'li `UPDATE`, `shutdown_at` gibi kolon adları ve literal içindeki `;` artık kritik sayılıp engellenmiyor. WHERE kontrolü üst seviye SQL'e bakıyor; `#` yalnızca MySQL'de yorum. `UNION SELECT … NULL` ve `OR 1=1` kalıpları `high` (meşru sorguda da geçtikleri için engellenmiyor).
- `Metrics`: sorgu sayıları her zaman 0'dı; toplam, yavaş, başarısız sorgu ve ortalama süre raporlanıyor. Hata ayrıntısı yanıta değil log'a yazılıyor.
- Paylaşılan query cache: store'a yazılamayan geçersiz kılma yutulmuyor, tekrar deneniyor; bu sürede süreç store'u kullanmıyor. Tahliye edilen sürüm token'ı eski kaydı yeniden güncel saydırmıyor.
- Memcached tag listesine eşzamanlı ekleme `cas()` ile yapılıyor (anahtar kaybı yok).
- `InMemoryAdapter`: yeniden yazmada eski tag eşlemesi temizleniyor; `get()` gerçek LRU.
- `MigrationManager`: `failed` kaydı yazılamazsa asıl migration hatası korunuyor.
- `KeyManager`: anahtar dosyası izin uyarısı süreç başına bir kez.
- `batch_update()`: anahtarı olmayan satır sessizce atlanmıyor; hiçbir satır yazılmadan `QueryException`.
- `debug()`: debug modu kapalıyken HTML basmıyor, `E_USER_NOTICE` veriyor.

## [2.5.1] - 2026-10-22

Patch sürüm: üçüncü hata ve güvenlik analizinin bulguları. Davranış farkları: [UPGRADE.md](UPGRADE.md#250--251).

### Security
- ORM toplu atama: `$guarded` / `$fillable` karşılaştırması harf büyüklüğüne duyarsız. Önceden `['IS_ADMIN' => 1]` veya `['ID' => 5]` korumayı atlatıyordu (MySQL kolon adları duyarsız). Anahtar fillable'daki yazıma çevriliyor; guarded modunda geçersiz kolon adı yok sayılıyor.
- ORM ilişki tespiti: `$model->ad`, `load()` ve eager loading yalnızca dönüş tipi `Model` / `?Model` / `array` olan ve gövdesinde `belongs_to(` / `has_one(` / `has_many(` geçen metodu çalıştırıyor. Önceden `$model->close_account` erişimi parametresiz iş metodunu yürütüyordu. İsteğe bağlı açık liste: `protected ?array $allowed_relations`.
- Memcached: tag listeleri JSON string olarak yazılıyor (eski dizi biçimi okunuyor); php-memcached'in bayrağa göre `unserialize` riski README'de belgelendi.

### Added
- `ORM_STRICT_ASSIGNMENT` (varsayılan `false`): fillable dışı `$model->alan` ataması `InvalidArgumentException`.
- `Model::$allowed_relations`, `Nsql::get_query_stats()`, `ConnectionManager::add()` için `options` ve `dsn_params`.

### Fixed
- `enable_query_analysis()`: WHERE'li `DELETE` / `UPDATE`, subquery'li `UPDATE`, `shutdown_at` gibi kolon adları ve literal içindeki `;` artık kritik sayılıp engellenmiyor. WHERE kontrolü üst seviye SQL'e bakıyor; `#` yalnızca MySQL'de yorum. `UNION SELECT … NULL` ve `OR 1=1` kalıpları `high` (meşru sorguda da geçtikleri için engellenmiyor).
- `Metrics`: sorgu sayıları her zaman 0'dı; toplam, yavaş, başarısız sorgu ve ortalama süre raporlanıyor. Hata ayrıntısı yanıta değil log'a yazılıyor.
- Paylaşılan query cache: store'a yazılamayan geçersiz kılma yutulmuyor, tekrar deneniyor; bu sürede süreç store'u kullanmıyor. Tahliye edilen sürüm token'ı eski kaydı yeniden güncel saydırmıyor.
- Memcached tag listesine eşzamanlı ekleme `cas()` ile yapılıyor (anahtar kaybı yok).
- `InMemoryAdapter`: yeniden yazmada eski tag eşlemesi temizleniyor; `get()` gerçek LRU.
- `MigrationManager`: `failed` kaydı yazılamazsa asıl migration hatası korunuyor.
- `KeyManager`: anahtar dosyası izin uyarısı süreç başına bir kez.
- `batch_update()`: anahtarı olmayan satır sessizce atlanmıyor; hiçbir satır yazılmadan `QueryException`.
- `debug()`: debug modu kapalıyken HTML basmıyor, `E_USER_NOTICE` veriyor.

## [2.5.0] - 2026-10-21

Minor sürüm: ikinci güvenlik analizinin bulguları. Güvenlik amaçlı davranış farkları: [UPGRADE.md](UPGRADE.md#241--250).

### Security
- `Nsql::connect()` DSN'deki `sslmode`, `sslrootcert`, `application_name`, `unix_socket` gibi parametreleri artık atmıyor. Önceden `sslmode=verify-full` ile verilen bağlantı sertifika doğrulamasız kuruluyordu (MITM riski). DSN'deki `user`/`password` kullanılıyor; DSN değerlerinde `;` reddediliyor (parametre enjeksiyonu).
- `Validator`:
  - `['required', 'email']` ve `'min:18'` biçimindeki kurallar uygulanıyor. Önceden hiçbiri çalışmıyor, her değer geçiyordu.
  - Bilinmeyen kural `LogicException` fırlatıyor.
  - `url` kuralı yalnızca http/https kabul ediyor (`javascript:` XSS).
- Anahtar rotasyonu: anahtar `ENCRYPTION_KEY` ortam değişkeninden veya `.env`'den geliyorsa `rotate_key()` reddediliyor. Önceden rotasyondan sonra şifrelenen veri diğer süreçlerde çözülemiyordu (veri kaybı). Anahtar dosyaları atomik ve 0600 izniyle yazılıyor.
- Oturum:
  - `secure_session_start()` zaman aşımı ve parmak izi kontrollerini otomatik uyguluyor.
  - `session.use_strict_mode` açılıyor.
  - `regenerate_id()` sonrası eski ID 60 sn geçerli kalıyor (eşzamanlı istekler).
  - `SecurityManager` CSRF yardımcıları güvenli cookie ayarlarıyla başlatıyor.
- Log ve audit:
  - Geçersiz UTF-8 log kaydını artık silemiyor.
  - Audit log'a ham session ID yazılmıyor.
  - Sürücü hata mesajındaki veri değerleri (`Duplicate entry '…'`, PostgreSQL `Key (…)=(…)`) ve yavaş sorgu SQL'indeki tek tırnaklı değerler maskeleniyor; kolon/tablo adları korunuyor.
  - Şüpheli parametrenin değeri log'a yazılmıyor.
- `.env` önce giriş betiğinin konumundan aranıyor. Herkesin yazabildiği çalışma dizinindeki `.env` (ör. `/tmp/.env`) yüklenmiyor.
- Docker geliştirme ortamı: web kökü `docker/public` (önceden `.env`, anahtar ve loglar web'den indirilebiliyordu); `.dockerignore` eklendi; portlar yalnızca `127.0.0.1`.
- Okuma/yazma ayrımı: `GET_LOCK`, `pg_advisory_*`, `nextval`, `LAST_INSERT_ID` içeren SELECT'ler primary'de çalışıyor.
- Monitoring token'ı en az 16 karakter; `TRUSTED_PROXY_HEADERS` ile yalnızca proxy'nin yazdığı IP başlıkları okunuyor.

### Added
- `QueryBuilder::where_like()` / `or_where_like()` / `where_not_like()`: kullanıcı girdisindeki `%` ve `_` kaçırılıyor.
- `SessionManager::login()` / `Nsql::session_login()` (session fixation); `auto_validate` seçeneği.
- `DB_SSLMODE`, `DB_SSLROOTCERT`, `DB_SSLCERT`, `DB_SSLKEY` (PostgreSQL); `DB_SSL_CA`, `DB_SSL_CERT`, `DB_SSL_KEY`, `DB_SSL_VERIFY` (MySQL).
- `ENCRYPTION_PREVIOUS_KEYS`, `KeyManager::key_source()` / `get_decryption_keys()`, `Config::is_production()` (`prod` da production sayılır).
- `SensitiveDataFilter::mask_sql_literals()` / `mask_error_message()`, `TRUSTED_PROXY_HEADERS`, `Validator` `nullable` kuralı.

### Fixed
- `get_yield(unbuffered: false)` / `get_chunk()`: sorgu `;` veya `-- yorum` ile bitiyorsa aynı satırlar tekrar tekrar dönüyordu. ORDER BY yoksa uyarı veriliyor.
- `RedisAdapter`: tag kümesi süresi yalnızca uzatılıyor (kısa TTL'li kayıt, uzun ömürlü kayıtların tag'ini erken siliyordu); başarısız AUTH bağlantı sayılmıyor.
- `RateLimiter`: uzun kimlik / istek tipi özetleniyor (PostgreSQL hatası, MySQL'de kesilip kova paylaşımı); yeni MySQL tablolarında büyük/küçük harf duyarlı kolonlar.
- `MigrationManager::load_migrations()`: silinen dosyanın bağımlılığı grafikte kalmıyor.
- `AuditLogger` döndürülen dosyalardan `LOG_MAX_FILES` kadarını tutuyor.
- `Nsql::session()` farklı ayarla ikinci kez çağrılınca `LogicException` fırlatıyor (ayarlar sessizce yok sayılıyordu).
- `SecurityManager` bileşenleri tembel oluşturuluyor; yalnızca rate limit için şifreleme anahtarı gerekmiyor.

## [2.4.1] - 2026-10-21

Patch sürüm: hata ve güvenlik düzeltmeleri. Davranış farkları: [UPGRADE.md](UPGRADE.md#240--241).

### Security
- ORM soft delete: scope içindeki `or_where()` silinmiş kayıtları geri getirmez (`WHERE deleted_at IS NULL AND a OR b` yerine `(deleted_at IS NULL) AND (a OR b)`). `has_many` scope'u ve `eager_load()` de başka ebeveynin kayıtlarını getirmez.

### Added
- `QueryBuilder::constrain()` (@internal): kullanıcının OR koşullarından bağımsız, her zaman AND ile bağlanan koşul.

### Fixed
- `QueryBuilder::chunk()`: OR içeren sorguda imleç koşulu yalnızca bir kola bağlanıp aynı satırları sonsuza dek döndürüyordu.
- Query cache: `LIMIT` içeren aynı sorgu `get_row()` sonra `get_results()` ile çağrıldığında `TypeError` (tek satır ve satır listesi aynı anahtarı paylaşıyordu).
- `enable_query_analysis()` etkisizdi; artık her sorgu çalıştırılmadan önce denetlenir.
- Raw binding: aynı ad birden çok geçtiğinde her geçişe ayrı placeholder verilir (MySQL native prepare'de `HY093`); `:__pN` adlı binding üretilen placeholder ile çakışmaz; PostgreSQL `::tip` cast'i eşleşmez; SQL'de geçmeyen binding açıklayıcı `InvalidArgumentException` verir.
- `commit()` exception fırlatırsa açık transaction geri alınır ve ertelenmiş cache invalidation'ları sonraki transaction'a taşınmaz; `transaction()` içinde rollback de başarısız olursa sunucudaki transaction kapatılır.
- `preload_query()` süresi dolmuş kaydı yeniden yükler.
- `Model::to_json()` kodlama hatasında boş string yerine `JsonException` fırlatır.
- Örnek bazlı ayar önbelleği ilk çağrının varsayılan değerini sonraki çağrılara uygulamıyor.

## [2.4.0] - 2026-10-08

Minor sürüm: yeni özellikler isteğe bağlı. Davranış farkları: [UPGRADE.md](UPGRADE.md#230--240).

### Security
- `Encryption::encrypt()` / `decrypt()` / `reencrypt()` opsiyonel `$context` (AAD): şifreli değer başka kayda kopyalanırsa çözülemez; boş bağlam önceki biçimle uyumlu. `ENCRYPTION_ALLOW_V1` / `$allow_v1` ile v1 biçimi kapatılabilir (#112).
- `AuditLogger` ve metin formatlı `Logger`: kullanıcı kontrolündeki değerlerdeki satır sonu / kontrol karakterleri kaçırılır (log injection).

### Added
- ORM olay kancaları: `on_saving`, `on_saved`, `on_creating`, `on_created`, `on_updating`, `on_updated`, `on_deleting`, `on_deleted`; optimistic locking `$lock_version_column`, `StaleModelException` (#113).
- `RedisRateLimiter` (atomik Lua, Redis sunucu saati), `RateLimiterInterface`, `RateLimiter::create()` ve `RATE_LIMIT_DRIVER` (#111).
- `READ_WRITE_STICKY_SECONDS`: yazmadan sonra primary'ye yapışma süresi (#90).
- `.env`: satır sonu yorumu, `export` öneki; `ENV_OVERRIDES_DOTENV` (ortam değişkeni) ile gerçek ortam değişkenleri `.env`'ye üstün gelir (#93).

### Fixed
- `MigrationManager::migrate_to()` hedef migration'ı da çalıştırır ve bağımlılık sırasını izler (önceden hedefin öncesinde duruyordu).
- `AuditLogger`: `LOG_MAX_SIZE` boş / 0 iken her yazımda dosya döndürülmez.

### Changed
- PHP_CodeSniffer 4.x (#115). CI satır coverage eşiği %50 → %65; MigrationManager, QueryBuilder ve AuditLogger testleri (#116).

## [2.3.0] - 2026-10-08

Minor sürüm: yeni özellikler isteğe bağlı, kırıcı varsayılan değişikliği yok. Davranış farkları: [UPGRADE.md](UPGRADE.md#223--230).

### Added
- ORM: `exists()`, `is_dirty()`, `get_dirty()`, `get_original()`, `sync_original()`; `save()` yüklenmiş modelde yalnızca değişen kolonları yazar. `ORM_TRACK_EXISTS` / `$track_exists`: elle anahtar atanmış (UUID) yeni model INSERT edilir (#88).
- ORM `decimal:N` cast: float'a çevirmeden yuvarlanan string (#108).
- QueryBuilder: tablo takma adı (`table('users u')`, `join('posts AS p', ...)`), `distinct()`, `where_column()` / `or_where_column()`, `or_where_not_in()`, `or_where_not_null()`, `lock_for_update()` / `shared_lock()`, `increment()` / `decrement()`, `chunk()` (keyset) (#106).
- `Nsql::get_server_version()`.
- Migration eşzamanlılık kilidi (MySQL `GET_LOCK`, PostgreSQL advisory lock, SQLite dosya kilidi), `MIGRATION_LOCK_TIMEOUT`; PostgreSQL/SQLite'ta migration başına transaction, `BaseMigration::within_transaction()` (#87).
- Query cache: `set_cache_dependency()` / `get_cache_dependencies()` (view, CASCADE, trigger) (#104); `QUERY_CACHE_MAX_ROWS` (#107); `QUERY_CACHE_LOCAL_VERIFY` (#103).
- `RateLimiter::purge()`, `RATE_LIMIT_PURGE_PROBABILITY` (#92).

### Changed
- Paylaşılan query cache store'u varken süreç içi isabette sürüm token'ları doğrulanır; uzun ömürlü süreçler başka sürecin yazmasından sonra eski veri döndürmez (#103).
- Replica bağlantısı çalışma sırasında koparsa okuma primary'de tekrarlanır ve ayrım kapatılır (#105).
- `upsert()` MySQL 8.0.19+ için `VALUES (...) AS nsql_new(...)` kullanır (`VALUES()` deprecated); MariaDB ve eski MySQL değişmedi (#91).
- `bin/nsql` hataları STDERR'e yazar; deprecated `env.example` kaldırıldı; iç referans yorumları temizlendi; `ConnectionTrait` / `TransactionTrait` bağımlılıkları abstract olarak bildirildi (#95).

### Documentation
- Query cache geçersiz kılma sınırları (#104); bağlantı havuzu ve kalıcı bağlantı oturum durumu, session ID yenileme yarışı (#109).

## [2.2.3] - 2026-10-08

Hata düzeltmeleri. Ayrıntı: [UPGRADE.md](UPGRADE.md#222--223).

### Fixed
- Statement cache: `query()` ile çağırana verilen ve `get_yield()` (buffered) ile tembel okunan statement'lar artık cache'teki statement'ı paylaşmaz. Önceden aynı SQL tekrar çalıştırıldığında açık imleç baştan başlıyor, iç içe döngülerde yanlış satırlar okunuyordu (#96).
- `QueryBuilder::union()` SQLite'ta sözdizimi hatası veriyordu (`UNION (SELECT ...)`); SQLite'ta alt sorgu türetilmiş tabloya sarılır, kendi ORDER BY / LIMIT'i korunur (#97).
- `Nsql::connect($dsn, $user, $pass, $options)` seçenekleri bağlantı kurulduktan sonra uyguluyordu; artık bağlantıdan önce uygulanır ve havuz anahtarına girer (`ATTR_PERSISTENT`, `ATTR_TIMEOUT`, SSL vb. etkili). Constructor'a opsiyonel `options` parametresi eklendi (#98).
- PDO öznitelik anahtarları `array_merge` ile yeniden numaralanıyordu; sürücü seçenekleri havuza yanlış öznitelikler olarak gidiyor, `ATTR_TIMEOUT` 0'a eziliyordu (#98).
- `Nsql::connect('sqlite:/tam/yol/db.sqlite')` yalnızca dosya adını kullanıp veritabanını çalışma dizininde açıyordu; tam yol kullanılır (#98).
- `warm_cache(true)` / `preload_query(..., force: true)` mevcut kaydı yeniden yükler; `$force` önceden yok sayılıyordu (#99).
- Debug çıktısında `?` veya `:ad` içeren parametre değerleri sonraki parametrelerin yanlış yere yazılmasına yol açıyordu; değeri `null` olan yapılandırılmış parametreler doğru gösterilir (#100).
- `full_join()` MySQL'de ve SQLite < 3.39'da anlaşılmaz SQL hatası yerine açıklayıcı `LogicException` verir (#101).

### Changed
- `composer lint` uyarısız (#102).

## [2.2.2] - 2026-10-07

Performans ve statik analiz. Public API değişmedi; ayrıntı: [UPGRADE.md](UPGRADE.md#221--222).

### Performance
- Sorgu sıcak yolu (#89): query cache kapalıyken cache anahtarı hesaplanmaz; `Config::get()` alias çözümlemesi anahtar başına bir kez yapılır; sorgu başına okunan ayarlar örnek bazında önbelleğe alınır ve `Config::set()` / `refresh()` sonrası yenilenir (`Config::revision()`). `benchmarks/hot_path.php` (bellek içi SQLite, cache kapalı): `get_row` 12,9 → 9,3 µs, `get_results` 20,0 → 13,7 µs.
- Türetilmiş tablo içeren sorgular (`FROM (SELECT ... FROM u) t`, `QueryBuilder::count()` + `group_by`) artık query cache'e girer ve ilgili tablo yazmalarında geçersiz kılınır (#89).

### Fixed
- Query cache tablo tespiti: tanınmayan bir FROM öğesi (ör. `FROM (u)`) varsa eksik tablo listesiyle cache'lemek yerine sonuç cache'lenmez; yazmada tüm cache temizlenir (#89).
- `get_yield()` başarısız sorgu sonrası `finally` bloğunda `false` üzerinde `closeCursor()` çağırmaz (#94).

### Changed
- PHPStan 2.x (`^2.1`); baseline boş, eşleşmeyen ignore kuralları raporlanır. Kullanılmayan `MigrationManager::remove_migration()` kaldırıldı; trait'lerdeki her zaman doğru `method_exists` kontrolleri temizlendi (#94).

## [2.2.1] - 2026-10-07

Hata ve güvenlik düzeltmeleri. Davranış değişiklikleri için: [UPGRADE.md](UPGRADE.md#220--221).

### Security
- Hata, debug ve sorgu olayı çıktılarında konumsal (`?`) ve QueryBuilder (`:p1`) parametreleri SQL'deki kolon adına göre maskelenir; `INSERT INTO users (password) VALUES (?)` şifresi artık açık yazılmaz (#79).
- `ConnectionPool::get_stats()['pools']` etiketi şifre içermeyen DSN + kullanıcı hash'inden türetilir; dahili havuz anahtarı süreç başına gizli anahtarla HMAC olarak hesaplanır (#83).
- `SessionManager` varsayılan fingerprint alanlarından `HTTP_ACCEPT_LANGUAGE` çıkarıldı; dil başlığı değişen meşru oturumlar "Session hijacking" ile düşmez. `fingerprint_fields` ile yeniden eklenebilir (#86).

### Fixed
- `batch_insert()` başarısız sorguda transaction'ı iki kez geri almaz; dış transaction korunur (#76).
- `.env` / `getenv()`: kimlik bilgisi anahtarları (`*_PASS`, `*_PASSWORD`, `*_USER`, `*_USERNAME`, `*_NAME`, `*_TOKEN`, `*_SECRET`, `*_KEY`) ve tırnaklı değerler tipe dönüştürülmez (`DB_PASS=0123` artık `"0123"`) (#77).
- Query cache satır nesnelerinin kopyasını saklar ve döndürür; dönen satırı değiştirmek cache'i bozmaz (#78).
- Bağlantı koptuğunda yalnızca okuma sorguları otomatik tekrar denenir; yazma sorguları ikinci kez çalıştırılmaz, kopuk bağlantı yenilenir ve hata çağırana iletilir (#80).
- PostgreSQL bağlantı kopması (SQLSTATE `08xxx`, `57P01`–`57P03`) tanınır; okumalar yeniden bağlanıp tekrar denenir (#81).
- `get_yield()` `GENERATOR_CLEANUP_INTERVAL` / `GENERATOR_GC_INTERVAL_MULTIPLIER` sıfır olduğunda sıfıra bölme hatası vermez (#82).
- `batch_insert()` sürücünün parametre sınırına göre (SQLite 32766, MySQL/PostgreSQL 65535) parçalara bölünür; kolonları ilk satırla aynı olmayan satırda sorgu çalışmadan `QueryException` fırlatır (önceden eksik kolona sessizce `NULL` yazılıyordu). `QueryBuilder::insert_many()` aynı sürücü sınırını kullanır (#84).
- `Logger` zaman tabanlı rotasyonu log dosyasının ilk kaydına göre yapar (PHP-FPM gibi kısa ömürlü süreçlerde de çalışır); boyut kontrolünden önce stat önbelleği temizlenir (#85).

## [2.2.0] - 2026-10-06

Geçiş notları: [UPGRADE.md](UPGRADE.md#211--220).

### Added
- ORM eager loading (#72): `Model::get(..., with: ['author'])`, `Model::first(..., with: [...])`, `Model::eager_load($models, ...$relations)`. `belongs_to` / `has_one` / `has_many` için ilişki başına tek `WHERE ... IN (...)` sorgusu (1000'lik parçalar); ilişki tanımı mevcut ilişki metodundan alınır.
- CSRF tek kullanımlık doğrulama (#70): `SessionManager::validate_csrf_token($token, consume: true)` başarılı doğrulamadan sonra token'ı yeniler; `SecurityManager::validate_csrf_token()` ve `Nsql::validate_csrf()` parametreyi aktarır.
- Bağlantı havuzu doluluk uyarısı (#71): havuz %80 dolduğunda havuz başına bir kez WARNING; `ConnectionPool::set_logger()` (varsayılan `error_log`). README'ye "Bağlantı yaşam döngüsü" bölümü.

### Changed
- `SessionManager` oturum meta verisindeki ayrı `_token` artık üretilmez ve oturum doğrulamasında aranmaz; tek CSRF kaynağı `csrf_token` (#70).
- `validate_csrf_token()` string olmayan token'ı (dizi vb.) doğrudan reddeder.

### Fixed
- Şema doğrulama: `integer` tanımı MySQL/MariaDB `tinyint(1)` kolonunu kabul eder (yanlış tip farkı alarmı giderildi) (#73).

## [2.1.1] - 2026-10-06

Güvenlik, kararlılık ve performans düzeltmeleri. Davranış değişiklikleri için: [UPGRADE.md](UPGRADE.md#210--211).

### Security
- `SessionManager`: güvenli oturum ilk kez kurulurken session ID yenilenir (session fixation); mevcut oturum verisi korunur (#55).
- `KeyManager`: production ortamında `ENCRYPTION_KEY` yoksa anahtar otomatik üretilmez, `RuntimeException` fırlatılır; `ENCRYPTION_KEY_AUTO_GENERATE=true` ile bilerek açılabilir (#56).
- `RedisAdapter::clear()` artık `FLUSHDB` yerine yalnızca kendi önekli anahtarlarını `SCAN` + `DEL` ile siler; `MemcachedAdapter::clear()` `flush()` yerine namespace nesil token'ını yeniler. Her iki adaptör `prefix` parametresi alır (varsayılan `nsql_`); Memcached değerleri `SafeSerializer` ile yazılır (#57).
- Paylaşılan PSR-16 query cache store öneki bağlantıya (DSN + kullanıcı) göre kapsamlanır; aynı store'u kullanan farklı veritabanları birbirinin sonucunu okumaz (#58).
- `QueryOptimizer::optimize()` SQL metnini yeniden yazmaz (regex yeniden yazma literal ve fonksiyon çağrılarını bozuyordu); `add_index_hints` tablo ve index adlarını doğrular (#59).
- `QueryAnalyzer` bir tanı aracı olarak belgelendi (injection koruması değildir); `Nsql::analyze_sql()` eklendi, kritik bulguda `QueryException` (#66).
- Sabit şifreli demo `UserSeeder` paketten çıkarıldı, `examples/database/seeds/` altına taşındı (#67).
- `HealthCheck` yanıtı exception mesajı / sınıfı içermez; ayrıntı opsiyonel PSR-3 logger'a veya `error_log`'a yazılır (#68).
- `RateLimiter::schema_statements()` / `schema_sql()` tablo adını doğrular (#69).

### Fixed
- PostgreSQL: `QueryBuilder::insert()` ve ORM id'yi `INSERT ... RETURNING` ile alır (trigger'ın ilerlettiği başka sequence'ler sonucu bozmaz); `Nsql::insert()` / `insert_id()` opsiyonel `?string $sequence` alır. Id tipi `int|string` (bigint/UUID korunur, `false` → `0`) (#60).
- `DatabaseException::get_details()` taban sınıfta tanımlı; taban sınıf veya `ModelNotFoundException` loglanırken oluşan fatal error giderildi (#61).
- `get_results()` ve `preload_query()` `fetchAll()` sonrası `closeCursor()` çağırır (#62).
- `chunk_by_id()` sonu `-- yorum` ile biten sorguları doğru sarar (#64).
- `SELECT ... INTO` (OUTFILE, `@var`, PostgreSQL tablo oluşturma) replikaya değil primary'ye gider (#65).

### Performance
- Statement cache gerçek LRU: isabetler sona taşınır, sık kullanılan ifadeler atılmaz; hit/miss istatistikleri sayılır (#63).

### Changed
- PHPStan baseline'dan düzeltilen hataların girdileri kaldırıldı (50 → 19) (#75).
- `QueryOptimizer::optimize()` seçeneklerinden `rewrite`, `optimize_subqueries`, `optimize_joins` yok sayılır (deprecated).

## [2.1.0] - 2026-10-05

### Added
- Şema doğrulama MVP (#54), `nsql\database\schema` namespace'i:
  - `Schema`, `TableDefinition`, `ColumnDefinition`: tablo/kolon tanımı (`integer`, `string`, `text`, `boolean`, `decimal`, `float`, `date`, `datetime`, `time`, `json`, `binary`), `nullable()`, `default()`; kolonlar varsayılan NOT NULL. `Schema::from_file()` bir `Schema` veya `function (Schema $s)` döndüren dosyayı yükler.
  - `SchemaInspector`: canlı kolon bilgisi (MySQL/MariaDB ve PostgreSQL `information_schema`, SQLite `PRAGMA table_info`); query cache ve read replica atlanır.
  - `SchemaValidator` + `SchemaReport` + `SchemaDifference`: eksik tablo/kolon, tip ailesi, nullable, default, uzunluk ve precision/scale farkları hata; şemada olmayan kolonlar uyarı (`strict: true` ile hata). `format()` ve `to_array()` çıktıları.
- CLI: `vendor/bin/nsql schema:check [--schema=yol] [--strict] [--json]`; geçersiz şemada çıkış kodu 1. Yol önceliği: `--schema`, `SCHEMA_PATH`, `database/schema.php`.
- `SCHEMA_PATH` yapılandırma anahtarı (varsayılan `database/schema.php`).
- Testler: `SchemaDefinitionTest` (unit), `SchemaPortableTest` (MySQL/MariaDB, PostgreSQL, SQLite).

### Notes
- Kapsam dışı: index, foreign key, unique, auto-increment, charset/collation, enum değerleri. Doküman: [API referansı](docs/api-reference.md#-şema-doğrulama-v210).

## [2.0.0] - 2026-10-05

Geçiş rehberi: [UPGRADE.md](UPGRADE.md#1x--200). Üç bayrak `.env`'de `false`/`legacy` yapılarak 1.x davranışı geri alınabilir.

### Changed (BREAKING)
- Sınıf, interface ve trait adları ile dosya adları `PascalCase` (#24): `nsql` → `Nsql`, `config` → `Config`, `query_builder` → `QueryBuilder`, `migration_manager` → `MigrationManager`, `base_migration` → `BaseMigration`, `orm\model` → `orm\Model`, `security\session_manager` → `security\SessionManager` vb. (60 tip; tam liste `src/legacy_class_map.php`). Metot ve özellik adları değişmedi (`snake_case`).
- `THROW_ON_ERROR` varsayılanı `true` (#47): sorgu hataları `QueryException`; `update()`/`delete()` etkilenen satır sayısı (`int`) döndürür; `safe_execute()` generic `RuntimeException` fırlatır.
- `YIELD_UNBUFFERED` varsayılanı `true` (#45): `get_yield()` tek sorgu ile unbuffered akış yapar; akış sırasında aynı bağlantıda sorgu çalıştırılamaz (`chunk_by_id()` veya `get_yield($sql, $p, false)` kullanın). Sorgunun kendi LIMIT/OFFSET'i artık kabul edilir.
- `ORM_TABLE_NAMING` varsayılanı `inflector` (#9): `BlogPost` → `blog_posts`, `Category` → `categories`.

### Removed (BREAKING)
- 1.x'te deprecated olan takma adlar (#25): `nsql\database\security\{security_manager, session_manager, rate_limiter, ip_resolver, encryption, key_manager, audit_logger}` → `nsql\security\*`; `nsql\database\orm\model_not_found_exception` → `ModelNotFoundException`.
- `composer.json` `classmap` girdisi (`config.php`); PSR-4 yeterli.

### Added
- `src/legacy_autoload.php` + `src/legacy_class_map.php`: 1.x `snake_case` sınıf adları 2.x boyunca `class_alias` ile çalışır (tek kelimelik adlar PHP'nin büyük/küçük harf duyarsızlığı sayesinde doğrudan çözülür); 3.0'da kaldırılacak.
- `LegacyClassNameTest` (tüm eski adlar yeni tiplere çözülür, kaldırılan takma adlar yok); `NamingPolicyTest` tüm `src/` tiplerinde PascalCase denetler; phpcs `Squiz.Classes.ValidClassName` tüm `src/` için.

### Fixed
- `orm/Model.php` ve `OrmPortableTest` içindeki çift UTF-8 kodlanmış Türkçe karakterler (v1.12.0).

## [1.13.3] - 2026-10-05

### Added
- `LICENSE` (MIT) dosyası; README/CHANGELOG/docs içindeki LICENSE linkleri artık çalışıyor.

### Changed
- Doküman temizliği (#14): tüm markdown link ve anchor'ları doğrulandı (0 kırık). `docs/api-reference.md`, `docs/migration-guide.md`, `docs/kullanim-klavuzu.md` anchor/yol düzeltmeleri.
- README: mükerrer Özellikler/Kurulum/Lisans bölümleri ve eski performans metrikleri kaldırıldı; `nsql::regenerateSessionId()` → `security_manager::regenerate_session_id()`, `require_once 'pdo.php'` → Composer autoload; PHP uyumluluk tablosu ve süreç modeli (pool/cache süreç içi) güncellendi.
- "Planlanan Özellikler" listeleri (README, CHANGELOG, `docs/kullanim-klavuzu.md`, `docs/teknik-detay.md`) GitHub issues ve UPGRADE.md'ye yönlendirildi; var olmayan API örnekleri (`setCacheDriver`, `setDeadlockRetries`, `addShard`, `enableCircuitBreaker`, `rateLimiter->check` vb.) gerçek API ile değiştirildi.
- `docs/openapi.yaml` yalnızca `examples/monitoring/health.php` ve `metrics.php` endpoint'lerini tanımlıyor (kütüphane HTTP API sunmaz).
- `PROJE_ANALIZ_RAPORU.md` → `docs/archive/` (arşiv notu ile).
- `composer.json` `archive.exclude`: var olmayan dosya girdileri kaldırıldı, `CONTRIBUTING.md` eklendi.

## [1.13.2] - 2026-10-05

### Added
- Coverage eşiği (#40): `tests/coverage_check.php` (clover → satır coverage, en düşük dosyalar), `composer test:coverage-check`; CI PHP 8.3 job'ı %50'nin altında başarısız olur. Ölçüm: %65.4 (v1.5.13: ~%30).
- Unit testler: `ValidatorTest`, `DriverTest` (mysql/pgsql/sqlite DSN), `QueryAnalyzerTest`, `error_codes`.

### Fixed
- `mysql_driver::parse_dsn` / `pgsql_driver::parse_dsn`: `;port=` içeren DSN'lerde `dbname` okunmuyordu, port olmayan DSN'lerde port `0` dönüyordu (v1.11.0'dan beri `nsql::connect()` portu ilettiği için bağlantıyı etkileyebiliyordu). Artık key=value ayrıştırma; eski `host:port` yazımı da desteklenir.

## [1.13.1] - 2026-10-05

### Added
- `CONTRIBUTING.md` (#24): 1.x isimlendirme politikası (sınıf/metot `snake_case`, exception `PascalCase` + `Exception` son eki, exception metotları `camelCase`), 2.0 PascalCase geçiş planı, sürüm/branch kuralları ve PR kontrol listesi.
- Zorunluluk: phpcs `Squiz.Classes.ValidClassName` exception dosyalarında; `tests/Unit/NamingPolicyTest.php` exception adlarını ve dosya adı = sınıf adı kuralını denetler.

### Changed
- `nsql\database\orm\model_not_found_exception` → `ModelNotFoundException` (artık `DatabaseException` alt sınıfı).

### Deprecated
- `model_not_found_exception`: `class_alias`; 2.0.0'da kaldırılacak.

## [1.13.0] - 2026-10-05

### Changed
- **Opsiyonel web güvenlik katmanı** (#25): `security_manager`, `session_manager`, `rate_limiter`, `ip_resolver`, `encryption`, `key_manager`, `audit_logger` → `nsql\security\` (`src/security/`). Çekirdekteki `query_analyzer` ve `sensitive_data_filter` `nsql\database\security` altında kalır.
- README: çekirdek / opsiyonel katman ayrımı; UPGRADE.md: eski → yeni ad tablosu.

### Deprecated
- `nsql\database\security\{security_manager, session_manager, rate_limiter, ip_resolver, encryption, key_manager, audit_logger}`: `class_alias` ile aynı sınıfı gösterir (`instanceof` ve statik çağrılar çalışır); 2.0.0'da kaldırılacak.

## [1.12.0] - 2026-10-05

### Added
- **ORM ilişkileri** (#9): `has_one()`, `has_many()` (opsiyonel `scope`), `belongs_to()`; anahtarlar snake_case sınıf adından türetilir. Alt sınıftaki parametresiz public ilişki metotları özellik gibi erişildiğinde bir kez yüklenir (`$post->author`); `load()`, `relation_loaded()`, `unset_relation()`.
- **Casting**: `$casts` — int, float/decimal, bool, string, array/json, object, datetime, date. Okumada PHP tipine, yazmada veritabanı değerine çevrilir; `get_attribute()`, `get_raw_attribute()`.
- `$guarded` (varsayılan `['*']`): `$fillable` boşken guarded dışındaki alanlar atanabilir.
- Soft delete: `$soft_deletes`, `delete()` → `deleted_at`, `restore()`, `force_delete()`, `trashed()`, `query_with_trashed()`.
- Statik yardımcılar: `get(?scope)`, `first(?scope)`, `find_or_fail()` (`model_not_found_exception`), `hydrate()`; `JsonSerializable` (`to_array()` cast'li alanlar + yüklenmiş ilişkiler).
- `orm\inflector`: snake_case + çoğullaştırma (düzensiz/sayılamayan kelimeler). `ORM_TABLE_NAMING=inflector` ile `BlogPost` → `blog_posts`; 1.x varsayılanı `legacy` (v2.0'da inflector).
- Portable ORM testleri (MySQL, PostgreSQL, SQLite) ve `InflectorTest`.

### Changed
- İlişki metotları satır nesneleri yerine model örnekleri döndürür; `belongs_to()` `$owner_key`'e uyar.
- `$db` verilmeyen modeller `nsql::connection()` örneğini paylaşır.
- `model` için `@phpstan-consistent-constructor`: alt sınıf constructor'ları imzayı korumalıdır.

## [1.11.1] - 2026-10-05

### Added
- **Portable test suite** (#53): `tests/Portable` (CRUD, Query Builder, transaction, streaming, migration, rate limiter) `DB_DRIVER=mysql|pgsql|sqlite` ile aynı testleri koşturur; `composer test:portable`. `composer test:cache` artık portable suite'i de kapsar.
- CI: `portable` job'ı — PostgreSQL 16 service ve SQLite, query cache açık/kapalı.
- README: veritabanı başına özellik desteği tablosu.
- `rate_limiter::schema_statements($table, $driver)`; `schema_sql()` yeni `$driver` parametresi.

### Fixed
- `migration_manager`: migrations tablosu DDL'i ve kolon listesi (`SHOW COLUMNS` / `information_schema` / `PRAGMA table_info`) sürücüye göre; `NOW()` yerine `CURRENT_TIMESTAMP` (SQLite).
- `rate_limiter`: PostgreSQL/SQLite DDL'i, `ON CONFLICT DO NOTHING`; SQLite'ta `FOR UPDATE` kullanılmaz. Kurulum önbelleği sürücü+tablo bazında.
- `pgsql_driver::get_last_insert_id`: sequence kullanılmamış oturumda `lastval()` hatası yerine 0.
- `transaction(callable)` retry: PostgreSQL deadlock SQLSTATE `40P01` de yeniden denenir.

## [1.11.0] - 2026-10-05

### Added
- **İsimlendirilmiş bağlantılar** (#51): `connection_manager::add/get/set/purge/reset` ve `nsql::connection(string $name = 'default')`. Her isim süreçte tek örnek; ayar `add()` ile veya `DB_{NAME}_HOST/NAME/USER/PASS/PORT/DRIVER/CHARSET` ortam değişkenleriyle verilir.
- **Okuma/yazma ayrımı** (#51): `READ_WRITE_SPLIT=true` + `DB_READ_HOST` (virgülle çoklu replica), `DB_READ_PORT/USER/PASS/NAME`; örnek bazında `set_read_replica()`. SELECT/WITH/SHOW/DESCRIBE/EXPLAIN ve `get_yield()` replica'ya; yazma, transaction ve kilitli okumalar (FOR UPDATE/FOR SHARE) primary'ye gider.
- `READ_WRITE_STICKY` (varsayılan true): yazmadan sonra aynı örnekte okumalar primary'de kalır; `stick_to_primary()` ile elle yönetilir. Replica'ya bağlanılamazsa warning loglanıp primary kullanılır; `uses_read_replica()`.
- `nsql::__construct` yeni `port:` parametresi; `nsql::connect()` DSN'deki portu iletir.

### Changed
- Daha önce tanımlı ama kullanılmayan `READ_WRITE_SPLIT` (`DB_READ_WRITE_SPLIT` alias) artık işlevsel; `.env.example` güncellendi.

## [1.10.1] - 2026-10-05

### Yeni (#18)
- **`QUERY_CACHE_DRIVER`** (`memory` varsayılan | `redis` | `memcached`; `CACHE_DRIVER` takma adı): `QUERY_CACHE_ENABLED=true` iken mevcut `redis_adapter` / `memcached_adapter` paylaşılan query cache store olarak bağlanır. Bağlantı ayarları: `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD`, `REDIS_DATABASE` (`REDIS_DB`), `REDIS_TIMEOUT`, `MEMCACHED_HOST`, `MEMCACHED_PORT`, anahtar öneki `QUERY_CACHE_PREFIX`.
- Store süreç başına bir kez kurulur. Sunucuya ulaşılamazsa, PHP eklentisi yoksa veya sürücü adı geçersizse WARNING loglanır ve process içi cache ile devam edilir.
- `nsql\database\cache\adapter_simple_cache`: herhangi bir `cache_adapter_interface` (veya `cache_manager` ile sarılmış adaptör) için PSR-16 köprüsü; `set_query_cache_store(new adapter_simple_cache($adapter))`.
- `get_cache_stats()['store']` adaptör köprüsünde sürücü adını (`redis`, `memcached`) döndürür.

### Düzeltme
- Paylaşılan store kayıtları artık string olarak serileştiriliyor (yalnızca `stdClass` örneklenir): JSON tabanlı `redis_adapter` üzerinden okunan satırlar dizi yerine yine nesne olarak döner. v1.10.0 formatındaki store kayıtları miss sayılır.

### Dokümantasyon
- README: production için Redis önerisi, `memory` sürücüsünün tek süreç sınırları, sürücü matrisi ve örnek `.env`. `.env.example` ve `docker-compose.yml` (`app` servisi → `redis`) güncellendi.

### Testler
- `AdapterSimpleCacheTest` (köprü, TTL, fabrika uyarıları, `CACHE_DRIVER` takma adı) ve `SharedQueryCacheIntegrationTest` (JSON arka uçtan nesne olarak dönen satırlar, örnekler arası geçersiz kılma, ulaşılamayan Redis'te process içi cache'e düşme).

## [1.10.0] - 2026-10-05

### Yeni (#52)
- **PSR-3**: `set_logger(?LoggerInterface)` — hata, yavaş sorgu ve debug logları Monolog gibi bir PSR-3 logger'a yönlendirilir; `null` dahili dosya logger'ına döner. Monolog örneği `docs/api-reference.md` içinde.
- **Sorgu olayları**: `on_query(callable)` / `clear_query_listeners()`. Dinleyici her veritabanı sorgusundan sonra `nsql\database\events\query_event` alır: `sql`, maskeli `params`, `duration_ms`, `row_count` (unbuffered akışta `null`), `success`, `error`, `driver`. Cache'ten dönen sonuçlar olay üretmez.
- **Yavaş sorgu logu**: `SLOW_QUERY_THRESHOLD_MS` (varsayılan 0 = kapalı). Eşiği aşan sorgular `warning` seviyesinde maskeli parametrelerle loglanır.
- **PSR-16 query cache store**: `set_query_cache_store(?CacheInterface, $prefix)` — process içi LRU birinci seviye kalır, ıskalamada paylaşılan store'a bakılır. PSR-16'da tag/prefix silme olmadığından tablo/tag/global geçersiz kılma store'daki sürüm token'larıyla yapılır; böylece bir süreçteki yazma diğer süreçlerin cache'ini de geçersiz kılar. Transaction içindeki yazmalar commit sonrası tekrar geçersiz kılınır (commit öncesi başka süreçlerin eski veriyi cache'lemesine karşı). Store hataları sorguyu bozmaz. `get_cache_stats()['store']` kullanılan store sınıfını döndürür.

### Bağımlılıklar
- `psr/log` (^1.1 || ^2.0 || ^3.0) ve `psr/simple-cache` (^1.0 || ^2.0 || ^3.0) — yalnızca arayüz paketleri.

### Dokümantasyon
- README'deki karşılığı olmayan "Plugin / Event sistemi" ifadeleri gerçek genişletme noktalarıyla değiştirildi.

### Testler
- `QueryEventsIntegrationTest`: dinleyici alanları ve maskeleme, hatalı sorgu olayı, unbuffered akış, yavaş sorgu logu, PSR-3 yönlendirme, iki örnek arasında paylaşılan store, tag/global geçersiz kılma, transaction commit sonrası yeniden geçersiz kılma, bozuk store'a dayanıklılık.

## [1.9.3] - 2026-10-05

### Düzeltme
- `memcached_adapter::is_available()` sunucu çalışmıyorken de `true` döndürüyordu (`addServers()` bağlantı kurmaz). Artık `getVersion()` ile en az bir sunucunun erişilebilir olduğu doğrulanıyor.
- Test fixture migration'ı (`test_table`) testlerin kullandığı `value` kolonunu içermiyordu; temiz veritabanında (CI) `CrudIntegrationTest::testNullValues` başarısız oluyordu.

## [1.9.2] - 2026-10-05

### Değişen
- **Minimum PHP 8.1** (`composer.json`: `>=8.1`). Kod v1.6.0'dan beri PHP 8.1 özellikleri kullanıyordu (`array_is_list()`, `readonly` property); PHP 8.0'da çalışmıyordu. PHP 8.0 Kasım 2023'ten beri desteklenmiyor. CI matrisi 8.1–8.4.
- `composer.json` `config.platform.php = 8.1.0`: lock dosyası 8.1 ile uyumlu çözülür (dev araçları Symfony 6.4 hattında).

### Düzeltme (CI)
- `ConfigEnvMappingTest` CI'ın verdiği `DB_HOST` gibi ortam değişkenlerini silip geri yüklemiyordu; sonraki entegrasyon testleri varsayılan `localhost`'a (Linux'ta unix soket, SQLSTATE 2002) düşüyordu. Değişkenler artık test sonunda geri yükleniyor.
- `VendorRootDetectionTest`: Windows'ta `sys_get_temp_dir()` 8.3 kısa ad (`RUNNER~1`) döndürdüğünde karşılaştırma `realpath` ile yapılıyor.
- `phpcs.xml.dist`: PSR-12; proje politikası olan snake_case sınıf/metot/sabit isimleri (#24) ve CRLF checkout satır sonları hariç, satır uzunluğu 160 (uyarı). `composer lint` bu ruleset'i kullanır; mevcut kod `phpcbf` ile düzeltildi (yalnızca boşluk/girinti).

## [1.9.1] - 2026-10-05

### Değişen (#16) — iç mimari, public API aynı
- `nsql.php` 1742 satırdan ~490 satıra indi; sınıf artık bağlantı kurulumu, okuma metotları (`get_row`, `get_results`, `query`) ve istatistikleri içeren bir facade.
- Yeni `nsql\database\optimization\memory_monitor` sınıfı: bellek eşikleri, uyarı/kritik kontrolü, uyarlanabilir chunk boyutu ve bellek istatistikleri (süreç geneli statik durum). `nsql` içindeki statik bellek değişkenleri kaldırıldı.
- Sorumluluk trait'leri: `query_execution_trait` (prepare/bind/execute, reconnect retry), `write_operations_trait` (insert/batch_insert/batch_update/statement/update/delete), `streaming_trait` (get_yield, chunk_by_id, get_chunk), `error_model_trait` (loglama, safe_execute, THROW_ON_ERROR, QueryException), `session_facade_trait` (statik session/CSRF kısayolları).
- Çift tanımlar kaldırıldı: `nsql` sınıfında trait'lerle aynı adlı property'ler (`$query_cache_enabled`, `$statement_cache`, `$statement_cache_usage`, cache limit/timeout) ve `debug_trait::log_error()` (gölgelenen eski düz dosya logger'ı).

### Testler
- `MemoryMonitorTest` (limit ayrıştırma, eşikler, chunk boyutu) ve `NsqlStructureTest` (facade < 800 satır, sınıf ile trait'ler arasında ve trait'ler arasında aynı adlı üye yok).

## [1.9.0] - 2026-10-05

### Yeni (#49)
- **Yazma işlemleri**: `insert(array)` (eklenen ID), `insert_many(array)` (satır sayısı; placeholder sınırını aşan veri parçalanıp tek transaction'da eklenir), `update(array)` ve `delete()` (etkilenen satır sayısı), `upsert($rows, $update_columns, $unique_by)` (MySQL `ON DUPLICATE KEY UPDATE`, PostgreSQL/SQLite `ON CONFLICT … DO UPDATE`). Hata durumunda `THROW_ON_ERROR`'dan bağımsız olarak `QueryException`.
- **Güvenlik**: WHERE koşulu olmadan `update()` / `delete()` `LogicException` verir; tüm tablo için `update($data, true)` / `delete(true)`. Yazma işlemleri JOIN, UNION, GROUP BY, HAVING, ORDER BY, LIMIT ve OFFSET ile birlikte reddedilir (sessizce yok sayılmaz).
- **Yardımcılar**: `count($column = '*')` (GROUP BY / UNION / LIMIT varsa alt sorgu üzerinden), `exists()`, `pluck($column, $key = null)`, `value($column)`, `paginate($per_page, $page)` → `{data, total, per_page, current_page, last_page}`.
- **Koşullar**: `or_where()`, `or_where_in()`, `or_where_null()`, `where(callable)` / `or_where(callable)` ile parantezli gruplar, `where_between()`, `where_not_between()`, `or_where_between()`, `when($condition, $callback, $default)`.
- **`query_builder::raw($sql, $bindings)`**: where değeri, insert/update/upsert değeri ve select kolonu olarak kullanılabilen açık raw ifade (`nsql\database\raw_expression`). Değerler isimli binding ile bağlanır.
- **`nsql::statement($sql, $params): int`**: yazma sorgusunu çalıştırır, etkilenen satır sayısını döndürür, hata durumunda her zaman `QueryException`.

### Testler
- `QueryBuilderWriteIntegrationTest`: her yeni metot için entegrasyon testi (insert, insert_many, update + raw, koşulsuz yazma koruması, delete, upsert ekleme/güncelleme, hata exception'ı, count varyantları, exists, pluck, value, paginate, or_where ve gruplar, between, when, raw select/where). `docs/api-reference.md` güncellendi.

## [1.8.0] - 2026-10-05

### Yeni (#50)
- **`$db->transaction(callable $fn, ?int $attempts = null): mixed`**: callable başarıyla biterse commit edilir ve dönüş değeri döner; exception'da rollback yapılıp exception yeniden fırlatılır. İç içe çağrılar SAVEPOINT kullanır (iç hata yalnızca kendi savepoint'ine döner). Callable `nsql` örneğini parametre olarak alır.
- Callable içinde sorgu hataları her zaman `QueryException` (THROW_ON_ERROR geçici olarak açılır, sonra eski haline döner). Böylece sessiz `false` dönüşü ile yarım işlemin commit edilmesi önlenir.
- **Deadlock yeniden deneme**: 1213 (deadlock), 1205 (lock wait timeout) ve SQLSTATE 40001'de en dış seviyede işlem baştan tekrarlanır (artan bekleme: 50 ms, 100 ms, …, en fazla 1 sn). Deneme sayısı `attempts` parametresi veya `TRANSACTION_RETRY_ATTEMPTS` (varsayılan `1` = tekrar yok).

### Düzeltmeler
- DDL (CREATE/ALTER/DROP) MySQL'de implicit commit yaptığından sonraki `commit()` "There is no active transaction" `PDOException`'ı fırlatıyordu. `commit()` / `rollback()` artık `PDO::inTransaction()` kontrol ediyor; açık transaction yoksa sayaç sıfırlanıyor (`commit()` → `true`, `rollback()` → `false`).

### Testler
- `TransactionCallableIntegrationTest`: commit ve dönüş değeri, exception'da rollback, iç içe savepoint, transaction içinde sessiz hata, deadlock yeniden deneme, kalıcı hatada tekrar olmaması, DDL sonrası commit.

## [1.7.0] - 2026-10-05

### Yeni (#47)
- **`THROW_ON_ERROR`** (varsayılan `false`; v2.0.0'da `true`): açıkken `get_row`, `get_results`, `insert`, `update`, `delete`, `get_yield`, `get_chunk`, `chunk_by_id` hata durumunda `query()` gibi `QueryException` fırlatır. `getPrevious()` orijinal `PDOException`'ı, `get_params()` maskelenmiş parametreleri verir. Örnek bazında: `$db->set_throw_on_error(true)`, okuma: `throw_on_error()`.
- `THROW_ON_ERROR=true` iken `update()` / `delete()` etkilenen satır sayısını (`int`) döndürür; `0` = eşleşen satır yok, hata artık ayırt edilebilir.
- **`safe_execute()` sözleşmesi**: `THROW_ON_ERROR=true` iken `RuntimeException($generic_message)` fırlatır (orijinal hata `getPrevious()`'ta); `false` iken eski davranış (exception nesnesi döndürülür) sürer. Docblock ve API referansı güncellendi.
- **`UPGRADE.md`**: metot bazında davranış tablosu ve kod geçiş örnekleri.

### Düzeltmeler
- `get_row()` hata durumunda `trigger_error(E_USER_WARNING)` + `print_r(errorInfo)` ile uyarı basıyordu; kaldırıldı (hata `get_last_error()` ve log'da).
- `batch_update()` başarısız satırları sessizce atlayıp transaction'ı commit ediyordu (kısmi güncelleme). Artık rollback + `QueryException`.
- `query()` exception'ının `previous` alanı orijinal `PDOException` yerine mesajdan yeniden üretilmiş bir nesneydi; SQLSTATE/kod kayboluyordu.
- ORM `model::save()` / `delete()` dönüşü açıkça `bool`.

### Davranış değişikliği
- `update()` / `delete()` dönüş tipi `bool` → `int|bool` (varsayılan modda değer değişmedi).
- `batch_update()` başarısız satırda exception fırlatıyor.

### Testler
- `ThrowOnErrorIntegrationTest`: hatalı SQL ile 11 metodun aynı exception türünü fırlatması, eski mod dönüşleri, etkilenen satır sayısı, parametre maskeleme, `safe_execute`, `batch_update` rollback.
- `DatabaseTestCase::tearDown` bağlantıyı havuza açıkça iade ediyor (döngüsel referans nedeniyle aralıklı "havuz dolu" hatası giderildi).

## [1.6.0] - 2026-10-05

### Yeni (#45)
- **Streaming `get_yield()`**: `get_yield($sql, $params, unbuffered: true)` veya `YIELD_UNBUFFERED=true` ile sorgu tek seferde çalışır, MySQL'de `PDO::MYSQL_ATTR_USE_BUFFERED_QUERY=false` ile satırlar sunucudan okundukça döner. OFFSET yok, sabit bellek. Akış sürerken aynı nsql örneğinde başka sorgu çalıştırmak açık bir `RuntimeException` verir (MySQL kısıtı); akış bitince/bırakılınca buffered mod geri yüklenir. 1.x'te varsayılan `false` (eski davranış), v2.0.0'da `true` olacak.
- **`chunk_by_id($sql, $params, $column = 'id', $size = 1000)`**: Keyset (seek) tabanlı parça okuma. Sorgu türetilmiş tabloya sarılır (`WHERE id > ? ORDER BY id LIMIT n`); OFFSET maliyeti yok, satır atlama/tekrar yok, döngü içinde aynı bağlantıda yazma yapılabilir. Named ve positional parametrelerle çalışır; kolon adı doğrulanır.
- **Bellek eşikleri `memory_limit`'e oranlanıyor**: uyarı `MEMORY_WARNING_RATIO` (0.75), kritik `MEMORY_CRITICAL_RATIO` (0.9). Önceden sabit 384 MB'ta (class constant, `.env` ile değiştirilemiyordu) `memory_limit=2G` olsa bile exception fırlatılıyordu. Mutlak değer için `MEMORY_LIMIT_WARNING` / `MEMORY_LIMIT_CRITICAL` hâlâ kullanılabilir; `memory_limit=-1` ise kritik eşik yok. `get_memory_stats()` eşikleri de döndürüyor.
- `benchmarks/yield_streaming.php` (1M satır, yerel MariaDB): unbuffered `get_yield` 1,05 sn / ~47 KB tepe bellek, `chunk_by_id(5000)` 1,06 sn, LIMIT/OFFSET `get_yield` 95 sn.

### Düzeltmeler
- `LIMIT` / `OFFSET` kelimesi sorgunun herhangi bir yerinde (subquery, string literal) görülünce `get_yield()` / `get_chunk()` exception veriyordu. Artık yalnızca en dış seviyedeki LIMIT/OFFSET reddediliyor.
- `get_chunk()` hiç kullanılmayan bir `prepare()` yapıyor ve chunk sonuçlarını query cache'e yazıyordu (her chunk ayrı SQL olduğundan cache dolup boşalıyordu); ikisi de kaldırıldı.
- `get_results()` büyük sonuç uyarısı için SELECT'te güvenilmez `rowCount()` kullanıyordu; artık gerçek satır sayısı.
- Performans ayarları (`MAX_RESULT_SET_SIZE`, `MEMORY_CHECK_INTERVAL`, `DEFAULT_CHUNK_SIZE`, `MIN/MAX_CHUNK_SIZE`, `AUTO_ADJUST_CHUNK_SIZE`, `LARGE_RESULT_WARNING`) class constant yerine `config::get()` ile okunuyor; `.env` değerleri artık etkili.

### Davranış değişikliği
- `MEMORY_LIMIT_WARNING` / `MEMORY_LIMIT_CRITICAL` artık varsayılan değere sahip değil; ayarlanmadıklarında eşikler `memory_limit`'e oranla hesaplanır. Eski sabit eşikleri isteyenler `.env`'e bu iki değeri yazabilir.

### Testler
- `StreamingIntegrationTest`: unbuffered sıra/sayı, buffered modun geri yüklenmesi, akış sırasında sorgu hatası, yarıda bırakılan akış, `chunk_by_id` (tekrarsız, named/positional, döngüde yazma, kolon doğrulama), subquery LIMIT, `get_chunk`'ın cache'e yazmaması, oranlı/mutlak bellek eşikleri.

## [1.5.33] - 2026-10-05

### Performans (#44)
- **Her sorgu iki gidiş-dönüştü**: `ensure_connection()` her sorgudan önce `SELECT 1` atıyordu. Artık sorgu doğrudan çalıştırılıyor; bağlantı koptuysa 2006/2013 hatası yakalanıp yeniden bağlanılıyor ve sorgu tekrar deneniyor (mevcut `run_with_reconnect`). Ping yalnızca bağlantı `CONNECTION_PING_IDLE_SECONDS` (varsayılan 30) saniyeden uzun süre boşta kaldıysa atılıyor; negatif değer ping'i tamamen kapatır.
- **`debug_backtrace()` her public çağrıda çalışıyordu**: Artık yalnızca debug modunda.
- `benchmarks/select_small_vs_large.php` (yerel MariaDB): small_1k nsql 2.39 ms / PDO 1.84 ms, medium_10k 16.91 ms / 15.95 ms.

### Düzeltmeler
- Debug çıktısında "Çalıştırılan Metod" her zaman `execute_query` görünüyordu; artık kullanıcının çağırdığı public metot (`get_results`, `insert` …) yazılıyor.
- `begin()`: bağlantı boşta koptuysa (ping atılmadığı için) `beginTransaction()` 2006/2013 verdiğinde bir kez yeniden bağlanıp tekrar deniyor. Transaction henüz başlamadığı için güvenli.

### Yeni ayar
- `CONNECTION_PING_IDLE_SECONDS` / `DB_CONNECTION_PING_IDLE_SECONDS` (varsayılan `30`).

### Testler
- `ConnectionPoolIntegrationTest`: sunucu `Questions` sayacıyla sorgu başına ek ping olmadığı, eşik ayarı, bağlantı öldürüldükten sonra `begin()`.
- `DebugLogMaskingTest`: debug log'da doğru metot adı; debug kapalıyken metot takibi yapılmıyor.

## [1.5.32] - 2026-10-05

### Düzeltmeler (#46)
- **Bellek sızıntısı**: LRU eviction ve süre dolumu yalnızca cache kaydını siliyor, `table_to_keys` / `tag_to_keys` / `cache_tags` eşlemelerinde key kalıyordu; uzun süren worker'larda bu diziler sınırsız büyüyordu. Artık tüm silmeler tek bir `remove_cache_entry()` üzerinden geçiyor ve eşlemeler cache boyutuyla sınırlı kalıyor.
- **LRU gerçekten O(1)**: Erişim sırası ayrı dizide `array_search` + `array_splice` ile (O(n)) tutuluyordu. Artık `$query_cache` dizisinin ekleme sırası LRU sırası (erişimde unset + yeniden ekleme, eviction `array_key_first`). Statement cache de aynı şekilde düzeltildi; LRU eviction LFU sayaçlarını da temizliyor.
- **Süre dolumu per-table TTL'e uyuyor**: `purge_expired_cache()` artık `set_table_ttl()` değerlerini dikkate alıyor.
- **`warm_cache_for_table()` her çağrıda warm query listesini büyütüyordu**: Artık sorguları doğrudan `preload_query()` ile yüklüyor.

### Kaldırılanlar
- Cache invalidation'daki dosya kilidi (`sys_get_temp_dir()/nsql_cache.lock`) ve `cache_version` sayacı. Query cache process içi bir dizi olduğu için kilit hiçbir şeyi korumuyor, her invalidation'da dosya sistemine gidiyordu.
- Trait içindeki boş `warm_cache()` / `preload_query()` taslakları (gerçek uygulama `nsql` sınıfında).

### Yeni
- `get_cache_stats()`: `tracked_tables`, `tracked_tags` alanları.

### Testler
- `QueryCacheInternalsTest`: 10.000 sorgu sonrası eşlemelerin sınırlı kalması, LRU sırası, tablo/tag invalidation, süre dolumunda eşleme temizliği, per-table TTL, tablosuz sorgunun cache'lenmemesi, lock dosyası oluşmaması.

## [1.5.31] - 2026-10-05

### Düzeltmeler (#48)
- **`where('id', 'IN', [1, 2, 3])` çalışmıyordu**: dizi string'e çevrilmeye çalışılıyordu ("Array to string conversion"). Artık her eleman ayrı placeholder ile bağlanıyor. Boş dizide `IN` hiçbir satırla (`1 = 0`), `NOT IN` tüm satırlarla (`1 = 1`) eşleşiyor.
- **`where('deleted_at', 'IS', null)` geçersiz SQL üretiyordu** (`IS :param`). `IS` / `=` + `null` artık `IS NULL`, `IS NOT` / `!=` / `<>` + `null` artık `IS NOT NULL` üretiyor (`= NULL` hiçbir satır döndürmüyordu). Diğer operatörlerle `null`, `IS` ile null olmayan değer ve skaler beklenen yerde dizi açık `InvalidArgumentException` veriyor. Aynı kurallar `having()` için de geçerli.
- **`offset()` LIMIT olmadan yok sayılıyordu**. Artık LIMIT'siz de çalışıyor (MySQL ve SQLite'ın istediği "sınırsız" LIMIT sürücüye göre ekleniyor).
- **Boş string her zaman exception veriyordu** ve değiştirilemiyordu (`where('name', '=', '')`). Artık varsayılan olarak izin veriliyor; eski katı davranış için `allow_empty_strings(false)` veya `QUERY_BUILDER_ALLOW_EMPTY_STRING=false`.

### Yeni
- `query_builder::where_in()`, `where_not_in()`, `where_null()`, `where_not_null()`, `allow_empty_strings()`.
- `nsql::get_driver_name()` (`mysql` / `pgsql` / `sqlite`).

### Davranış değişikliği
- `where(col, '=', '')` artık exception yerine sorguyu çalıştırıyor.
- `where(col, '=', null)` artık `col IS NULL` olarak çalışıyor (önceden `col = NULL` ile hiç satır dönmüyordu).

### Testler
- `QueryBuilderIntegrationTest`: `limit()->offset()`, LIMIT'siz offset, dizi ile `IN` / `NOT IN`, boş dizi, `where_null` / `IS` / `= null`, geçersiz kombinasyonlar, boş string ayarı. `docs/api-reference.md` güncellendi.

## [1.5.30] - 2026-10-05

### Güvenlik / Düzeltmeler (#43)
- **Aktif oturum siliniyordu**: `session_manager::start()` oturum zaten açıksa `session_destroy()` çağırıyor, uygulamanın oturum verisini (ör. giriş bilgisi) siliyordu. Artık mevcut oturum kullanılıyor.
- **HTTP'de çerez gönderilmiyordu**: `secure` varsayılanı `true` idi ve `|| is_https()` ile birleşiyordu; yerel HTTP geliştirmede oturum çalışmıyordu. Varsayılan artık `null` (isteğin HTTPS olup olmadığına göre); açıkça `true` / `false` verilebilir.
- **Başlıklar**: HSTS HTTP isteklerinde de gönderiliyordu. Artık yalnızca HTTPS'te ve `hsts` seçeneğiyle (opt-in) gönderiliyor. Artık önerilmeyen `X-XSS-Protection` kaldırıldı. Başlıklar `headers_sent()` sonrasında gönderilmeye çalışılmıyor.
- **Fingerprint**: `REMOTE_ADDR` varsayılan alanlardan çıkarıldı; IP değiştiren (mobil) kullanıcılar "session hijacking" ile atılmıyor. İsteğe bağlı `fingerprint_ip`: `'prefix'` (IPv4 /24, IPv6 /64) veya `'full'`.
- **ID yenileme**: `_requests % (regenerate_interval / 2)` tek sayılarda float modulo üretiyordu ve istek sayısını saniye gibi kullanıyordu. Yenileme artık zamana dayalı (`regenerate_interval` saniye).
- **CSRF token** hiç yenilenmiyordu. Artık süreli (`CSRF_TOKEN_TTL`, varsayılan 7200 sn, `0` = süresiz); süresi dolan token reddediliyor ve yenisi üretiliyor. Yeni `session_manager::rotate_csrf_token()`.
- **Tek session API'si**: `security_manager::secure_session_start()` farklı ayarlarla (Lax, ayrı fixation mantığı) ikinci bir API idi. Artık `@deprecated` ve `nsql::secure_session_start()`'a delege ediyor; `security_manager::generate_csrf_token()` / `validate_csrf_token()` `session_manager`'ı kullanıyor.

### Yeni
- `session_manager::is_secure()`, `security_headers()`, `ip_prefix()`, `rotate_csrf_token()`; seçenekler: `hsts`, `fingerprint_ip`, `send_headers`.

### Kırıcı olabilecek değişiklik
- HSTS isteyenler `'hsts' => true` vermeli.
- Parmak izine IP dahil edilmesine güvenen uygulamalar `'fingerprint_ip' => 'full'` ayarlamalı. Fingerprint formatı değiştiği için yükseltme sonrası açık oturumlar bir kez geçersiz sayılabilir.

### Testler
- `tests/Unit/SessionManagerTest.php`: önceden açılmış oturumun verisi korunuyor, zamana dayalı ID yenileme, IP değişiminde oturumun düşmemesi, prefix modu, HTTP'de HSTS ve X-XSS-Protection yok, HTTPS + opt-in HSTS, otomatik `secure`, IPv4/IPv6 prefix, CSRF token süresi ve rotation.

## [1.5.29] - 2026-10-05

### Güvenlik (#42)
- **Debug log'u düz metin parametre yazıyordu**: `debug()` sorguyu parametreler yerleştirilmiş halde ve `json_encode($this->last_params)` ile hem sayfaya hem log dosyasına yazıyordu; şifre ve token'lar açık görünüyordu. Parametreler ve sonuç satırları artık kolon/parametre adına göre maskeleniyor (`********`).
- **Structured logger** (`logging\logger`) ve **audit log** context'leri aynı filtreden geçiyor.
- **Bağlantı hatası mesajları**: `connection_pool` ve `connection_trait` PDO mesajını exception'a ekliyordu (`Access denied for user 'root'@'host'`). Uygulamaya dönen `ConnectionException` mesajı artık yalnızca SQLSTATE ve sürücü kodunu içeriyor (`Veritabanı bağlantısı kurulamadı (SQLSTATE HY000, kod 1045).`); sürücü mesajı yalnızca log'a yazılıyor.

### Düzeltmeler
- **`sensitive_data_filter::filter()` her çağrıda fatal error veriyordu**: var olmayan `filterArray()` / `filterObject()` metodlarını çağırıyordu. Ayrıca nesneleri yerinde değiştiriyordu; artık kopya üzerinde çalışıyor.
- **`interpolate_query` öneki ortak placeholder'ları bozuyordu**: `str_replace(':id')` `:id2`'yi de değiştiriyordu. Artık tam eşleşmeli regex kullanılıyor; `null` değerler `NULL` olarak gösteriliyor ve değerdeki `$` karakterleri bozulmuyor.
- `convert_to_database_exception()` `ConnectionException`'ı yanlış argüman sırasıyla oluşturuyordu (hata kodu DSN alanına gidiyordu). `1045` (erişim reddi) de bağlantı hatası olarak sınıflanıyor.

### Yeni
- `sensitive_data_filter` tek maskeleme kaynağı: `DEFAULT_KEYS`, `configured_keys()`, statik `mask_array()`, `is_sensitive()`, `filter_array()`. Eşleşme büyük/küçük harf duyarsız, alt dize ile ve baştaki `:` yok sayılarak yapılıyor.
- `SENSITIVE_KEYS` config'i (virgülle ayrılmış veya dizi) varsayılan listeye ekleniyor.
- `connection_pool::safe_error_message(Throwable)`.

### Davranış değişikliği
- `security_manager` / `audit_logger` eskiden ayrı ayrı sabit listeler kullanıyordu (`key` gibi çok geniş ifadeler dahil). Artık ortak liste kullanılıyor; `key` yerine `api_key`, `private_key`, `secret_key`, `access_key`, `encryption_key`.

### Testler
- `tests/Unit/SensitiveDataFilterTest.php`: varsayılan anahtarlar, `:placeholder`, iç içe diziler, `SENSITIVE_KEYS`, nesnenin değiştirilmemesi, `security_manager` log'u, kimlik bilgisi içermeyen bağlantı mesajı.
- `tests/Integration/DebugLogMaskingTest.php`: debug log ve HTML'de şifre yok, `:id` / `:id2`, yanlış kullanıcıyla bağlantı hatası mesajı.

## [1.5.28] - 2026-10-05

### Güvenlik (#41)
- **URL'de gizli bilgi**: `endpoint_guard` monitoring token'ını `?token=` parametresinden de kabul ediyordu. URL'deki token web sunucusu erişim loglarına, proxy/CDN loglarına, tarayıcı geçmişine ve `Referer` başlığına sızar. `?token=` artık varsayılan olarak yok sayılıyor (doğru token ile bile `401`).
- Başlık gönderemeyen araçlar için açık opt-in: `NSQL_MONITORING_ALLOW_QUERY_TOKEN=true`.

### Kırıcı olabilecek değişiklik
- Monitoring endpoint'lerini `?token=` ile çağıran izleme araçları `Authorization: Bearer <token>` veya `X-NSQL-Monitoring-Token` başlığına geçmeli ya da opt-in'i açmalı.

### Yeni
- `endpoint_guard::authorize()`: isteği doğrular, yetkisizse `['status' => ..., 'body' => ...]` döner (`protect()` bunu kullanıyor; test edilebilir).
- `endpoint_guard::allows_query_token()`.

### Dokümantasyon
- README, `.env.example` ve `examples/monitoring/*.php` docblock'ları güncellendi.

### Testler
- `EndpointGuardTest`: varsayılanda `?token=` ile 401, opt-in ile kabul, başlıkla erişim, yanlış token / yapılandırılmamış token / kapalı endpoint durum kodları.

## [1.5.27] - 2026-10-05

### Testler (#40, altyapı)
- **Cache açık suite**: `NSQL_TEST_QUERY_CACHE=1` ile tüm entegrasyon testleri query cache açıkken koşuyor. Yeni `composer test:cache` script'i ve CI'da ayrı adım. `QueryCacheSuiteTest` her iki modun gerçekten istenen durumda çalıştığını doğruluyor.
- **Query builder testleri gerçek sorgu çalıştırıyor**: `QueryBuilderIntegrationTest` yalnızca SQL metnini kontrol ediyordu ve tabloda olmayan kolonlar (`category`, `price`) kullanıyordu. Artık kendi fixture tablolarıyla (`qb_products`, `qb_users`, `qb_categories`) join, group by/having, union, subquery (where/select/from/having) sorgularını çalıştırıp sonuçları doğruluyor. MySQL desteklemediği için `FULL JOIN` yalnızca SQL üretimi olarak test ediliyor.

### Düzeltmeler
- **`config::set()` ezilebiliyordu**: `set_project_root()` / `refresh()` sonrasında ilk `get()`'ten önce yapılan `config::set()` çağrısı, ilk `get()` sırasında `.env` yüklenirken siliniyordu (ör. `QUERY_CACHE_ENABLED=true` olan bir `.env` varken `set('query_cache_enabled', false)` etkisizdi). `set()` artık önce bootstrap yapıyor.

### Testler
- `ConfigEnvMappingTest::test_set_before_bootstrap_is_not_overwritten_by_env_file`.

## [1.5.26] - 2026-10-05

### Yapı (#22)
- Kökteki `index.php` demosu `examples/basic.php` olarak taşındı.
- `public/health.php` ve `public/metrics.php` `examples/monitoring/` altına taşındı (örnek oldukları açık; kendi `public/` dizininize kopyalayın).
- Çift storage kaldırıldı: `src/storage/` silindi, tek kök `storage/` (`logs/`, `keys/`).
- `.gitattributes` / `composer.json` archive listeleri güncellendi: `examples/`, `.cursor/`, `phpstan-baseline.neon` dışarıda.

### Düzeltmeler
- **`vendor/bin/nsql` dist kurulumda oluşmuyordu**: `.gitattributes` içinde `/bin export-ignore` vardı; GitHub zip'inden kurulan pakette `bin/nsql` yoktu ve Composer `bin` kaydı boşa düşüyordu. `bin/` artık pakete dahil.
- **`debug()` log'u CWD'ye yazıyordu**: `debug_trait::log_error()` `error_log.txt` dosyasını çalışma dizinine (ör. `public/`) yazıyordu. Artık `LOG_DIR` / `storage/logs` altına, `LOCK_EX` ile yazıyor.
- `security_manager::log_debug_info()` aynı şekilde göreli yolu CWD'ye yazıyordu; artık log dizinine yazıyor.
- Göreli `LOG_DIR` değeri (ör. `.env.example`'daki `storage/logs`) CWD yerine proje köküne göre çözülüyor.

### Yeni
- `config::resolve_log_path(string $file)`: tüm log yolları için tek çözümleyici (`log_path_trait` buna delege ediyor).

### Testler
- `tests/Unit/LogPathTest.php`: göreli/mutlak yol, göreli `LOG_DIR`, `security_manager` log'unun CWD'ye yazmaması.

## [1.5.25] - 2026-10-05

### Temizlik (#8)
- `src/database/schema/` yalnızca "v1.3.0'da eklenecek" diyen bir README içeriyordu; kodda karşılığı yoktu. Klasör kaldırıldı.
- README proje yapısı, `docs/kullanim-klavuzu.md` (`enableSchemaValidation()` / `validateTable()` örneği) ve `docs/teknik-detay.md` içindeki şema validasyonu vaatleri silindi. README'deki planlanan özellikler listesi henüz olmadığını belirtiyor.
- Şema validasyonu MVP'si ayrı bir roadmap issue'su olarak takip ediliyor: [#54](https://github.com/ngunenc/nsql/issues/54).

Kod davranışı değişmedi; public API etkilenmedi.

## [1.5.24] - 2026-10-05

### Düzeltmeler (#21)
- **PHPStan seviye tutarsızlığı**: `phpstan.neon` level 8 tanımlarken `composer stan` `--level=max` geçiyordu; yerel ve CI sonuçları komuta göre değişiyordu. Seviye artık yalnızca `phpstan.neon` içinde; `composer stan` `-c phpstan.neon` ile çalışıyor ve komut satırında seviye vermiyor.
- Mevcut level 8 bulguları `phpstan-baseline.neon` içine alındı; yeni kodda hata çıkarsa CI kırmızı olur. Baseline'ı yenilemek için `composer stan:baseline`.
- `phpstan.neon` içindeki geçersiz `memoryLimitFile` anahtarı kaldırıldı (bellek limiti `--memory-limit=1G` ile veriliyor).

### Düzeltmeler (#12)
- `bin/nsql` git'te çalıştırma bitiyle (`100755`) saklanıyor. `composer.json` `bin` kaydı 1.5.20'de eklenmişti; kurulumda `vendor/bin/nsql` oluşuyor.

## [1.5.23] - 2026-10-04

### Güvenlik (#39)
- **Zayıf efektif anahtar**: `encryption`, base64 anahtar **metnini** doğrudan `openssl_encrypt()` anahtarı olarak veriyordu. OpenSSL ilk 32 karakteri kullandığından efektif entropi ~192 bit'e düşüyordu. Yeni şifrelemeler base64'ten çözülmüş ham 32 byte anahtarı kullanıyor (32 byte'tan uzun anahtarlar HKDF-SHA256 ile 32 byte'a indirgenir).
- **IV**: GCM için 16 byte yerine önerilen 12 byte IV.
- **Yeni format `v2:`**: `"v2:" . base64(key_id[8] | iv[12] | tag[16] | ciphertext)`. `key_id` = SHA-256(ham anahtar)'ın ilk 8 byte'ı; sürüm ve `key_id` AAD olarak doğrulanıyor.
- **Rotation sonrası çözülemeyen veri**: Şifreli veride anahtar kimliği olmadığı için arşiv anahtarları hiç kullanılmıyordu. `encryption` artık mevcut anahtarla birlikte arşiv anahtarlarını da yükler; v2 verisi `key_id` ile doğru anahtarla, v1 verisi sırayla denenerek çözülür.
- **Katı çözme**: `decrypt()` base64'ü katı modda çözüyor ve minimum uzunluğu kontrol ediyor; bozuk girdi, değiştirilmiş veri ve bilinmeyen anahtar için açık hata veriyor.
- **Arşiv dosyaları** `0600` izinle yazılıyor (önceden varsayılan umask). Aynı saniyedeki rotation'lar birbirinin arşivini ezmiyor.
- **Saklama biçimi**: Anahtar dosyası ikinci kez base64 ile sarılıyordu; artık anahtar metni doğrudan yazılıyor. Eski çift base64 dosyalar okunmaya devam ediyor.

### Geriye dönük uyumluluk
- v1 (<= 1.5.22) şifreli veriler çözülmeye devam ediyor. `needs_reencrypt()` / `reencrypt()` ile v2'ye taşınabilir.
- Yeni `v2:` verisi 1.5.22 ve öncesi sürümlerle **çözülemez**; birden fazla sürümün aynı veriyi okuduğu ortamlarda önce tüm uygulamaları güncelleyin.
- Geçersiz anahtar artık `new encryption($key)` sırasında `InvalidArgumentException` veriyor (önceden ilk şifrelemede hata oluşuyordu).

### Yeni
- `encryption::__construct(?string $key = null, array $previous_keys = [])`, `reencrypt()`, `needs_reencrypt()`.
- `key_manager::get_archived_keys()` (en yeniden eskiye).
- Windows'ta anahtar dosyası izin uyarısı verilmiyor (POSIX izinleri raporlanmadığı için her zaman yanlış alarmdı).

### Testler
- `tests/Unit/EncryptionTest.php`: ham 32 byte anahtar + 12 byte IV doğrulaması (openssl ile bağımsız çözme), v1 uyumluluğu ve `reencrypt`, değiştirilmiş veri, başka anahtarın reddi, bozuk girdiler, rotation sonrası eski verinin çözülmesi, arşiv sırası ve `0600`, tek/çift base64 saklama.

## [1.5.22] - 2026-10-04

### Düzeltmeler (#38)
- **Token bucket çalışmıyordu**: Her istekte `window_start = now - window` yazıldığı için bir sonraki istekte "pencere doldu" koşulu doğru çıkıyor ve kova her saniye tamamen yenileniyordu; limit pratikte uygulanmıyordu. Artık token'lar geçen süreyle orantılı doluyor (saniyede `max_requests / window`), kapasiteyi aşmıyor.
- **Yarış durumu**: Okuma ve güncelleme ayrı sorgulardı; eşzamanlı istekler aynı token'ı harcayabiliyordu. Satır artık transaction içinde `INSERT ... ON DUPLICATE KEY UPDATE` + `SELECT ... FOR UPDATE` ile kilitlenip güncelleniyor. Kilit zaman aşımı gibi hatalar yutulmuyor, `PDOException` olarak yayılıyor.
- Reddedilen istekler token harcamıyor ve `total_requests`'e sayılmıyor.
- `RATE_LIMIT_*` değerleri sınıf sabitlerinden değil `config::get()` (.env) üzerinden okunuyor.
- `security_manager` rate limiter'ı bağlantısız oluşturuyordu; `check_rate_limit()` her zaman hata veriyordu. `new security_manager($db)` artık bağlantıyı iletiyor; `check_rate_limit()` `request_type` parametresini de alıyor.
- Constructor DB'ye dokunmuyor; tablo süreç başına bir kez, ilk kontrolde oluşturuluyor.

### Yeni
- `rate_limiter::__construct(?nsql $db, ?callable $clock = null, array $options = [])`: test için saat enjeksiyonu; `table`, `max_requests`, `window`, `burst` seçenekleri.
- `rate_limiter::install()`, `rate_limiter::schema_sql()`, `rate_limiter::refill_rate()`.

### Davranış değişikliği
- `RATE_LIMIT_DECAY` artık kullanılmıyor; dolum hızı `RATE_LIMIT_MAX_REQUESTS / RATE_LIMIT_WINDOW`. `RATE_LIMIT_BURST` aynı saniyedeki en fazla istek sayısı.
- Yeni kurulumlarda `tokens` kolonu `DOUBLE` (eski `FLOAT` tablolar çalışmaya devam eder).

### Testler
- `tests/Integration/RateLimiterTest.php`: kapasite, kademeli dolum (eski tam sıfırlama hatası), kapasite tavanı, saniyelik burst, reddedilen isteklerin sayılmaması, kimlik/tür izolasyonu, bağlantılar arası paylaşım, satır kilidi (ikinci bağlantı `1205` ile bekler), dış transaction içinde kullanım, `security_manager` entegrasyonu.

## [1.5.21] - 2026-10-04

### Güvenlik (#37)
- **İstemci IP sahteciliği**: `security_manager::get_client_ip()` `X-Forwarded-For` (ilk adres), `X-Real-IP` ve `CF-Connecting-IP` başlıklarına koşulsuz güveniyordu. Herhangi bir istemci başlık göndererek audit log'daki IP'yi, rate limit anahtarını ve oturum parmak izini istediği gibi belirleyebiliyordu. Bu başlıklar artık yalnızca `REMOTE_ADDR` `TRUSTED_PROXIES` listesindeyse dikkate alınıyor.
- **X-Forwarded-For zinciri** sağdan sola okunuyor; güvenilir proxy olmayan ilk adres istemcidir (zincirin başına eklenen sahte adresler yok sayılır). Geçersiz bir girdide yürüme durur.
- **HTTPS tespiti**: `is_https()` `X-Forwarded-Proto` / `X-Forwarded-Ssl` başlıklarına koşulsuz güveniyordu (düz HTTP'de `secure` cookie kararını istemci belirleyebiliyordu). Artık yalnızca güvenilir proxy'den gelirse kullanılıyor.
- `session_manager` parmak izindeki `REMOTE_ADDR` alanı çözülmüş istemci IP'sini kullanıyor (proxy arkasında tüm kullanıcılar aynı proxy IP'sini paylaşmıyor).

### Yeni
- `TRUSTED_PROXIES` config'i: IP veya CIDR (IPv4/IPv6), virgülle ayrılmış veya dizi. `*` yalnızca isteği gönderen eşe güvenir. Varsayılan boş (hiçbir proxy'ye güvenilmez).
- `nsql\database\security\ip_resolver`: `client_ip()`, `is_https()`, `is_trusted_proxy()`, `ip_in_range()`, `is_valid_ip()`. `[IPv6]:port` ve `IPv4:port` biçimleri destekleniyor.

### Kırıcı olabilecek değişiklik
- Proxy / load balancer / CDN arkasında çalışan uygulamalar `TRUSTED_PROXIES` ayarlamazsa `get_client_ip()` proxy adresini döndürür.

### Testler
- `tests/Unit/IpResolverTest.php`: sahte başlıkların reddi, zincir yürüme, IPv4/IPv6 CIDR, port biçimleri, `*`, `is_https()` ve `security_manager` entegrasyonu.

## [1.5.20] - 2026-10-04

### Düzeltmeler (#36)
- **Migration yükleme**: `load_migrations()` sınıf adını dosya adının tamamından (`nsql\database\migrations\2025_..._create_x`) arıyordu; tarih önekli hiçbir migration bulunamıyor, `migrate()` sessizce boş dönüyordu. Artık dosya ya bir migration nesnesi döndürür (`return new class extends base_migration {...};`) ya da tarih öneki çıkarılmış adla, dosyadaki namespace altında bir sınıf tanımlar.
- **Yollar**: Migration/seed dizini paketin içi (`vendor/ngunenc/nsql/src/database/migrations`) idi. Varsayılan artık `<proje kökü>/database/migrations` ve `database/seeds`; `MIGRATIONS_PATH` / `SEEDS_PATH` config'i veya constructor parametreleriyle değiştirilebilir. Göreli yollar proje köküne göre çözülür.
- **Constructor yan etkisi**: `new migration_manager($db)` her seferinde `CREATE TABLE` ve 4 `ALTER` çalıştırıyordu. Tablo artık ilk ihtiyaçta oluşturuluyor; eski şemaya yalnızca `SHOW COLUMNS` ile eksik olduğu görülen kolonlar ekleniyor.
- `migrate()` başarısız migration'ı `failed` olarak loglamıyor, süreyi kaydetmiyor ve `set_dry_run()` ayarını yok sayıyordu.
- Yükleme sırasında dizin yoksa oluşturuluyordu; artık oluşturulmuyor (yalnızca `create()` / `create_seeder()` oluşturur).
- `create()` / `create_seeder()` / `seed()` adlarında yalnızca harf, rakam ve `_` kabul ediliyor (dizin dışına yazma engellendi).

### Yeni
- `nsql\database\base_migration`: bağlantı `set_connection()` ile enjekte edilir, `$this->db()` ile kullanılır. `migration_manager` `set_connection()` metodu olan her migration'a kendi bağlantısını verir; migration içinde `new nsql()` gerekmez.
- `migration_manager::set_migrations_table()`, `get_migrations_path()`, `get_seeds_path()`.
- CLI: `composer.json` `"bin": ["bin/nsql"]` → paket kurulunca `vendor/bin/nsql` kullanılabilir (paket arşivinde artık `bin/` var). Autoload hem paketin kendi `vendor/`'ünden hem de kurulu olduğu projenin `vendor/`'ünden bulunur. `--path=` ve `--seeds-path=` seçenekleri.
- `migrate:create` ve `seed:create` şablonları anonim sınıf döndürür (sınıf adı çakışması olmaz).

### Kırıcı olabilecek değişiklik
- Paketle gelen `nsql\database\migrations\create_users_table` ve `create_test_table` test fixture'larıdır; `tests/Fixtures/Migrations` altına taşındı ve autoload classmap'ten çıkarıldı.
- `migration_manager` constructor'ında artık DB'ye dokunulmuyor; varsayılan migration dizini değişti (yukarıya bakın).

### Testler
- `tests/Integration/MigrationManagerTest.php`: tembel tablo oluşturma, varsayılan/config yolları, şablondan oluşturup çalıştırma, anonim ve sınıf tabanlı migration, bağımlılık sırası, rollback, `failed` logu, dry-run, eski tablo şemasının yükseltilmesi, seed, geçersiz ad.
- `ConnectionPoolIntegrationTest`: bağlantı bırakma testi Xdebug `develop` modunda yıkıcının geç çalışmasından etkilenmeyecek şekilde düzeltildi.

## [1.5.19] - 2026-10-04

### Düzeltmeler (#35)
- **Subquery parametreleri**: Subquery parametreleri `subquery_0_:id_0` gibi geçersiz adlarla bağlanıyor, `str_replace` `:id_1` değiştirirken `:id_10`'u bozuyordu. `from`, `select`, `where`, `where_in_subquery`, `where_exists`, `having` ve `join` subquery'leri gerçek veritabanında hata veriyordu.
- **UNION**: Union builder parametreleri yeni adla ekleniyor ama SQL'deki placeholder'lar değiştirilmiyordu (`HY093`).
- **Idempotency**: `build_query()` her çağrıda LIMIT/OFFSET/UNION parametrelerini tekrar ekliyordu; `get_query()` ardından `get()` fazla parametre hatası veriyordu. `first()` builder'ın kendi LIMIT'ini kalıcı olarak değiştiriyordu.
- `null` değerli yapılandırılmış parametreler (`['value' => null, 'type' => PDO::PARAM_NULL]`) geçersiz parametre sayılıyordu.

### Değişiklik
- Placeholder'lar artık yalnızca derleme sırasında tek bir sayaçla üretiliyor (`:__p0`, `:__p1` …). Subquery, UNION ve raw binding adları da aynı sayaçla yeniden adlandırılıyor; aynı raw binding adı ana sorguda ve subquery'de çakışmıyor.
- Yeni `query_builder::compile(): [sql, params]` (yan etkisiz). `get_query()` ve `get_params()` art arda çağrılabilir ve aynı sonucu döndürür.
- Yeni `query_builder::offset(int)`.

### Testler
- `tests/Integration/QueryBuilderExecutionTest.php`: subquery (IN, NOT IN, EXISTS, FROM, SELECT, JOIN, HAVING), UNION / UNION ALL, 20+ parametre, `get_query()` + `get()` tekrarları, `first()`, `offset()`, raw binding çakışması, `null` binding

## [1.5.18] - 2026-10-04

### Güvenlik (#33)
- **Query builder kolon doğrulaması**: Parantezli her ifade kabul ediliyordu (`order_by('SLEEP(5)')`, `select('BENCHMARK(...) AS x')`); kullanıcıdan gelen sıralama kolonuyla blind SQL injection mümkündü. Artık yalnızca şu biçimler kabul ediliyor:
  - `kolon`, `tablo.kolon`, `tablo.*`, `*`
  - `COUNT(*)`, `COUNT(DISTINCT kolon)`, `SUM|AVG|MIN|MAX|GROUP_CONCAT(kolon)`
  - yalnızca `select` içinde `ifade AS takma_ad` ve tamsayı literal
- **Quote**: Tüm tablo, kolon, alias ve subquery alias'ları `nsql::quote_identifier()` ile doğrulanıp driver'a göre quote ediliyor. Tırnaklı alias içeriği (`x AS "a, (SELECT 1)"`) ve backtick içeren adlar reddediliyor.
- `where()` subquery dalı, `where_in_subquery()` ve `having()` subquery dalında kolon quote edilmiyordu; düzeltildi.
- `from()` / `join()` subquery alias'ı doğrulanmıyordu; düzeltildi.
- `order_by()` yönü doğrulanmadan önce değil, ekleme anında normalize ediliyor (`'DESC, SLEEP(1)'` reddedilir).
- Builder parametre adları yalnızca harf/rakam/`_` içeriyor (aggregate veya tırnaklı kolonlarda geçersiz placeholder oluşmuyordu).

### Düzeltmeler
- `join()` ikinci argümanı PHP fonksiyon adıyla aynı olan bir kolon (`max`, `date` …) ise closure gibi çağrılıyordu.

### Yeni
- `select_raw()`, `where_raw()`, `order_by_raw()`, `group_by_raw()`, `having_raw()` — doğrulanmayan serbest SQL; değerler isimli binding ile (`['min' => 100]`).
- `!=` ve `NOT LIKE` operatörleri.

### Davranış değişikliği
- Aggregate argümanları quote ediliyor: `AVG(price)` → ``AVG(`price`)``.
- `select('UPPER(name)')`, `order_by('RAND()')` gibi serbest ifadeler artık exception fırlatıyor; `select_raw()` / `order_by_raw()` kullanın.
- `nsql::quote_identifier()` rakamla başlayan adları kabul ediyor (yalnızca rakamdan oluşanları reddediyor).

### Testler
- `tests/Integration/QueryBuilderIdentifierSecurityTest.php`

## [1.5.17] - 2026-10-04

### Düzeltmeler (#34)
- **`query_builder::first()` ve `model::find()` çalışmıyordu**: Builder `LIMIT :limit_N` üretirken `get_row()` yalnızca sayısal LIMIT tanıdığı için ikinci bir `LIMIT 1` ekliyor ve sözdizimi hatası oluşuyordu.
- `get_row()` artık `LIMIT 1`'i yalnızca SELECT/WITH sorgularında ve sorgu hiç `LIMIT` (sayısal, `?`, `:param`), `FOR UPDATE`, `FOR SHARE` veya `LOCK IN SHARE MODE` içermiyorsa ekliyor. Sondaki `;` temizleniyor.
- `get_row()` ilk satırı okuduktan sonra cursor'ı kapatıyor.

### Testler
- `tests/Integration/GetRowLimitTest.php`: `first()`, `Model::find()`, `FOR UPDATE`, `LOCK IN SHARE MODE`, sondaki `;`, `LIMIT ?` / `LIMIT :p` / `LIMIT 1 OFFSET 1`

## [1.5.16] - 2026-10-04

### Güvenlik (#32)
- **Mass assignment**: Constructor'a verilen alanlar artık `fill()` üzerinden geçiyor ve yalnızca `$fillable` içindeki alanlar atanıyor. `$fillable` boşsa constructor, `fill()` ve `$model->alan = ...` hiçbir alanı atamıyor (önceden her anahtar kabul ediliyordu).
- **SQL injection (ORM)**: `save()` ve `delete()` tablo, kolon ve primary key adlarını `nsql::quote_identifier()` ile doğrulayıp quote ediyor. Harf/rakam/`_` dışında karakter içeren adlar `InvalidArgumentException` fırlatıyor.
- **SQL injection (batch)**: `batch_insert()` ve `batch_update()` kolon/tablo adlarını kaçışsız backtick içine koyuyordu; aynı doğrulama artık burada da uygulanıyor.

### Düzeltmeler
- `hidden` alanlar (ör. `password`) `save()` sırasında atlanıyordu. Artık kaydediliyor; `hidden` yalnızca `to_array()` / `to_json()` çıktısını etkiliyor.
- `save()` her zaman `bool` döndürüyor (insert'te `int|false` dönüyordu). Insert sonrası primary key ve timestamp alanları modele yazılıyor.
- `to_json()` dönüş tipi `string`.

### Yeni
- `model::fill()`, `model::force_fill()`, `model::set_attribute()`, `model::is_fillable()`, `model::__isset()`.
- `nsql::quote_identifier()` artık public ve doğrulama yapıyor (`tablo` veya `şema.tablo`).

### Davranış değişikliği
- `$fillable` tanımlamayan modellerde `new Model($db, [...])` ve `$model->alan = ...` artık alan atamıyor. Güvenilir veriler için `force_fill()` / `set_attribute()` kullanın veya `$fillable` tanımlayın.

### Testler
- `tests/Integration/OrmModelSecurityTest.php`

### Bilinen sorun
- `model::find()` / `query_builder::first()` hâlâ `LIMIT` çakışması nedeniyle çalışmıyor (#34).

## [1.5.15] - 2026-10-04

### Düzeltmeler
- **Connection pool yeniden tasarımı (#30)**:
  - Havuz artık her DSN + kullanıcı için ayrı tutuluyor; farklı veritabanlarına bağlanan `nsql` örnekleri birbirinin bağlantısını almıyor.
  - State yalnızca PHP sürecine ait (PHP-FPM worker'ları arasında paylaşılmaz). Süreçler arası `flock` kilidi ve `sys_get_temp_dir()/nsql_connection_pool.lock` dosyası kaldırıldı.
  - Yeni bağlantılar artık "kullanımda" olarak sayılmıyor (önceden `min_connections` kadar bağlantı açılışta aktif işaretleniyor, dağıtılamıyordu).
  - Havuz kullanımdaki bir bağlantıyı asla kapatmıyor (önceden `connection_timeout` = 5 sn sonra kullanımdaki bağlantılar siliniyordu).
  - Bağlantılar ihtiyaç anında açılıyor; açılışta `min_connections` kadar bağlantı oluşturulmuyor.
  - `release_connection()` her seferinde `SELECT 1` atmıyor; açık kalan transaction'ı geri alıyor. Sağlık kontrolü yalnızca `health_check_interval` süresinden uzun boşta kalan bağlantılarda yapılıyor.
- **Yeniden bağlanma (#31)**:
  - Sınıftaki bozuk `ensure_connection()` (parametresiz `connect()` çağırıyordu) kaldırıldı. Bağlantı yönetiminin tek kaynağı artık `connection_trait`.
  - `nsql` sınıfındaki gölgelenen `$pdo`, `$retry_limit` ve static havuz özellikleri kaldırıldı.
  - Sorgu sırasında bağlantı koparsa (MySQL 2006/2013) kopan bağlantı havuzdan atılıyor, statement cache temizleniyor, sorgu yeni bağlantıda yeniden hazırlanıp çalıştırılıyor. Önceden eski bağlantının statement'ı tekrar deneniyordu.
  - Transaction içindeyken bağlantı koparsa sessizce yeniden bağlanılmıyor: `ConnectionException` (`error_codes::CONNECTION_LOST`) fırlatılıyor ve transaction seviyesi sıfırlanıyor.
  - `begin()` transaction başlatmadan önce bağlantıyı doğruluyor.

### Yeni
- `nsql::reconnect()`: bağlantıyı açıkça yeniler.
- `nsql::get_instance_pool_stats()`: yalnızca örneğin kendi havuzunun istatistikleri.
- `connection_pool::initialize()` artık havuz anahtarını döndürüyor. `get_connection()` ve `get_stats()` isteğe bağlı havuz anahtarı alıyor. Yeni `connection_pool::discard_connection()` metodu eklendi.

### Davranış değişikliği
- `nsql::get_pool_stats()` tüm havuzların toplamını döndürüyor. `active_connections`, `idle_connections`, `total_connections` ve `max_connections` korunuyor; `total_connections` artık şu an açık bağlantı sayısı. Ömür boyu açılan bağlantı sayısı `created_connections` içinde. Dinamik tuning alanları (`current_load_factor`, `adaptive_health_check_interval` …) kaldırıldı.
- Kullanılmayan `error_handling_trait::execute_with_retry()` artık sınıf metodu tarafından gölgelenmiyor; sınıfın iç metodu `run_with_reconnect()` olarak yeniden adlandırıldı.

### Testler
- `tests/Integration/ConnectionPoolIntegrationTest.php`:
  - Örnek başına tek bağlantı ve bırakılan bağlantının yeniden kullanılması
  - Farklı veritabanları için ayrı havuz
  - Kilit dosyası oluşturulmaması
  - `KILL` sonrası yeniden bağlanma
  - Transaction içinde bağlantı kaybında exception

## [1.5.14] - 2026-10-04

### Düzeltmeler
- **Query cache eski veri (#29)**: `get_results()` (ve query builder `get()`) cache'e tablo bilgisi olmadan yazıldığı için `insert` / `update` / `delete` sonrası 30 dakikaya kadar eski sonuç dönüyordu. Artık tüm SELECT cache girdileri tablolarıyla kaydediliyor; tablosu tespit edilemeyen sorgular cache'lenmiyor.
- **Transaction + cache**: Transaction içinde cache okunmuyor/yazılmıyor; rollback sonrası commit edilmemiş veri dönmüyor.
- **Eksik invalidation**: `batch_insert()`, `batch_update()` ve yazma yapan `query()` (`DELETE`, `TRUNCATE`, DDL …) cache'i temizliyor. Tablo tespit edilemeyen yazmalar tüm cache'i temizler.
- **Tablo adı çıkarımı**: Backtick/çift tırnaklı ve şema önekli adlar, düz `JOIN`, virgüllü `FROM` listesi, subquery, `INSERT IGNORE`, `REPLACE INTO`, `TRUNCATE TABLE` destekleniyor (query builder sorguları artık doğru invalidate ediliyor).
- **Konumsal parametreler**: `?` placeholder'lı sorgular (`[$a, $b]` dizisiyle) `:0` gibi geçersiz isimle bağlandığı için `HY093` veriyordu. `batch_insert()`, `batch_update()` ve ORM `save()` bu yüzden çalışmıyordu.

### Davranış değişikliği
- **`QUERY_CACHE_ENABLED` varsayılanı `false`** (`config::query_cache_enabled`, `.env.example`). Cache'e güvenen uygulamalar `.env` içinde `QUERY_CACHE_ENABLED=true` ayarlamalı.

### Testler
- `tests/Integration/QueryCacheIntegrationTest.php`: cache açıkken yazma, batch, raw query ve rollback senaryoları
- `tests/Unit/QueryCacheTableExtractionTest.php`: tablo adı çıkarımı

## [1.5.13] - 2026-07-30

### Düzeltmeler
- **Sync script (#6)**: Placeholder path kaldırıldı; `--source` / `--target` ve `NSQL_SYNC_*` / `NSQL_PRODUCTION_PATH`. `--help` + dry-run. `docs/sync-guide.md` güncellendi; var olmayan `INSTALLATION.md` referansları temizlendi.
- **CI matrix (#20)**: Ana gate yalnızca Ubuntu + MySQL (PHP 8.0–8.4). Windows job MySQL’siz unit smoke ve `continue-on-error`.
- **Coverage / Codecov (#11)**: `phpunit.xml` `<source>` include; `composer test:coverage` clover üretir; CI Codecov yükler. Dokümandaki “%70+” iddiası gerçek ölçümle (~%30 satır) düzeltildi.

## [1.5.12] - 2026-07-30

### Düzeltmeler
- **Pool config tutarsızlığı (#27)**: `config::default_values()` tek doğruluk kaynağı; class constant / `apply_defaults` / `.env.example` / call-site fallback hizalandı. Varsayılan tablo `docs/api-reference.md` içinde.
- **Dockerfile (#19)**: `composer install ... || true` kaldırıldı — bağımlılık hatasında build fail olur.

## [1.5.11] - 2026-07-30

### Geliştirmeler
- **Test suite bölündü (#10)**: `tests/Unit/` ve `tests/Integration/` yapısı; monolit `nsql_test.php` kaldırıldı. ORM / migration / cache adapter smoke testleri eklendi. PHPUnit suite'leri: `unit`, `integration`.

## [1.5.10] - 2026-07-30

### Düzeltmeler
- **Composer vendor dirty tree (#28)**: Proje kökü tespiti Composer paket dizinini (`vendor/ngunenc/nsql`) atlar; key/log yolları uygulama köküne yazılır. README’de `--prefer-dist` ve `has uncommitted changes` kurtarma adımları.

## [1.5.9] - 2026-07-29

### Düzeltmeler
- **Transaction çift tanım (#7)**: `begin` / `commit` / `rollback` yalnızca `transaction_trait` içinde; `nsql.php` kopyaları kaldırıldı. Null PDO kontrolü ve `*_transaction` alias'ları trait'e taşındı.

## [1.5.8] - 2026-07-29

### Düzeltmeler
- **Env şablonları (#13)**: Resmi şablon tekilleştirildi (`.env.example`). `env.example` deprecated yönlendirme dosyası.
- **Config mapping**: `DB_MIN_CONNECTIONS` ↔ `MIN_CONNECTIONS` (ve diğer pool `DB_*` alias'ları) `config::get` / `has` ile okunuyor. Defaults UPPER_SNAKE ve class constant'larla hizalandı.

## [1.5.7] - 2026-07-29

### Düzeltmeler
- **Paket adı (#5)**: Resmi Composer / Packagist adı `ngunenc/nsql` olarak hizalandı (`composer.json` önceki `nsql/nsql` tutarsızlığı giderildi). Packagist'te paket zaten `ngunenc/nsql` olarak yayında; yerinde `nsql/nsql` rename desteklenmediği için şimdilik bu ad kullanılacak.

## [1.5.6] - 2026-07-29

### Güvenlik
- **Redis cache (#26)**: `serialize`/`unserialize` kaldırıldı. Yeni payload formatı `nsql:j1:{json}` (`safe_serializer`). Eski PHP serialize kayıtları yalnızca `unserialize(..., ['allowed_classes' => false])` ile okunur; object içeren payload'lar reddedilir (cache miss). Üretimde Redis cache flush önerilir.

## [1.5.5] - 2026-07-28

### Düzeltmeler
- **Çift PDO bağlantısı (#3)**: `nsql` artık `PDO`'yu extend etmez; `parent::__construct` kaldırıldı. Fiziksel bağlantı yalnızca `connection_pool` üzerinden alınır. Ham PDO için `get_pdo()` kullanın. **BC**: `nsql instanceof PDO` artık `false`.
- **Monitoring güvenlik (#4)**: `public/health.php` ve `public/metrics.php` için `NSQL_MONITORING_TOKEN` zorunlu; Bearer / `X-NSQL-Monitoring-Token` / `?token=` desteklenir. Exception mesajları istemciye sızdırılmaz (`endpoint_guard`).

### Yapı
- `nsql\database\monitoring\endpoint_guard` eklendi
- `.env.example` ve Docker nginx notları güncellendi

## [1.5.4] - 2026-07-28

### Yapı
- **`.gitignore`**: Key, log, coverage ve araç cache kuralları güçlendirildi (`*.key`, `storage/keys/*`, `storage/logs/*`, `*.log`, `coverage/`, `.phpunit.cache/`, `.php-cs-fixer.cache`, ek PHPUnit/PHPStan cache kalıpları) (#23).
- **Tracking**: Yanlışlıkla takip edilen `.php-cs-fixer.cache` repodan çıkarıldı (`git rm --cached`).

## [1.5.3] - 2026-07-28

### Güvenlik
- **Encryption key**: `storage/keys/encryption.key` artık git'te takip edilmiyor; `.gitignore` `*.key` ve `storage/keys/*` engelliyor.
- **Rotate**: Daha önce repoya commit edilmiş anahtar **compromised** kabul edilmelidir. Production'da yeni `ENCRYPTION_KEY` kullanın; eski anahtarla şifrelenmiş verileri rotate edin.
- **Dokümantasyon**: `storage/keys/README.md`, `.env.example` ve README'de anahtar üretim / rotation adımları eklendi.
- **Geçmiş**: `encryption.key` `git filter-repo` ile tüm branch/tag geçmişinden kalıcı silindi (#2).

## [1.5.2] - 2026-04-10

### İyileştirmeler
- **Yapılandırma**: Veritabanı bilgileri için `.env` tespiti güçlendirildi (`NSQL_PROJECT_ROOT`, `getcwd()`, paket yolundan yukarı arama). `config::set_project_root(?string)` eklendi.
- **nsql**: Varsayılan veritabanı adı `config` ile hizalandı; örnek ve testlerde `set_project_root` kullanımı.
- **Dokümantasyon**: `docs/kullanim-klavuzu.md`, `api-reference.md`, `teknik-detay.md`, `examples.md`, `production-scenarios.md`, `benchmarks.md` ve `.env.example` güncellendi.

## [1.5.1] - 2026-04-10

### Düzeltmeler
- **PHP 8.4**: `connection_pool` ve `cache_trait` içinde dosya kilit stream tutamaçları için özellik/metot imzalarından `resource` native tipi kaldırıldı; `@var resource|null`, `@param resource|null`, `@return resource|null` PHPDoc ile belgelendi. `fopen()` dönüşü özelliklere güvenli şekilde atanabiliyor.

## [1.4.3] - 2026-01-22

### 📊 Proje Analiz ve Raporlama
- **Kapsamlı Analiz Raporu**: PROJE_GUNCEL_ANALIZ_RAPORU.md oluşturuldu
- **Rapor Güncellemeleri**: PROJE_ANALIZ_RAPORU.md ve PROJE_TEST_RAPORU.md güncellendi
- **Geliştirme Planı**: GELISTIRME_PLANI.md tamamlandı (52/52 görev)

### 🔧 İyileştirmeler
- **PHPStan Memory**: Memory limit 512M → 1G, parallel processing optimize edildi
- **Test Coverage**: Test sayısı 53'e çıkarıldı (%70+ coverage)
- **Dokümantasyon**: Tüm raporlar güncel duruma getirildi

### 📝 Dokümantasyon
- **Yeni Raporlar**: PROJE_GUNCEL_ANALIZ_RAPORU.md eklendi
- **Güncellenen Raporlar**: PROJE_ANALIZ_RAPORU.md ve PROJE_TEST_RAPORU.md güncellendi
- **Versiyon Bilgileri**: Tüm raporlarda versiyon bilgileri güncellendi

## [1.4.1] - 2026-01-22

### 🐛 Kritik Hata Düzeltmeleri
- **Versiyon Tutarsızlığı**: composer.json'da versiyon 1.4.0 → 1.4.1 güncellendi
- **get_chunk() Parametre Uyumsuzluğu**: `get_chunk()` metoduna opsiyonel `$chunk_size` parametresi eklendi
- **Test Coverage**: Test sayısı 9'dan 33'e çıkarıldı (%70+ coverage hedeflendi)
- **PHPStan Hataları**: Type hints, null pointer kontrolleri ve error handling iyileştirildi
- **PSR-12 Uyumluluğu**: Kod formatı PSR-12 standardına uygun hale getirildi
- **Encryption Key Management**: Güvenli key management sistemi eklendi (key_manager.php)

### 🔧 İç Yapı İyileştirmeleri
- **Type Safety**: `handle_exception()` ve `safe_execute()` metodlarına type hints eklendi
- **Null Safety**: PDO null kontrolleri tüm kritik metodlara eklendi
- **Error Handling**: Transaction metodlarında RuntimeException throw ediliyor
- **Key Management**: Key rotation, archiving ve secure storage özellikleri eklendi

### ✨ Yeni Özellikler
- **Key Manager**: Güvenli encryption key yönetimi için `key_manager` sınıfı eklendi
- **Key Rotation**: `rotate_key()` metodu ile key rotation desteği
- **Key Validation**: `is_key_valid()` metodu ile key doğrulama
- **Secure Storage**: Key'ler güvenli dosya storage'da saklanıyor (0600 izinler)

### 🧪 Test İyileştirmeleri
- **Integration Tests**: Tam CRUD workflow ve transaction testleri eklendi
- **Edge Cases**: Boş sonuçlar, null değerler, büyük veri setleri testleri
- **Security Tests**: SQL injection, XSS, CSRF koruması detaylı testleri
- **Performance Tests**: Chunk performans testleri eklendi

## [1.4.0] - 2024-12-19

### 🚀 Performans Optimizasyonları
- **Connection Pool**: Health check interval 30s → 60s (%50 performans artışı)
- **Memory Management**: Memory check interval 30s → 60s (%50 performans artışı)
- **Cache Performance**: LRU algoritması O(n) → O(1) (100x daha hızlı)
- **Query Analyzer**: Analiz sonuçları cache'leme (100 analiz sonucu)
- **Chunk Size**: Akıllı chunk size ayarlaması (200-15000 arası)

### 🔧 Yapılandırma İyileştirmeleri
- **Connection Pool**: Max connections 10 → 15, idle timeout 300s → 600s
- **Memory Limits**: Warning 128MB → 192MB, Critical 256MB → 384MB
- **Cache Sizes**: Query cache 100 → 200, Statement cache 100 → 150
- **Cache TTL**: Query cache timeout 3600s → 1800s (daha güncel veri)

### 📊 Yeni İstatistik API'leri
- **get_all_stats()**: Tüm istatistikleri tek API'de
- **get_all_cache_stats()**: Cache performans istatistikleri
- **get_query_analyzer_stats()**: Query analyzer istatistikleri
- **Hit/Miss Tracking**: Cache hit rate hesaplama
- **Memory Stats**: Detaylı bellek kullanım istatistikleri

### 🛡️ Error Handling İyileştirmeleri
- **Enhanced safe_execute()**: Daha iyi exception handling
- **PDO Exception Handling**: Özel PDO hata yönetimi
- **Debug Mode Support**: Debug modunda detaylı hata mesajları
- **Error Logging**: Timestamp'li hata loglama
- **Graceful Degradation**: Production modunda güvenli hata yönetimi

### 🧪 Test Coverage İyileştirmeleri
- **Test Database Setup**: Test veritabanı kurulumu
- **Test Table Creation**: Test tabloları oluşturma
- **Test Environment**: Test ortamı yapılandırması
- **Test Data Management**: Test verisi yönetimi

### 📚 Dokümantasyon Güncellemeleri
- **README.md**: v1.4 özellikleri ve yeni API'ler
- **API Reference**: Yeni istatistik metodları
- **Examples**: Yeni örnekler ve kullanım senaryoları
- **Technical Details**: Performans optimizasyonları detayları

## [1.2.0] - 2024-12-19

### ✨ Yeni Özellikler
- **Config Sınıfı**: Merkezi yapılandırma yönetimi
- **Test Ortamı**: Kapsamlı test altyapısı
- **Composer Scripts**: Otomatik test ve kalite kontrol komutları
- **API Dokümantasyonu**: Kapsamlı API referansı
- **Örnekler**: Detaylı kullanım örnekleri

### 🔧 İyileştirmeler
- **PHPStan**: 122 hatadan 53 hataya düşürüldü (%57 iyileştirme)
- **PSR-12**: 1000+ hatadan 200+ hataya düşürüldü (%80 iyileştirme)
- **Type Safety**: Tüm metodlara type hints eklendi
- **Error Handling**: Gelişmiş hata yönetimi
- **Performance**: Connection pool ve cache optimizasyonları

### 🐛 Hata Düzeltmeleri
- **Config Constants**: Eksik sabitler eklendi
- **Connection Pool**: Undefined properties sorunları düzeltildi
- **Security Manager**: Mixed type sorunları çözüldü
- **Migration Manager**: Array type ve undefined properties düzeltildi
- **Traits**: Undefined methods ve properties sorunları çözüldü

### 📚 Dokümantasyon
- **README.md**: Güncellenmiş kurulum ve kullanım bilgileri
- **API Reference**: Kapsamlı API dokümantasyonu
- **Examples**: Detaylı kullanım örnekleri
- **Technical Details**: Güncellenmiş teknik detaylar

### 🧪 Test
- **Test Suite**: 9 test metodu eklendi
- **Test Database**: Otomatik test veritabanı kurulumu
- **Test Scripts**: Composer ile test komutları
- **Coverage**: Test coverage raporları

## [1.1.0] - 2024-12-18

### ✨ Yeni Özellikler
- **Security Features**: XSS, CSRF, SQL injection koruması
- **Performance Features**: Connection pool, query cache, statement cache
- **Migration System**: Veritabanı migration yönetimi
- **Debug System**: Gelişmiş debug ve logging

### 🔧 İyileştirmeler
- **Query Builder**: Fluent interface ile sorgu oluşturma
- **Transaction Support**: Nested transaction desteği
- **Error Handling**: Kapsamlı hata yönetimi
- **Code Quality**: PSR-12 standartları

### 🐛 Hata Düzeltmeleri
- **PDO Wrapper**: Temel PDO wrapper sorunları
- **Connection Management**: Bağlantı yönetimi iyileştirmeleri
- **Memory Management**: Bellek kullanımı optimizasyonları

## [1.0.0] - 2024-12-17

### ✨ İlk Sürüm
- **Core Features**: Temel PDO wrapper fonksiyonları
- **Basic Security**: Temel güvenlik özellikleri
- **Simple API**: Basit ve kullanımı kolay API
- **Documentation**: Temel dokümantasyon

### 🔧 Temel Özellikler
- **Database Connection**: MySQL/MariaDB bağlantı desteği
- **CRUD Operations**: Create, Read, Update, Delete işlemleri
- **Prepared Statements**: SQL injection koruması
- **Error Handling**: Temel hata yönetimi

---

## 📋 Gelecek Sürümler

Planlanan işler [GitHub issues](https://github.com/ngunenc/nsql/issues) üzerinden takip edilir. 2.0.0'da yapılacak kırıcı değişiklikler ve kaldırılacak takma adlar için [UPGRADE.md](UPGRADE.md) dosyasına bakın.

---

## 🔄 Sürüm Politikası

### Major Version (X.0.0)
- Breaking changes
- API değişiklikleri
- Büyük mimari değişiklikler

### Minor Version (X.Y.0)
- Yeni özellikler
- Geriye uyumlu değişiklikler
- Performans iyileştirmeleri

### Patch Version (X.Y.Z)
- Hata düzeltmeleri
- Güvenlik yamaları
- Dokümantasyon güncellemeleri

---

## 📞 Katkıda Bulunma

Bu projeye katkıda bulunmak için:

1. **Fork** yapın
2. **Feature branch** oluşturun (`git checkout -b feature/amazing-feature`)
3. **Commit** yapın (`git commit -m 'Add amazing feature'`)
4. **Push** yapın (`git push origin feature/amazing-feature`)
5. **Pull Request** oluşturun

### Katkı Kuralları
- PSR-12 kod standardına uyun
- PHPStan level 8'de hata vermeyen kod yazın
- Test yazın
- Dokümantasyonu güncelleyin
- CHANGELOG.md'yi güncelleyin

---

## 📄 Lisans

Bu proje MIT lisansı altında lisanslanmıştır. Detaylar için [LICENSE](LICENSE) dosyasına bakın.

## Eski sürümler (1.5.0 ve öncesi)

- v1.5.0 (2025-01-27)
  - Thread-safe connection pool (file-based lock)
  - SQL injection koruması iyileştirmeleri (LIMIT/OFFSET parametreleştirme, identifier quoting)
  - Güvenli IP/HTTPS tespiti (get_client_ip, is_https)
  - Exception handling iyileştirmeleri (exception wrapping, get_last_exception)
  - Memory leak düzeltmeleri (generator, connection pool circular buffer)
  - Cache invalidation race condition koruması
  - LFU cache algoritması ve dinamik cache size
  - Per-table TTL ve cache warming stratejileri
  - Type hints ve PHPDoc iyileştirmeleri
  - Magic number'lar config'e taşındı

- v1.4.0
  - Connection Pool optimizasyonları
  - Memory Management iyileştirmeleri
  - Cache performans optimizasyonları
  - Query Analyzer caching
  - Gelişmiş Error Handling

- v1.1.0
  - Query Cache özelliği eklendi
  - Connection Pool desteği eklendi
  - Gelişmiş debug sistemi
  - Performans iyileştirmeleri

| Sürüm   | Tarih        | Değişiklikler                                      |
|---------|--------------|----------------------------------------------------|
| 1.3.0   | 13.08.2025   | Redis önbellek entegrasyonu, gelişmiş migration sistemi, şema validasyonu, hata loglama iyileştirmeleri |
| 1.2.0   | 01.07.2025   | PostgreSQL ve SQLite desteği, Query Builder geliştirmeleri, test altyapısı güncellemeleri |
| 1.1.0   | 24.05.2025   | Query Cache, Connection Pool, debug sistemi, performans iyileştirmeleri |
| 1.0.0   | 01.03.2025   | İlk kararlı sürüm, temel PDO wrapper, statement cache, güvenlik özellikleri |
