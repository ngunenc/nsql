# 📚 nsql - Modern PHP PDO Veritabanı Kütüphanesi v3.5.0

**nsql**, PHP 8.2+ için tasarlanmış, modern, güvenli ve yüksek performanslı bir veritabanı kütüphanesidir. PDO tabanlı bu kütüphane, gelişmiş özellikler ve optimizasyonlarla güçlendirilmiştir.

## 🌟 Özellikler

### Core Özellikler
- PDO tabanlı veritabanı soyutlama
- Akıcı (fluent) sorgu arayüzü
- Otomatik bağlantı yönetimi 
- Transaction desteği
- İsimlendirilmiş çoklu bağlantı (`Nsql::connection('reporting')`) ve okuma/yazma ayrımı (replica)
- Migration sistemi ve şema oluşturucu (`create` / `table`, tam ALTER, yabancı anahtar ekleme ve silme)
- ORM: ilişkiler (`belongs_to_many` dahil), iç içe eager loading, sayfalama

### Güvenlik
- SQL injection koruması (PDO prepared statements, identifier quoting)
- XSS ve CSRF koruma mekanizmaları
- Güvenli oturum yönetimi
- Rate limiting ve DDoS koruması 
- Hassas veri filtreleme
- Süreç içi, DSN başına connection pool
- Güvenli IP/HTTPS tespiti (proxy/load balancer desteği)

### Performans
- Statement cache, DSN başına süreç içi connection pool
- İsteğe bağlı query cache (süreç içi, Redis veya Memcached)
- Sabit bellekle büyük veri okuma: `get_yield()`, `chunk_by_id()`
- İmleçli sayfalama: `cursor_paginate()` (ileri ve geri; OFFSET ve COUNT yok)

### Geliştirici Araçları
- `vendor/bin/nsql`: migration, seed, şema kontrolü, anahtar üretimi, cache temizleme
- Debug çıktısı, sorgu olayları, PSR-3 loglama, OpenTelemetry span'leri
- PHPUnit, PHPStan level 8, PSR-12

## 📋 Kurulum

### Sistem Gereksinimleri
- **PHP**: 8.2 veya üstü (v2.6.0+; güvenlik için aşağıdaki asgari yama sürümleri)
- **PDO**: PHP PDO eklentisi
- **MySQL**: 5.7.8+ veya MariaDB 10.2+
- **OpenSSL**: yalnızca şifreleme kullanan `ngunenc/nsql-security` paketi için
- **JSON**: Yapılandırma dosyaları için

> ⚠️ **PHP güvenlik güncellemesi (Ekim 2026):** PHP2Shell (CVE-2026-109618, CVE-2026-109619) PHP yorumlayıcısında kimlik doğrulamasız uzaktan kod çalıştırmaya izin verir ve kütüphane kodu bunu kapatamaz. En az **8.2.35, 8.3.36, 8.4.27 veya 8.5.12** kullanın ve güncellemeden sonra PHP-FPM / Apache süreçlerini **yeniden başlatın**. Yükleme ilerlemesi kullanılmıyorsa `session.upload_progress.enabled=0` önerilir (CVE-2026-115560 için de geçici önlem).
>
> **PHP 8.1** Aralık 2025'ten beri güvenlik yaması almıyor ve bu açıkların düzeltmesi yok; nsql v2.6.0 ile 8.1 desteği bırakıldı. 8.1'de kalmak zorundaysanız `^2.5.3` kullanın.
>
> Çalışan sürümü denetlemek için `HealthCheck::check()` çıktısındaki `checks.php` alanına veya `\nsql\database\support\PhpSecurityAdvisories::status()` metoduna bakın. Debian / Ubuntu / RHEL paketleri yamayı sürüm numarasını değiştirmeden geri taşıyabilir; bu durumda `outdated` sonucu yanlış alarmdır, dağıtımın güvenlik duyurusunu kontrol edin.

### Composer ile Kurulum

