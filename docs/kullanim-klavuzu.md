# 📘 nsql Kütüphanesi Kullanım Klavuzu

## 📑 İçindekiler

- [Kurulum](#-kurulum)
- [Temel Kullanım](#-temel-kullanım)  
- [Gelişmiş Özellikler](#-gelişmiş-özellikler)
- [Güvenlik](#-güvenlik)
- [Performans Optimizasyonu](#-performans-optimizasyonu)
- [Hata Yönetimi](#-hata-yönetimi)
- [İyi Uygulamalar](#-iyi-uygulamalar)
- [ezSQL'den Geçiş](#-ezsqlden-geçiş)

## 📥 Kurulum

### Sistem Gereksinimleri
- PHP 8.2 veya üstü
- PDO PHP Eklentisi (+ kullandığınız sürücü: `pdo_mysql`, `pdo_pgsql` veya `pdo_sqlite`)
- JSON PHP Eklentisi 
- OpenSSL PHP Eklentisi (şifreleme için)
- mbstring PHP Eklentisi

`ext-pdo` ve `ext-mbstring` `composer.json` içinde zorunlu bağımlılıktır; eksikse Composer kurulumu durdurur.

4.0'dan beri `ext-openssl` yalnızca `ngunenc/nsql-security` paketinin gereksinimidir; şifreleme, oturum/CSRF, rate limit ve audit sınıfları da o pakettedir (`composer require ngunenc/nsql-security`).
- MySQL 5.7.8+ veya MariaDB 10.2+

### Composer ile Kurulum

```bash
composer require ngunenc/nsql --prefer-dist
```

> Source/VCS kurulumunda `vendor/ngunenc/nsql has uncommitted changes` hatası alırsanız: `git checkout -- .` ile vendor paketini temizleyip `composer update ngunenc/nsql --prefer-dist` çalıştırın (ayrıntı: README).

### Yapılandırma

1. Proje kökünde `.env` oluşturun (`.env.example` dosyasından kopyalayın). Anahtarlar **büyük harf** olmalıdır; `Config::get('db_host')` gibi çağrılar içeride `DB_HOST` ile eşleşir.

2. **Kütüphane `vendor` ile kuruluysa** `.env` genelde uygulama kökündedir. nsql şu sırayla kök dizini arar:
   - Ortam değişkeni `NSQL_PROJECT_ROOT`
   - Yukarı doğru `.env` veya `composer.json`+`vendor/autoload.php` (Composer paket dizini atlanır)
   - Son çare: paket kökü — vendor altındaysa otomatik olarak uygulama köküne yükseltilir (v1.5.10+)

   `.env` söz dizimi (v2.4.0+): `export ANAHTAR=değer` desteklenir; tırnaksız değerde boşluktan sonra gelen `#` satır sonu yorumudur (`DB_HOST=localhost # yerel` → `localhost`). Değerinde ` #` geçen parolaları tırnak içinde yazın (`DB_PASS="a #b"`); boşluksuz `#` (`ab#cd`) değerin parçasıdır.

   Öncelik: `.env` > ortam değişkeni > varsayılan. Docker / Kubernetes / CI'da ortam değişkeninin `.env`'yi ezmesi için **ortam değişkeni olarak** `ENV_OVERRIDES_DOTENV=true` verin (`.env` içinde tanımlanamaz). Varsayılan bilerek `false`: sistemde kalmış bir `DB_*` değişkeni uygulamayı başka veritabanına bağlamasın. `ENV_OVERRIDES_DOTENV` hiç verilmemişse iki kaynakta farklı olan `DB_*` anahtarları loglanır; `true` ya da `false` vermek uyarıyı kapatır.

   > **Güvenlik notu:** varsayılan öncelikte dağıtım ortamının verdiği değişkenler (`DB_PASS`, `ENV` ...) sunucuda kalmış bir `.env` dosyası tarafından sessizce ezilir. Production'da `.env` dosyasını dağıtmayın ya da `ENV_OVERRIDES_DOTENV=true` kullanın.

   **Production kimlik bilgisi denetimi:** ortam açıkça production ilan edildiyse (`ENV=production` / `prod`; `ENV` verilmemişse `APP_ENV=production`) ve veritabanı kullanıcısı boşsa ya da `root` + boş parola ise `Nsql` bağlanmadan önce `ConnectionException` (kod `ErrorCodes::CONFIGURATION_ERROR`) fırlatır. Bunlar `DB_USER` / `DB_PASS` ayarlanmadığında düşülen varsayılanlardır. SQLite ve parolasız ama adlandırılmış kullanıcı (PostgreSQL peer/trust) etkilenmez; `ENV` hiç verilmemiş kurulumlar da etkilenmez. Bilinçli kullanım için `DB_ALLOW_INSECURE_CREDENTIALS=true`.

3. Önerilen: giriş dosyanızda (ör. `public/index.php`) autoload sonrası:

```php
\nsql\database\Config::set_project_root(__DIR__); // veya proje kökü
```

Örnek `.env` içeriği:

```ini
# İsteğe bağlı: .env'in bulunduğu uygulama kökü
# NSQL_PROJECT_ROOT=C:\path\to\app

DB_HOST=localhost
DB_PORT=3306
DB_NAME=veritabani_adi
DB_USER=kullanici_adi
DB_PASS=sifre
DB_CHARSET=utf8mb4
DB_DRIVER=mysql

QUERY_CACHE_ENABLED=true
QUERY_CACHE_TIMEOUT=300
QUERY_CACHE_SIZE_LIMIT=1000
STATEMENT_CACHE_LIMIT=100

DB_MIN_CONNECTIONS=5
DB_MAX_CONNECTIONS=20

DEBUG_MODE=false
LOG_FILE=error_log.txt
```

`new Nsql()` çağrıldığında host, veritabanı adı, kullanıcı ve şifre `.env` / ortam değişkeninden okunur. Yerleşik varsayılan yoktur: eksikse `ConnectionException` eksik anahtarları listeler.

## 🚀 Temel Kullanım

### Veritabanı Bağlantısı

```php
use nsql\database\Nsql;
use nsql\database\Config;

Config::set_project_root(__DIR__); // önerilir (özellikle vendor kurulumunda)

// .env dosyasından yapılandırma ile
$db = new Nsql();

// veya özel parametrelerle 
$db = new Nsql(
    host: 'localhost',
    db: 'veritabani_adi', 
    user: 'kullanici',
    pass: 'sifre',
    charset: 'utf8mb4',
    debug: true
);
```

### Veri Sorgulama

```php
// Tek satır getirme
$kullanici = $db->get_row(
    "SELECT * FROM kullanicilar WHERE id = :id",
    ['id' => 1]
);

// Çoklu satır getirme 
$kullanicilar = $db->get_results("SELECT * FROM kullanicilar");

// Generator ile büyük veri setleri
foreach ($db->get_yield("SELECT * FROM buyuk_tablo") as $row) {
    // Hafıza dostu işlemler...
}

// Tek değer (ilk satırın ilk sütunu; satır yoksa veya değer NULL ise null)
$adet = $db->get_var("SELECT COUNT(*) FROM kullanicilar WHERE aktif = ?", [1]);

// Tek sütun (0 tabanlı indeks; sınır dışı indeks InvalidArgumentException fırlatır)
$emailler = $db->get_col("SELECT ad, email FROM kullanicilar", [], 1);

// Çıktı biçimi: Nsql::OBJECT (varsayılan), Nsql::ARRAY_A, Nsql::ARRAY_N
$satir  = $db->get_row("SELECT * FROM kullanicilar WHERE id = :id", ['id' => 1], Nsql::ARRAY_A);
$satirlar = $db->get_results("SELECT id, ad FROM kullanicilar", [], Nsql::ARRAY_N);
```

### Veri Manipülasyonu

```php
// Ekleme
$id = $db->insert(
    "INSERT INTO kullanicilar (ad, email) VALUES (:ad, :email)",
    [
        'ad' => 'Ahmet',
        'email' => 'ahmet@ornek.com'  
    ]
);

// id gerekiyorsa (3.5+): insert_get_id() false döndürmez, hatada exception fırlatır
$id = $db->insert_get_id('INSERT INTO kullanicilar (ad) VALUES (?)', ['Ayşe']);

// Güncelleme
$db->update(
    "UPDATE kullanicilar SET ad = :ad WHERE id = :id",
    [
        'ad' => 'Mehmet',
        'id' => 1
    ]
);

// Silme
$db->delete(
    "DELETE FROM kullanicilar WHERE id = :id", 
    ['id' => 1]
);

// Etkilenen satır sayısı (son yazma sorgusu için)
$db->delete("DELETE FROM kullanicilar WHERE aktif = :a", ['a' => 0]);
echo $db->rows_affected();
```

> **Not:** `rows_affected()` insert, update, delete, statement, batch işlemleri, yazma yapan `query()` ve QueryBuilder `insert_many`/`upsert` için toplam değeri verir. MySQL'de değeri değişmeyen satırlar sayılmaz. Başarısız yazmada `0` döner; SELECT bu değeri değiştirmez.

### Transaction İşlemleri

```php
try {
    $db->begin();

    // İşlemler...
    $db->insert(...);
    $db->update(...);

    $db->commit();
} catch (Exception $e) {
    $db->rollback();
    // Hata yönetimi
}
```

## 🔄 Gelişmiş Özellikler

### Query Cache Kullanımı

Query Cache, sık kullanılan sorguları önbellekte tutarak performansı artırır:

```php
// Cache otomatik olarak çalışır (.env'de QUERY_CACHE_ENABLED=true ise)
$sonuc1 = $db->get_results("SELECT * FROM urunler WHERE kategori = 'elektronik'");
// İkinci çağrıda cache'den gelir
$sonuc2 = $db->get_results("SELECT * FROM urunler WHERE kategori = 'elektronik'");

// Cache'i manuel temizleme
// Cache istatistiklerini görüntüle
$cache_stats = $db->get_all_cache_stats();
```

> **Uyarı (`QUERY_CACHE_DRIVER=memory`, varsayılan):** önbellek her `Nsql` örneğinin kendi belleğinde tutulur. Bir örneğin (ya da başka bir PHP-FPM işçisinin / sunucunun) yaptığı yazma, diğer örneklerin önbelleğini temizlemez; onlar `QUERY_CACHE_TIMEOUT` dolana kadar eski sonucu döndürebilir. Birden çok süreç ya da sunucu aynı veritabanına yazıyorsa paylaşılan store kullanın: `QUERY_CACHE_DRIVER=redis` (önerilen) veya `memcached`, ya da `set_query_cache_store()` ile PSR-16 store. Paylaşılan store'da tablo sürüm token'ları tüm süreçlerde geçersiz kılmayı sağlar.
>
> Tabloları çıkarılamayan sorguların (tanınmayan `FROM` / `JOIN` yapısı) sonucu önbelleğe alınmaz. `WITH ... DELETE/UPDATE/INSERT` yazma sayılır ve ilgili önbelleği temizler.

### Connection Pool İstatistikleri

```php
// Bağlantı havuzu durumunu kontrol et
$stats = $db->get_pool_stats();
print_r($stats);
/* 
Array
(
    [active_connections] => 3
    [idle_connections] => 2
    [total_connections] => 5
)
*/
```

### Migration Yönetimi

```php
// Migration dosyası oluşturma
$manager = new MigrationManager($db);
$manager->create("create_users_table");

// Migration'ları çalıştırma
$manager->migrate();

// Son migration'ı geri alma
$manager->rollback();
```

### Şema Doğrulama (v2.1.0+)

Migration sonrası canlı tabloların beklenen yapıyla uyumunu kontrol etmek için `database/schema.php` (veya `SCHEMA_PATH`) dosyası oluşturun:

```php
<?php
use nsql\database\schema\Schema;
use nsql\database\schema\TableDefinition;

return function (Schema $schema) {
    $schema->table('users', function (TableDefinition $t) {
        $t->integer('id');
        $t->string('email', 100);
        $t->string('status', 20)->default('draft');
        $t->datetime('created_at')->nullable();
    });
};
```

```bash
vendor/bin/nsql migrate && vendor/bin/nsql schema:check
```

Fark varsa komut `[HATA]` satırlarını yazar ve 1 ile çıkar; CI'da migration adımının arkasına eklenebilir. Ayrıntılar ve sürücü kapsamı: [API referansı](api-reference.md#-şema-doğrulama-v210).

## 🧩 ORM, Şema ve İzleme (3.1+)

### Çoktan çoğa ve iç içe yükleme

```php
class User extends Model
{
    // pivot: role_user(user_id, role_id)
    public function roles(): array { return $this->belongs_to_many(Role::class); }
}

$users = User::get(null, $db, with: ['roles']);
$user->attach_related('roles', [1, 2]);
$user->sync_related('roles', [2]);

$posts = Post::get(null, $db, with: ['author.profile']); // seviye başına 1 sorgu
```

### Sayfalama

```php
$page = Post::paginate(20, 1, db: $db);              // toplam sayfa bilgisiyle
$first = Post::cursor_paginate(20, db: $db);         // büyük tablolar için
$next = Post::cursor_paginate(20, $first['next_cursor'], db: $db);
```

`next_cursor` ileri, `prev_cursor` geri gider (3.5+); sıralama kolonunda NULL olmamalıdır.

### Şema oluşturucu

```php
$this->schema()->create('tags', function (TableBlueprint $t) {
    $t->id();
    $t->string('name', 50);
    $t->unique('name');
});
```

Var olan tabloya yabancı anahtar eklenir ve silinir (3.5+); yetim satır varsa ekleme reddedilir:

```php
$this->schema()->table('posts', fn (TableBlueprint $t) => $t->foreign('author_id', 'users', on_delete: 'cascade'));
$this->schema()->table('posts', fn (TableBlueprint $t) => $t->drop_foreign('author_id'));
```

SQLite'ta `change()`, `foreign()` ve `drop_foreign()` tabloyu yeniden kurar; sınırları için [API referansı](api-reference.md) "Şema oluşturucu" bölümüne bakın.

### OpenTelemetry

```bash
composer require open-telemetry/api:^1.1
```

```php
$db->on_query(new \nsql\database\monitoring\OpenTelemetryListener($tracer));
```

Parametreler gönderilmez, sorgu metnindeki değerler maskelenir.

## 🛡️ Güvenlik

### Prepared Statements 

nsql, otomatik olarak prepared statements kullanır:

```php
// Güvenli parametre bağlama
$kullanicilar = $db->get_results(
    "SELECT * FROM kullanicilar WHERE rol = :rol",
    ['rol' => 'admin']
);
```

### Güvenli Oturum Yönetimi

```php
use nsql\security\Session;

// Güvenli oturum başlatma
Session::start();

// Oturum ID'sini yenileme
$sm = Session::manager();
$sm->regenerate_id();
```

> **Eşzamanlı istekler ve ID yenileme:** `regenerate_id()` (ve `regenerate_interval` ile otomatik yenileme) eski oturumu siler. Aynı anda gönderilen AJAX isteklerinden biri ID'yi yenilerken diğeri eski ID ile gelirse o istek oturumsuz kalır ve kullanıcı oturumu kapanmış görünebilir (PHP'nin bilinen davranışı).
>
> - ID'yi yalnızca yetki değiştiğinde yenileyin (giriş, çıkış, rol değişikliği); yoğun AJAX kullanan uygulamalarda `new SessionManager(['regenerate_interval' => 0])` ile periyodik yenilemeyi kapatın.
> - Periyodik yenileme gerekiyorsa aralığı uzun tutun (ör. 900+ sn) ve istemcide oturum hatasında isteği bir kez tekrarlayın.
> - `session.use_strict_mode=1` önerilir; nsql oturum fixation'a karşı geçersiz oturumda ID'yi zaten yeniler.

### Input Filtreleme

```php
use nsql\database\sql\SensitiveDataFilter;

$filter = new SensitiveDataFilter();
$temiz_veri = $filter->clean($_POST['user_input']);
```

## 🚄 Performans Optimizasyonu

### Büyük Veri Setleri

Büyük veri setleri için generator kullanımı:

```php 
// Memory dostu veri çekme
foreach ($db->get_yield("SELECT * FROM buyuk_tablo") as $row) {
    // Her satır tek tek işlenir
    processRow($row);
}
```

### Statement Cache

```php
// Statement cache otomatik çalışır
for ($i = 0; $i < 1000; $i++) {
    // Aynı sorgu yapısı cache'den kullanılır
    $db->get_row("SELECT * FROM tablo WHERE id = :id", ['id' => $i]);
}
```

### Büyük veride hangi yöntem?

| İhtiyaç | Yöntem | Dikkat |
|---|---|---|
| Sonuç belleğe sığıyor | `get_results()` | Tüm satırlar aynı anda bellekte |
| Satır satır okuma, döngüde aynı bağlantıda sorgu yok (rapor, dışa aktarma) | `get_yield()` | Tek sorgu, sabit bellek. MySQL'de akış bitmeden aynı örnekte başka sorgu çalıştırılamaz |
| Satır satır okuma, döngüde yazma/okuma var, tabloda benzersiz anahtar yok | `get_yield($sql, $params, unbuffered: false)` | LIMIT/OFFSET sayfaları; sorguda `LIMIT` olmamalı, `ORDER BY` verin |
| Parça parça (dizi olarak) işleme, tabloda benzersiz anahtar var | `chunk_by_id()` | Önerilen yol: OFFSET yok, döngüde yazma güvenli. Anahtar benzersiz ve NULL olmayan olmalı |
| Parça parça işleme, benzersiz anahtar yok | `get_chunk()` | LIMIT/OFFSET: büyük tabloda yavaşlar; döngüde satır silmek/eklemek satır atlatabilir |

Sayfalı yöntemler (`get_chunk()`, `unbuffered: false`) `MAX_RESULT_SET_SIZE` sınırına tabidir.

## ⚠️ Hata Yönetimi


### Debug Modu

```php
// Debug modunu aktif et
$db = new Nsql(debug: true);

// Sorgu çalıştır
$db->get_results("SELECT * FROM tablo");

// Debug bilgilerini görüntüle
$db->debug();
```


### Güvenli Hata Yönetimi

```php
// Güvenli sorgu çalıştırma
$result = $db->safe_execute(function() use ($db) {
    return $db->get_row("SELECT * FROM users WHERE id = :id", ['id' => 1]);
}, "Kullanıcı bilgileri alınırken hata oluştu");
```

## 💡 İyi Uygulamalar

1. **Bağlantı Yönetimi**
    - Connection Pool kullanın (`get_pool_stats()` ile izleyin)
    - Uzun süreli bağlantılar için timeout ayarlayın
    - Bağlantı sayılarını monitör edin

2. **Performans**
    - Büyük veriler için `get_yield()` veya `get_chunk()` kullanın
    - Query Cache'i etkin kullanın
    - Statement Cache'den faydalanın

3. **Güvenlik**
    - Her zaman prepared statements kullanın
    - Hassas verileri filtreleyin (`sensitive_data_filter`)
    - Güvenli oturum yönetimini kullanın (`Session::start()`, `Session::end()`)
    - Rate limiting uygulayın

4. **Bellek Yönetimi**
    - Gereksiz result set'leri temizleyin
    - Büyük sorgularda chunk processing kullanın
    - Memory limitlerini monitör edin (`get_memory_stats()`)

5. **Hata Yönetimi**
    - try-catch bloklarını kullanın
    - Detaylı log tutun
    - Debug modunu geliştirme ortamında kullanın

### Dikkat edilecek davranışlar (2.7.0 sonrası)

- **ORM `save()` dönüşü:** UPDATE hiçbir satırı etkilemediyse ve satır veritabanında yoksa `save()` `false` döner; INSERT'e düşülmez. Dönüş değerini kontrol edin. Elle atanmış anahtarlı (UUID, doğal anahtar) yeni kayıt eklemek için `ORM_TRACK_EXISTS=true` ya da modelde `protected ?bool $track_exists = true;` kullanın. Ayrıntı: [API Referansı](api-reference.md).
- **Production kimlik bilgisi denetimi:** bkz. [Yapılandırma](#yapılandırma).
- **`chunk()` / `chunk_by_id()`:** keyset kolonu NULL olmayan ve benzersiz olmalıdır; NULL anahtarla devam edilmesi gerekirse `InvalidArgumentException` fırlatılır.
- **QueryBuilder `join()`:** yalnızca karşılaştırma operatörleri (`=`, `<>`, `!=`, `<`, `>`, `<=`, `>=`); başka koşul için closure biçimini kullanın.

## 📦 Sürüm Bilgisi ve Yol Haritası

Yayınlanan özellikler için [CHANGELOG.md](../CHANGELOG.md), sürüm geçişleri için [UPGRADE.md](../UPGRADE.md) esas alınır. Planlanan işler [GitHub issues](https://github.com/ngunenc/nsql/issues) üzerinden takip edilir.

Önceki sürümlerde "planlanan" olarak listelenen bazı özellikler artık mevcuttur:

```php
// Okuma/yazma ayrımı (v1.11.0): .env -> READ_WRITE_SPLIT=true, DB_READ_HOST=replica1,replica2
$db = new Nsql();
$db->set_read_replica(['host' => 'replica1.example.com']);

// İsimlendirilmiş bağlantılar (v1.11.0)
$reporting = Nsql::connection('reporting');

// Redis / Memcached query cache (v1.10.1): .env -> QUERY_CACHE_DRIVER=redis
$cache_stats = $db->get_all_cache_stats();
```

## 🔁 ezSQL'den Geçiş

nsql v2.7.0+ ezSQL'in yaygın okuma/yazma yardımcılarını sunar. Fark: tüm sorgular hazırlanmış ifadedir; değerler sorguya gömülmez, `:ad` veya `?` parametresiyle verilir ve okuma/yazma yardımcılarında parametre dizisi ikinci argümandır.

| ezSQL | nsql |
|-------|------|
| `$db->get_var($q)` | `$db->get_var($q, $params)` |
| `$db->get_col($q, $x)` | `$db->get_col($q, $params, $x)` |
| `$db->get_row($q, OBJECT\|ARRAY_A\|ARRAY_N)` | `$db->get_row($q, $params, Nsql::OBJECT\|Nsql::ARRAY_A\|Nsql::ARRAY_N)` |
| `$db->get_results($q, $output)` | `$db->get_results($q, $params, $output)` |
| `$db->rows_affected` | `$db->rows_affected()` |
| `$db->query($q)` (yazma) | Parametreli yazma için `insert`/`update`/`delete`/`statement`; `query($q)` parametresiz çalışır |

Karşılığı bilerek eklenmeyenler:

| ezSQL | nsql'de yapılacak |
|-------|-------------------|
| `escape()` | Gerekmez; parametre kullanın (`:ad`, `?`) |
| `num_rows` | `count($db->get_results(...))` veya `get_var("SELECT COUNT(*) ...")` |
| `last_query` | Debug modu (`debug()`) |
| `get_col_info`, `sysdate` | Karşılığı yok; SQL'in kendi işlevlerini kullanın |

```php
// ezSQL (değer sorguya gömülür; SQL injection riski)
$ad = $db->get_var("SELECT ad FROM kullanicilar WHERE id = " . $db->escape($id));

// nsql
$ad = $db->get_var("SELECT ad FROM kullanicilar WHERE id = :id", ['id' => $id]);
```

## 🤝 Destek ve Katkı

- GitHub Issues: [https://github.com/ngunenc/nsql/issues](https://github.com/ngunenc/nsql/issues)
- Katkıda bulunmak için [CONTRIBUTING.md](../CONTRIBUTING.md) dosyasını inceleyin.

## 📜 Lisans

Bu proje MIT lisansı altında lisanslanmıştır. Detaylar için [LICENSE](../LICENSE) dosyasına bakınız.