Resmi paket adı: **`ngunenc/nsql`** ([Packagist](https://packagist.org/packages/ngunenc/nsql)).

```bash
composer require ngunenc/nsql:^3.5.0 --prefer-dist
```

> **Öneri**: Her zaman `--prefer-dist` kullanın (zip kurulumu). Source/VCS kurulumunda `vendor/ngunenc/nsql` bir git kopyası olur; paket içine yazılan dosyalar Composer update’i bozar.

> 📖 **Kullanım ve .env**: [docs/kullanim-klavuzu.md](docs/kullanim-klavuzu.md) — vendor kurulumunda `Config::set_project_root(__DIR__)` veya `NSQL_PROJECT_ROOT` kullanın.

VCS kurulumu, sorun giderme ve tüm `.env` seçenekleri: [docs/kurulum.md](docs/kurulum.md).

## 🚀 Hızlı Başlangıç

`.env.example` dosyasını uygulama kökünüze `.env` olarak kopyalayıp bağlantı bilgilerini girin (yerleşik varsayılan yoktur; eksik ayar `ConnectionException` verir):

```env
DB_HOST=localhost
DB_NAME=veritabani
DB_USER=kullanici
DB_PASS=sifre
DEBUG_MODE=false
```

```php
require 'vendor/autoload.php';

use nsql\database\Config;
use nsql\database\Nsql;

Config::set_project_root(__DIR__);

$db = new Nsql();
$users = $db->get_results('SELECT * FROM users WHERE active = :active', ['active' => 1]);
```

## 📖 Kullanım

### Temel Bağlantı

```php
use nsql\database\Nsql;

// Basit bağlantı
$db = new Nsql();

// veya özel parametrelerle
$db = new Nsql(
    host: 'localhost',
    db: 'veritabanı',
    user: 'kullanici',
    pass: 'sifre',
    charset: 'utf8mb4',
    debug: true
);
```

### Veri Sorgulama

```php
// Tek satır getirme
$kullanici = $db->get_row("SELECT * FROM kullanicilar WHERE id = :id", ['id' => 1]);

// Çoklu satır getirme
$kullanicilar = $db->get_results("SELECT * FROM kullanicilar");

// Generator ile büyük veri setleri
foreach ($db->get_yield("SELECT * FROM buyuk_tablo") as $row) {
    // Hafıza dostu işlemler
}

// Kullanıcı girdisiyle arama (v2.5.0+): `%` ve `_` joker değil, düz karakter olarak aranır
$sonuc = $db->table('urunler')
    ->where_like('ad', $_GET['q'])                 // contains (varsayılan) | starts | ends | exact
    ->or_where_like('sku', $_GET['q'], 'starts')
    ->get();
```

`where('ad', 'LIKE', "%{$q}%")` kullanıcı `%` / `_` gönderdiğinde her satırla eşleşir veya pahalı taramaya yol açar; girdiyle arama için `where_like()` kullanın.

### Veri Manipülasyonu

```php
// Ekleme
$db->insert("INSERT INTO kullanicilar (ad, email) VALUES (:ad, :email)", [
    'ad' => 'Ahmet',
    'email' => 'ahmet@ornek.com'
]);
$son_id = $db->insert_id();

// Güncelleme
$db->update("UPDATE kullanicilar SET ad = :ad WHERE id = :id", [
    'ad' => 'Mehmet',
    'id' => 1
]);

// Silme
$db->delete("DELETE FROM kullanicilar WHERE id = :id", ['id' => 1]);
```

### Transaction Kullanımı

```php
try {
    $db->begin();
    
    // İşlemler...
    
    $db->commit();
} catch (Exception $e) {
    $db->rollback();
    // Hata yönetimi
}
```

### Query Builder

```php
$rows = $db->table('urunler')
    ->where('fiyat', '>', 100)
    ->order_by('fiyat', 'DESC')
    ->limit(10)
    ->get();

$toplam = $db->table('urunler')->sum('fiyat');
```

### ORM, Şema ve İzleme

```php
$posts = Post::get(null, $db, with: ['author.profile']);       // iç içe eager loading
$user->sync_related('roles', [2, 3]);                          // belongs_to_many
$page = Post::cursor_paginate(20, db: $db);                    // imleçli sayfalama

$schema = new \nsql\database\schema\SchemaBuilder($db);         // migration içinde: $this->schema()
$schema->table('posts', fn ($t) => $t->string('slug', 100)->nullable());
$schema->table('posts', fn ($t) => $t->foreign('author_id', 'users', on_delete: 'cascade'));

$id = $db->insert_get_id('INSERT INTO tags (name) VALUES (?)', ['php']); // hatada exception

$db->on_query(new \nsql\database\monitoring\OpenTelemetryListener($tracer));
```

Ayrıntılar: [API referansı](docs/api-reference.md), [örnekler](docs/examples.md).

## 🧰 Komut Satırı

```bash
vendor/bin/nsql migrate:create create_posts_table
vendor/bin/nsql migrate --dry-run
vendor/bin/nsql migrate
vendor/bin/nsql migrate:rollback --step=1
vendor/bin/nsql schema:check
vendor/bin/nsql help
```

## 🛡️ Güvenlik

SQL injection koruması parametre bağlama ve tanımlayıcı doğrulamasıdır: kullanıcı girdisini SQL metnine eklemeyin, parametre olarak verin. CSRF, oturum, rate limit ve şifreleme yardımcıları opsiyonel `nsql\security` ad alanındadır ve ayrı pakettedir: `composer require ngunenc/nsql-security`. Ayrıntılar: [docs/rehber.md](docs/rehber.md).

## 📚 Dokümantasyon

- [Kullanım kılavuzu](docs/kullanim-klavuzu.md)
- [Kurulum ve yapılandırma](docs/kurulum.md)
- [API referansı](docs/api-reference.md)
- [Ayrıntılı rehber](docs/rehber.md) (güvenlik, ORM, büyük veri, i18n)
- [Örnekler](docs/examples.md)
- [Teknik detaylar](docs/teknik-detay.md)
- [Güvenlik açığı bildirimi](SECURITY.md)
- [Değişiklik günlüğü](CHANGELOG.md) · [Sürüm geçişleri](UPGRADE.md)

## 🧪 Test ve Kalite

```bash
composer test            # tüm testler
composer test:cache      # query cache açıkken
composer test:portable   # DB_DRIVER=mysql|pgsql|sqlite
composer stan            # PHPStan
composer lint            # PSR-12
```

CI: PHP 8.2–8.5 + MySQL 8, MariaDB, PostgreSQL, SQLite ve Docker build.

## 📂 Proje Yapısı

```
nsql/
├── src/
│   └── database/       # Nsql, QueryBuilder, migration, ORM, cache, şema
│       ├── cache/      # Redis / Memcached / bellek adaptörleri
│       ├── sql/        # SQL analizi ve log maskeleme
│       └── traits/
├── bin/nsql            # CLI
├── docs/  examples/  tests/  scripts/
└── .env.example        # Yapılandırma şablonu
```

## 👥 Katkıda Bulunma

Dal açın, test yazın, `composer stan` ve `composer lint` temiz olsun, `CHANGELOG.md`'yi güncelleyip pull request gönderin. Kurallar: [CONTRIBUTING.md](CONTRIBUTING.md). Planlanan işler: [GitHub issues](https://github.com/ngunenc/nsql/issues).

## 📄 Lisans

MIT. Ayrıntılar: [LICENSE](LICENSE).
