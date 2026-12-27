# Ayrıntılı Rehber

README'den taşınan ayrıntılı kullanım notları. Başlangıç için [README](../README.md), yöntem listesi için [API referansı](api-reference.md).

## 🛡️ Güvenlik

> Bu bölümdeki CSRF, oturum, rate limit ve şifreleme yardımcıları **opsiyonel** `nsql\security` ad alanındadır; 4.0'dan beri ayrı pakettedir: `composer require ngunenc/nsql-security`. Veritabanı güvenliği (prepared statement, identifier doğrulama, log maskeleme) çekirdekte ve her zaman açıktır.

### CSRF Koruması

```php
use nsql\security\Session;

// Token üretme
$token = \nsql\security\SessionManager::get_csrf_token();

// Token doğrulama
if (Session::validate_csrf($_POST['token'] ?? '')) {
    // Güvenli işlem
}
```

### XSS Koruması

```php
use nsql\security\SecurityManager;

$guvenli_metin = SecurityManager::escape_html($kullanici_girisi);
```

### Proxy / Load Balancer Arkasında İstemci IP'si

`SecurityManager::get_client_ip()` (audit log, logger, rate limit anahtarı, oturum parmak izi) ve `SecurityManager::is_https()` varsayılan olarak yalnızca `REMOTE_ADDR` ve `HTTPS` / `SERVER_PORT` değerlerini kullanır. İstemcinin gönderdiği `X-Forwarded-For`, `X-Real-IP`, `CF-Connecting-IP`, `X-Forwarded-Proto` ve `X-Forwarded-Ssl` başlıkları, isteği doğrudan gönderen adres `TRUSTED_PROXIES` listesinde değilse **yok sayılır**.

```env
# nginx / HAProxy / AWS ALB özel ağda
TRUSTED_PROXIES=10.0.0.0/8,172.16.0.0/12,192.168.0.0/16

# Cloudflare (güncel liste: https://www.cloudflare.com/ips/)
TRUSTED_PROXIES=173.245.48.0/20,103.21.244.0/22,2400:cb00::/32

# Sabit IP'si olmayan tek bir load balancer: yalnızca isteği gönderen eşe güven
TRUSTED_PROXIES=*
```

`X-Forwarded-For` zinciri sağdan sola okunur; güvenilir proxy olmayan ilk adres istemci IP'sidir, bu yüzden istemcinin zincirin başına eklediği sahte adresler sonucu etkilemez.

```php
use nsql\database\support\IpResolver;

$resolver = new IpResolver(['10.0.0.0/8'], $_SERVER);
$ip = $resolver->client_ip();
$https = $resolver->is_https();
```

## 🚀 Performans

### Statement Cache

Sık kullanılan sorgular için otomatik önbellekleme yapılır. LRU (Least Recently Used) ve LFU (Least Frequently Used) algoritmaları desteklenir. Memory kullanımına göre dinamik cache size ayarlaması yapılır.

### Connection Pool

Bağlantılar havuzda tutulur ve gerektiğinde yeniden kullanılır, böylece performans artışı sağlanır.

> **`PERSISTENT_CONNECTION=true` uyarısı:** Kalıcı bağlantı PHP-FPM worker'ı içinde istekler arasında paylaşılır; oturum durumu (`SET time_zone`, `SET @degisken`, geçici tablolar, `SET search_path`) bir sonraki isteğe taşınır. Havuza iadede yalnızca açık transaction geri alınır. Oturum ayarı değiştiren uygulamalarda kalıcı bağlantıyı kapalı tutun veya her istek başında ayarları yeniden yapın.

### Debug Modu

```php
$db = new Nsql(debug: true);

// Sorgu çalıştır
$db->get_results("SELECT * FROM tablo");

// Debug bilgilerini görüntüle
$db->debug();
```

## 🧩 ORM, Şema ve İzleme (3.1+)

- Büyük listelerde `paginate()` yerine `cursor_paginate()` kullanın: maliyet sayfa numarasıyla artmaz. `(sıralama kolonu, id)` indeksi ekleyin.
- İlişkiye döngü içinde erişmeyin; `with: ['author.profile']` ile toplu yükleyin.
- Şema değişikliklerini `$this->schema()` ile yazın. MySQL DDL'de örtük commit yapar; SQLite'ta `change()` tabloyu yeniden kurar. Üretimde önce yedek alın.
- İzleme için `OpenTelemetryListener` ekleyin: parametreler dışarı gönderilmez.

İmzalar ve sınırlar: [API referansı](api-reference.md). Çalışan örnekler: [Örnekler](examples.md).

## 📝 Örnekler

### Güvenli Oturum Yönetimi

```php
use nsql\security\Session;

// Güvenli oturum başlatma
Session::start();

// Oturum ID'sini yenileme (ör. login sonrası)
\nsql\security\SecurityManager::regenerate_session_id();
```

### Hata Yönetimi

```php
$db->safe_execute(function() use ($db) {
    return $db->get_results("SELECT * FROM tablo");
}, "Veriler alınırken bir hata oluştu");
```

---

### Gerçek Hayat Kullanım Senaryoları

#### Migration Kullanımı

Gerçek projelerde veritabanı şemasını güncellemek için migration modülünü kullanabilirsiniz:

Migration dosyaları uygulamanızda durur; varsayılan dizin `<proje kökü>/database/migrations` (seed: `database/seeds`). `.env` içinde `MIGRATIONS_PATH` / `SEEDS_PATH` ile veya constructor parametreleriyle değiştirilebilir.

Migration sonrası tabloların beklenen yapıda olduğunu doğrulamak için `vendor/bin/nsql schema:check [--schema=yol] [--strict] [--json]` kullanılabilir; şema tanımı ve sürücü kapsamı için [API referansı](api-reference.md#-şema-doğrulama-v210).

```bash
vendor/bin/nsql migrate:create create_posts_table   # database/migrations/2026_10_04_120000_create_posts_table.php
vendor/bin/nsql migrate                             # bekleyenleri uygular
vendor/bin/nsql migrate:rollback                    # son batch'i geri alır
vendor/bin/nsql migrate --path=db/schema            # farklı dizin
```

Oluşturulan dosya bir migration nesnesi döndürür; bağlantı `MigrationManager` tarafından enjekte edilir (`$this->db()`):

```php
<?php

use nsql\database\BaseMigration;

return new class extends BaseMigration {
    public function up(): void
    {
        $this->db()->query('CREATE TABLE posts (id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(255) NOT NULL)');
    }

    public function down(): void
    {
        $this->db()->query('DROP TABLE IF EXISTS posts');
    }
};
```

Sınıf tanımlayan dosyalar da desteklenir: sınıf adı, tarih öneki çıkarılmış dosya adıdır (`2026_10_04_120000_create_posts_table.php` → `create_posts_table`, dosyadaki namespace ile).

```php
use nsql\database\MigrationManager;

$manager = new MigrationManager($db);              // veya new MigrationManager($db, __DIR__ . '/database/migrations')
$executed = $manager->migrate();
```

#### Seed Kullanımı

Seed dosyaları uygulamanızın seeds dizininde durur (`SEEDS_PATH`, varsayılan `database/seeds`). Yeni seeder iskeleti için `vendor/bin/nsql seed:create UserSeeder` veya `$manager->create_seeder('UserSeeder')`; örnek için repodaki `examples/database/seeds/UserSeeder.php`'ye bakın (paketle dağıtılmaz).

```php
use nsql\database\MigrationManager;

$manager = new MigrationManager($db);
$manager->seed('UserSeeder'); // database/seeds/UserSeeder.php
$manager->seed();             // dizindeki tüm seeder'lar
```

> v2.1.1: `nsql\database\seeds\UserSeeder` (sabit şifreli demo seeder) paketten kaldırıldı.

#### Güvenlik Modülleri

Gerçek uygulamalarda rate limiting ve veri şifreleme gibi güvenlik modüllerini entegre edebilirsiniz:

```php
use nsql\security\RateLimiter;
use nsql\security\SecurityManager;

// RATE_LIMIT_MAX_REQUESTS=100, RATE_LIMIT_WINDOW=60 → kova 100 token, dakikada tamamen dolar
// RATE_LIMIT_BURST=10 → aynı saniyede en fazla 10 istek
$limiter = new RateLimiter($db);
if (! $limiter->check_rate_limit(SecurityManager::get_client_ip(), 'api')) {
    http_response_code(429);
    exit('Çok fazla istek!');
}

// Ayarları kod içinde ezmek: new RateLimiter($db, null, ['max_requests' => 5, 'window' => 300, 'burst' => 5])
// Tablo ilk çağrıda oluşturulur. DDL açık transaction'ı commit edeceğinden deploy sırasında kurmak için:
$limiter->install();                    // veya migration içinde: RateLimiter::schema_sql()

// Her identifier (genellikle IP) bir satırdır; eski satırları temizleyin (v2.3.0+):
$limiter->purge(3600);                  // cron: son isteği 1 saatten eski kayıtları sil (silinen sayıyı döner)
// veya RATE_LIMIT_PURGE_PROBABILITY=1 → check_rate_limit() çağrılarının ~%1'inde otomatik temizlik

// Yüksek trafikte Redis (v2.4.0+): RATE_LIMIT_DRIVER=redis ile RateLimiter::create($db) RedisRateLimiter döndürür

use nsql\security\Encryption;
use nsql\security\KeyManager;

// Anahtar: ENCRYPTION_KEY env (base64, 32 byte) veya storage/keys/encryption.key
// Üretmek için: php -r "echo base64_encode(random_bytes(32)), PHP_EOL;"
$enc = new Encryption();
$crypted = $enc->encrypt('gizli veri');   // "v2:..." (AES-256-GCM, ham 32 byte anahtar, 12 byte IV, key_id)
$plain = $enc->decrypt($crypted);         // v1 (<= 1.5.22) verileri de çözülür

// Anahtar rotation (yalnızca anahtar dosyadaysa): eski anahtar storage/keys/archive/ altına (0600)
// taşınır, v2 verisi key_id ile doğru (arşiv) anahtarla çözülür. Anahtar ENCRYPTION_KEY / .env'den
// geliyorsa LogicException (aşağıdaki elle rotasyona bakın).
$info = $enc->rotate_key();

// Eski verileri mevcut anahtara taşımak
if ($enc->needs_reencrypt($crypted)) {
    $crypted = $enc->reencrypt($crypted);
}

// Anahtarı açıkça verip önceki anahtarları (ENCRYPTION_PREVIOUS_KEYS + arşiv) eklemek
$enc = new Encryption($key, KeyManager::get_decryption_keys());
```

> **Elle rotasyon (`ENCRYPTION_KEY` ortam değişkeni / `.env`, v2.5.0+):** Yeni anahtarı `ENCRYPTION_KEY`'e, eskisini virgülle ayrılmış `ENCRYPTION_PREVIOUS_KEYS`'e yazın ve tüm süreçleri yeniden başlatın; eski veriler çözülür, `needs_reencrypt()` / `reencrypt()` ile taşınır. v2.5.0 öncesinde `rotate_key()` bu durumda yeni anahtarı yalnızca dosyaya yazıyordu ve diğer süreçler onu göremiyordu; o dönemde şifrelenen veriler için anahtar dosyası otomatik olarak çözme listesine eklenir.

#### Monitoring (health / metrics)

Örnek endpoint'ler `examples/monitoring/health.php` ve `examples/monitoring/metrics.php` içindedir (pakete dahil değildir; kendi `public/` dizininize kopyalayın). **Token zorunludur**:

```env
NSQL_MONITORING_TOKEN=uzun-rastgele-secret   # en az 16 karakter (v2.5.0+); daha kısası 403
# NSQL_MONITORING_ENABLED=false  # endpoint'leri kapatır
```

```bash
curl -H "Authorization: Bearer $NSQL_MONITORING_TOKEN" http://localhost/health.php
# veya: -H "X-NSQL-Monitoring-Token: $NSQL_MONITORING_TOKEN"
```

> v1.5.28+: `?token=` URL parametresi varsayılan olarak **kabul edilmez** (erişim/proxy loglarına, tarayıcı geçmişine ve `Referer`'a sızar). Başlık gönderemeyen bir izleme aracı için `NSQL_MONITORING_ALLOW_QUERY_TOKEN=true` ile açıkça açılabilir.

```bash
# yalnızca NSQL_MONITORING_ALLOW_QUERY_TOKEN=true iken:
# curl "http://localhost/health.php?token=$NSQL_MONITORING_TOKEN"
```

> v1.5.5+: `nsql` artık `PDO`'yu extend etmez. Ham PDO için `$db->get_pdo()` kullanın.

#### Cache Kullanımı

Sorgu önbellekleme ile performansı artırmak için:

```php
use nsql\database\Nsql;

$db = new Nsql();
// Cache yapılandırması .env/config üzerinden yönetilir
$sonuclar = $db->get_results("SELECT * FROM tablo");
// İstatistikleri görüntüleme
$stats = $db->get_all_cache_stats();
```

> **v1.5.6+ Redis**: Cache payload `nsql:j1:{json}` formatındadır. Eski `serialize` kayıtları object içermiyorsa okunabilir; aksi halde miss olur. Güvenli geçiş için Redis DB flush önerilir.

Bu örnekler, nsql kütüphanesinin migration, seed, güvenlik ve cache gibi modüllerinin gerçek bir projede nasıl kullanılabileceğini göstermektedir.

---

### ⚙️ **Kullanım**

#### Veritabanı Bağlantısı

nsql sınıfını yapılandırma dosyasından veya özel parametrelerle başlatabilirsiniz:

```php
// .env dosyasından yapılandırma ile
require_once __DIR__ . '/vendor/autoload.php';
$db = new \Nsql\database\Nsql();

// veya özel parametrelerle
$db = new Nsql(
    host: 'localhost',
    db: 'veritabanı_adi',
    user: 'kullanici',
    pass: 'sifre',
    debug: true // Debug modu için
);
```

## 📦 Temel Kullanım

### Satır Ekleme (Insert)

```php
$db->insert("INSERT INTO users (name, email) VALUES ('Ali', 'ali@example.com')");
echo $db->insert_id(); // Son eklenen ID
```

### Satır Güncelleme (Update)

```php
$db->update("UPDATE users SET name = 'Mehmet' WHERE id = 1");
```

### Satır Silme (Delete)

```php
$db->delete("DELETE FROM users WHERE id = 3");
```

### Tek Satır Getir (get\_row)

```php
$user = $db->get_row("SELECT * FROM users WHERE id = 1");
echo $user->name;
```

### Çoklu Satır Getir (get\_results)

```php
$users = $db->get_results("SELECT * FROM users WHERE status = :status", [
    'status' => 'active'
]);
foreach ($users as $user) {
    echo $user->email;
}
```

### Büyük Veri Setleri İçin Generator (get\_yield)

Memory dostu yaklaşım ile büyük veri setlerini işlemek için:

```php
foreach ($db->get_yield("SELECT * FROM big_table", []) as $row) {
    // Her satır tek tek işlenir, bellek şişmez
    process($row);
}
```

### Query Cache Kullanımı

Query Cache özelliği, sık kullanılan sorguların sonuçlarını önbellekte tutarak performansı artırır:

> **v1.5.14+**: Query cache varsayılan olarak kapalıdır; `.env` içinde `QUERY_CACHE_ENABLED=true` ile açılır. Cache yalnızca `nsql` instance'ının belleğinde tutulur (worker'lar arası paylaşılmaz). Yazma işlemleri (`insert`, `update`, `delete`, `batch_*`, yazma yapan `query()`) ilgili tabloların cache'ini temizler; transaction içinde cache kullanılmaz. Tablosu tespit edilemeyen sorgular cache'lenmez.

> **v1.10.1+ — Production için Redis önerilir.** Varsayılan `QUERY_CACHE_DRIVER=memory` cache'i yalnızca o PHP sürecinin belleğinde tutar: PHP-FPM worker'ları arasında paylaşılmaz, istek bitince silinir ve bir worker'daki yazma diğer worker'ların cache'ini temizlemez. Birden fazla worker/sunucu varsa paylaşılan store kullanın:
>
> | Sürücü | Kapsam | Ne zaman |
> |---|---|---|
> | `memory` (varsayılan) | Tek süreç | CLI, worker'lar, testler, tek istekte tekrarlanan sorgular |
> | `redis` | Süreçler ve sunucular arası | **Production önerisi** (`ext-redis`) |
> | `memcached` | Süreçler ve sunucular arası | Mevcut Memcached altyapısı varsa (`ext-memcached`) |
>
> ⚠️ **Memcached güvenliği:** php-memcached bir öğeyi okurken öğenin bayrağına göre çözer; Memcached'e yazabilen biri "PHP serialized" bayraklı bir değer bırakırsa okuma sırasında sınıf kısıtı olmadan `unserialize` çalışır (object injection). Bu eklenti seviyesindedir ve kütüphane yalnızca string yazsa da engellenemez. Memcached'e yalnızca uygulama sunucuları erişebilmeli (ağ yalıtımı / SASL); kimlik doğrulamasız paylaşılan bir sunucuda Redis (`REDIS_PASSWORD`) kullanın.
>
> Paylaşılan store'da process içi LRU birinci seviye olarak kalır; tablo/tag geçersiz kılma tüm süreçlere yansır. Sunucuya ulaşılamazsa veya sürücü adı geçersizse WARNING loglanır ve process içi cache ile devam edilir. Kendi PSR-16 cache'inizi `$db->set_query_cache_store($psr16)` ile bağlayabilirsiniz.

```ini
QUERY_CACHE_ENABLED=true
QUERY_CACHE_DRIVER=redis        # memory | redis | memcached (CACHE_DRIVER da kabul edilir)
QUERY_CACHE_PREFIX=nsql_qc_
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_PASSWORD=
REDIS_DATABASE=0
REDIS_TIMEOUT=2
# MEMCACHED_HOST=127.0.0.1
# MEMCACHED_PORT=11211
```

```php
// .env'de QUERY_CACHE_ENABLED=true ise aktiftir
$users = $db->get_results("SELECT * FROM users WHERE status = 'active'");
// İkinci çağrıda sonuç cache'den gelir
$users = $db->get_results("SELECT * FROM users WHERE status = 'active'");

// Cache'i manuel temizleme
// Cache istatistikleri
$stats = $db->get_all_cache_stats();
```

### Connection Pool Kullanımı

Connection Pool, veritabanı bağlantılarını yönetir ve performansı artırır:

> **v1.5.15+**: Havuz her DSN + kullanıcı için ayrıdır ve yalnızca PHP sürecinin belleğinde tutulur (PHP-FPM worker'ları arasında paylaşılmaz, kilit dosyası kullanılmaz). Her `nsql` örneği tek bir fiziksel bağlantı kullanır; örnek yok edildiğinde bağlantı havuza döner ve aynı süreçteki sonraki örnekler tarafından yeniden kullanılır.

#### Bağlantı yaşam döngüsü

- Her `Nsql` örneği ömrü boyunca **bir** bağlantı tutar. Aynı süreçte aynı anda yaşayan örnek sayısı `MAX_CONNECTIONS`'ı (varsayılan 15) aşarsa `Kullanılabilir bağlantı yok (havuz dolu)` hatası alınır.
- Önerilen kullanım, süreç başına tek örnektir: `Nsql::connection()` (veya `Nsql::connection('reporting')`) ilk çağrıda bağlantıyı açar, sonraki çağrılarda aynı örneği döndürür. Döngü içinde `new Nsql()` yapmayın; servis/DI container'da tek örnek paylaşın.
- Uzun ömürlü süreçlerde (worker, daemon, Swoole/RoadRunner) örnekleri saklamak yerine `Nsql::connection()` kullanın; iş bitince örneğe referans tutmayın.
- Havuz doluluğu %80'e ulaştığında havuz başına bir kez uyarı loglanır (v2.2.0+). Uyarı varsayılan olarak `error_log`'a gider; kendi logger'ınızı verebilirsiniz: `ConnectionPool::set_logger($psr3_logger)`.
- Veritabanı tarafında gereken bağlantı sayısı ≈ **FPM worker sayısı × worker başına aynı anda açık örnek sayısı** (genelde 1; replica ve isimlendirilmiş bağlantılar her biri +1). Örneğin `pm.max_children = 50` ve tek bağlantı → en fazla 50 bağlantı; MySQL `max_connections` değerini buna göre ayarlayın.

```php
use nsql\database\Nsql;

// Uygulama genelinde tek örnek
$db = Nsql::connection();
$users = $db->get_results('SELECT id, name FROM users WHERE active = ?', [1]);

// Raporlama veritabanı (DB_REPORTING_HOST / DB_REPORTING_NAME ... veya ConnectionManager::add())
$report = Nsql::connection('reporting');
```

```php
// Süreçteki tüm havuzların toplam istatistikleri
$stats = Nsql::get_pool_stats();
print_r($stats);

// Yalnızca bu örneğin havuzu
print_r($db->get_instance_pool_stats());

// Tüm istatistikleri görüntüleme (v1.4 Yeni!)
$all_stats = $db->get_all_stats();
print_r($allStats);

// Cache istatistikleri
$cache_stats = $db->get_all_cache_stats();
echo "Query Cache Hit Rate: " . $cacheStats['query_cache']['hit_rate'] . "%\n";
echo "Statement Cache Hit Rate: " . $cacheStats['statement_cache']['hit_rate'] . "%\n";

// Query Analyzer istatistikleri
$analyzer_stats = $db->get_query_analyzer_stats();
echo "Analysis Cache Hit Rate: " . $analyzerStats['cache_hit_rate'] . "%\n";

// Memory istatistikleri
$memory_stats = $db->get_memory_stats();
echo "Current Memory: " . $memoryStats['current_usage'] . " bytes\n";
echo "Peak Memory: " . $memoryStats['peak_usage'] . " bytes\n";

// Pool otomatik olarak yönetilir, manuel müdahale gerekmez
// Min ve max bağlantı sayıları .env dosyasından ayarlanır
```

### Debug ve Loglama

```php
// Debug modunda detaylı sorgu bilgilerini görüntüle
$db->debug();

// Güvenli hata yönetimi
$result = $db->safe_execute(function() use ($db) {
    return $db->get_row("SELECT * FROM users WHERE id = :id", ['id' => 1]);
}, 'Kullanıcı bilgileri alınamadı');
```

### Güvenlik Fonksiyonları

```php
use nsql\security\SecurityManager;
use nsql\security\Session;

// Güvenli oturum başlatma
Session::start();

// CSRF koruması
$token = \nsql\security\SessionManager::get_csrf_token();
if (Session::validate_csrf($_POST['token'] ?? '')) {
    // Form işleme
}
// Hassas işlemlerde tek kullanımlık token (v2.2.0+): doğrulamadan sonra yenilenir
if (Session::validate_csrf($_POST['token'] ?? '', consume: true)) {
    // Şifre değişikliği vb.
}

// XSS koruması
echo SecurityManager::escape_html($userInput);
```

### Transaction İşlemleri

```php
try {
    $db->begin();
    
    // Sipariş oluştur
    $db->insert(
        "INSERT INTO orders (user_id, total_amount, status) VALUES (:user_id, :total, :status)",
        [
            'user_id' => $userId,
            'total' => $totalAmount,
            'status' => 'pending'
        ]
    );
    $orderId = $db->insert_id();
    
    // Sipariş ürünlerini ekle
    foreach ($items as $item) {
        $db->insert(
            "INSERT INTO order_items (order_id, product_id, quantity, price) 
             VALUES (:order_id, :product_id, :quantity, :price)",
            [
                'order_id' => $orderId,
                'product_id' => $item->id,
                'quantity' => $item->quantity,
                'price' => $item->price
            ]
        );
        
        // Stok güncelle
        $db->update(
            "UPDATE products 
             SET stock = stock - :quantity 
             WHERE id = :id AND stock >= :quantity",
            [
                'id' => $item->id,
                'quantity' => $item->quantity
            ]
        );
    }
    
    // Tüm işlemler başarılı, kaydet
    $db->commit();
    
} catch (Exception $e) {
    // Hata durumunda geri al
    $db->rollback();
    throw $e;
}
```

---

### 📝 Parametreli Sorgu Kullanımı (Önerilen Güvenli Yöntem)

Tüm sorgularda parametre bağlama kullanmanız önerilir. Aşağıda insert, update ve delete işlemleri için güvenli örnekler verilmiştir:

```php
// Güvenli INSERT
$db->insert("INSERT INTO users (name, email) VALUES (:name, :email)", [
    'name' => 'Ali',
    'email' => 'ali@example.com'
]);
echo $db->insert_id();

// Güvenli UPDATE
$db->update("UPDATE users SET name = :name WHERE id = :id", [
    'name' => 'Mehmet',
    'id' => 1
]);

// Güvenli DELETE
$db->delete("DELETE FROM users WHERE id = :id", [
    'id' => 3
]);
```

---

## 🚀 Performans Özellikleri

### Connection Pool
- Verimli bağlantı yönetimi
- Minimum ve maksimum bağlantı sayısı kontrolü
- Otomatik bağlantı sağlığı kontrolü
- İstatistik izleme ve raporlama

### Query Cache
- Sorgu sonuçları önbellekleme
- Yapılandırılabilir önbellek süresi
- Otomatik önbellek temizleme
- Boyut limitli LRU önbellekleme (process içi)
- Redis / Memcached / PSR-16 paylaşılan store, süreçler arası tablo bazlı geçersiz kılma

### Statement Cache
- Hazırlanmış sorguları önbellekleme
- LRU (Least Recently Used) ve LFU (Least Frequently Used) algoritmaları
- Dinamik cache size (memory kullanımına göre otomatik ayarlama)
- Otomatik boyut yönetimi
- Performans optimizasyonu

### Memory Management
- Generator kullanarak büyük veri setleri için bellek optimizasyonu
- Önbellek boyut limitleri
- Otomatik temizleme mekanizmaları

## 🔒 Güvenlik ve Performans

### Güvenlik Özellikleri
- **SQL Injection Koruması**
  - PDO prepared statements
  - LIMIT/OFFSET parametreleştirme
  - Identifier quoting (table/column name'ler backtick ile quote edilir)
  - Parametre tip kontrolü ve validasyonu
  - Otomatik parametre bağlama
- **XSS ve CSRF Koruması**
  - HTML çıktı temizleme (`SecurityManager::escape_html()`)
  - Token tabanlı CSRF koruması
  - Otomatik token yenileme
- **Oturum Güvenliği**
  - Güvenli session başlatma ve yönetimi
  - Session fixation koruması
  - HttpOnly, Secure ve SameSite cookie ayarları
  - Otomatik session ID rotasyonu
  - Güvenli IP/HTTPS tespiti (proxy/load balancer desteği)
- **Süreç Modeli**
  - Connection pool süreç içidir (DSN + kullanıcı başına); süreçler arası paylaşılmaz
  - Varsayılan query cache süreç içidir; süreçler arası paylaşım için `QUERY_CACHE_DRIVER=redis|memcached` veya PSR-16 store kullanın

### Performans Optimizasyonları
- **Bağlantı Yönetimi**
  - Connection Pool ile verimli kaynak kullanımı
  - Otomatik bağlantı sağlığı kontrolü
  - Bağlantı sayısı optimizasyonu
- **Önbellekleme Sistemleri**
  - Statement Cache (LRU ve LFU algoritmaları, dinamik cache size)
  - Query Cache ile sorgu sonuçları önbellekleme (per-table TTL, cache warming)
  - Tablo bazlı cache invalidation (paylaşılan store'da süreçler arası)
  - Otomatik önbellek temizleme
- **Bellek Optimizasyonu**
  - Generator desteği ile düşük bellek kullanımı (memory leak düzeltmeleri)
  - Circular buffer ile verimli memory yönetimi
  - Büyük veri setleri için streaming
  - Agresif cleanup ve otomatik garbage collection

### Hata Yönetimi
- Üretim/Geliştirme modu ayrımı
- Detaylı hata loglama
- Güvenli hata mesajları
- Exception wrapping (getPrevious() ile gerçek exception'a erişim)
- get_last_exception() metodu ile hata takibi
- try-catch wrapper

---

## 🏗️ Mimari Özellikler

### Katmanlı Mimari
```
   [Kullanıcı]
       |
   [index.php / uygulama]
       |
   [nsql (src/database/nsql.php)]
       |
   +-------------------+-------------------+
   |                   |                   |
[ConnectionPool]   [QueryBuilder]   [SecurityManager]
       |                   |                   |
   [PDO]              [SQL]              [Güvenlik modülleri]
```

- **config Katmanı**: Yapılandırma yönetimi (`config.php`)
- **Bağlantı Katmanı**: Veritabanı bağlantı havuzu yönetimi (`ConnectionPool.php`)
- **Core Katmanı**: Ana veritabanı işlemleri (`nsql.php`)
- **Güvenlik Katmanı**: XSS, CSRF ve Session güvenliği
- **Cache Katmanı**: Query ve Statement önbellekleme

### Tasarım Prensipleri
- SOLID prensipleri
- DRY (Don't Repeat Yourself)
- KISS (Keep It Simple, Stupid)
- Separation of Concerns

### Genişletilebilirlik
- PSR-3 logger (`set_logger()`, ör. Monolog)
- PSR-16 paylaşılan query cache store (`set_query_cache_store()`)
- Sorgu olay dinleyicileri (`on_query()`) ve yavaş sorgu logu (`SLOW_QUERY_THRESHOLD_MS`)

## 📊 Sürüm Matrisi ve Uyumluluk

### PHP Sürüm Uyumluluğu
| nsql Sürümü | PHP Minimum | PHP Maksimum | Notlar |
|-------------|-------------|--------------|---------|
| 1.0.x–1.9.1 | 8.0.0      | 8.3.x        | Eski sürümler, destek yok |
| 1.9.2–2.5.1 | 8.1.0      | 8.4.x        | CI: 8.1–8.4 |
| 2.5.2–2.5.3 | 8.1.0 (güvenli: 8.2.35+) | 8.5.x | CI: 8.1–8.5; 8.1 güvenlik desteği bitti |
| 2.6.0+      | 8.2.0 (güvenli: 8.2.35+) | 8.5.x | CI: 8.2–8.5 |

### Veritabanı Uyumluluğu
| Veritabanı     | Minimum Sürüm | Önerilen Sürüm | CI |
|----------------|---------------|----------------|----|
| MySQL          | 5.7.8        | 8.0+          | Tüm testler (8.0) |
| MariaDB        | 10.2         | 10.6+         | Yerel geliştirme |
| PostgreSQL     | 12           | 16+           | Portable testler (16) |
| SQLite         | 3.24         | 3.35+         | Portable testler |

### Veritabanı Başına Özellik Desteği (v1.11.1)

`DB_DRIVER=mysql|pgsql|sqlite`. "Portable" testler (`tests/Portable`, `composer test:portable`) CI'da üç veritabanında koşar.

| Özellik | MySQL / MariaDB | PostgreSQL | SQLite |
|---------|-----------------|------------|--------|
| CRUD, `insert_id()`, `batch_insert` / `batch_update` | ✅ | ✅ | ✅ |
| Query Builder (where/join/group/having/subquery/paginate, insert/update/delete) | ✅ | ✅ | ✅ |
| `upsert()` | ✅ `ON DUPLICATE KEY` | ✅ `ON CONFLICT` (`$unique_by` zorunlu) | ✅ `ON CONFLICT` (`$unique_by` zorunlu) |
| Transaction, savepoint, `transaction(callable)` | ✅ | ✅ | ✅ |
| Deadlock retry (`TRANSACTION_RETRY_ATTEMPTS`) | ✅ 1213/1205 | ✅ 40P01/40001 | — (tek yazıcı) |
| `get_yield()` unbuffered akış | ✅ | Buffered (sürücü sınırı) | Buffered |
| `chunk_by_id()` | ✅ | ✅ | ✅ |
| Query cache (process içi / Redis / Memcached) | ✅ | ✅ | ✅ |
| Migration manager | ✅ | ✅ | ✅ |
| `RateLimiter` | ✅ `FOR UPDATE` | ✅ `FOR UPDATE` | ✅ (veritabanı kilidi) |
| Okuma/yazma ayrımı (replica) | ✅ | ✅ | — |
| `get_row()` otomatik `LIMIT 1` | ✅ | ✅ | ✅ |

Notlar:
- Testlerde MySQL'e özel DDL (`ENGINE=InnoDB`, `AUTO_INCREMENT`, `ENUM`, `SHOW TABLES`) yalnızca `tests/Integration` altında kullanılır; bu testler yalnızca MySQL/MariaDB'de koşar.
- SQLite için `:memory:` yerine dosya yolu kullanın: bağlantı havuzundaki her bağlantı ayrı bir bellek veritabanı açar.
- PostgreSQL'de hatalı bir sorgudan sonra açık transaction iptal durumuna geçer; `rollback()` gerekir.

---

## ⚡ Benchmark Sonuçları (v1.5.2)

Yerel ortam ölçümleri, `benchmarks/` betikleri ile alınmıştır (MySQL, PHP 8.2, Windows). Değerler yaklaşıktır ve ortalama tek çalıştırma sonuçlarını temsil eder.

```
1) Küçük/Orta SELECT (nsql vs PDO, bench_users tablosu)
   case         nsql_ms   pdo_ms   count
   small_1k     ~3.10     ~1.94    1000
   medium_10k   ~12.84    ~12.38   10000

Yorum: Küçük setlerde nsql’in ek güvenlik/katman maliyeti küçük bir fark yaratır; orta setlerde fark kapanır.

2) Generator vs Array (get_yield vs get_results)
   mode        time_ms   mem_peak
   generator   ~4.6      ~4 MB
   array       ~41.9     ~16 MB

Yorum: Büyük veri setlerinde get_yield belirgin şekilde daha hızlı ve bellek dostu.

3) Cache Hit/Miss (aynı sorgu iki kez)
   phase    time_ms   hit_rate
   first    ~5.8      ~50%
   second   ~0.39     ~50%

Yorum: İkinci çağrıda cache sayesinde ciddi hızlanma elde edilir. TTL ve limit değerleri workload’a göre ayarlanmalıdır.
```

Benchmark’ları çalıştırmak için:

```bash
php benchmarks/select_small_vs_large.php
php benchmarks/iterators_vs_array.php
php benchmarks/cache_hit_miss.php
```

### SQL Sabitlerini Otomatik Parametreye Çevirme

```php
// Otomatik olarak :param1 ve :param2 parametrelerine çevrilir
$db->get_row("SELECT * FROM users WHERE id = 5 AND status = 'active'");
```

Bu özellik sayesinde doğrudan SQL içerisine sabit veri yazabilir, `nsql` sınıfı bu değerleri otomatik olarak `PDO` parametrelerine çevirir.

### Statement Cache Desteği

Aynı SQL sorgusu birden fazla kez çalıştırıldığında `prepare()` işlemi tekrar yapılmaz, bu da performansı artırır.

### Gelişmiş `debug()` Metodu

Hata oluştuğunda sorguyu ve parametreleri detaylı biçimde HTML formatında gösterir.

```php
$db->debug(); // Hatalı sorgularda otomatik olarak çalışır
```

---

### 🔍 Debug ve Hata Yönetimi

#### Hata Kodları ve Çözümleri

| Hata Kodu | Açıklama | Çözüm |
|-----------|----------|--------|
| 2006 | MySQL server has gone away | Bağlantı otomatik yenilenir |
| 2013 | Lost connection to MySQL server | Bağlantı otomatik yenilenir |
| 1045 | Access denied | Veritabanı kimlik bilgilerini kontrol edin |
| 1049 | Unknown database | Veritabanının varlığını kontrol edin |
| 1146 | Table doesn't exist | Tablo adını ve veritabanını kontrol edin |
| 1062 | Duplicate entry | Benzersiz alan çakışması |

#### Debug Modu

Debug modunda aşağıdaki bilgileri görüntüleyebilirsiniz:

```php
// Debug modu ile başlatma
$db = new Nsql(debug: true);

// veya .env dosyasında
DEBUG_MODE=true

// Sorgu detaylarını görüntüleme
$db->debug();
```

Debug çıktısı şunları içerir:
- SQL sorgusu ve parametreleri
- Hata mesajları (varsa)
- Sonuç verisi (tablo formatında)
- Query execution detayları

> v1.5.29+: Debug çıktısı, debug log'u, structured logger context'i ve audit log aynı filtreden (`SensitiveDataFilter`) geçer. Adı `password`, `token`, `secret`, `api_key`, `auth_`, `credit_card` vb. içeren parametre ve kolonlar `********` olarak yazılır. Listeyi genişletmek için: `SENSITIVE_KEYS=phone,national_id`. Bağlantı hatalarında uygulamaya dönen exception mesajı kullanıcı adı/host içermez (`Veritabanı bağlantısı kurulamadı (SQLSTATE HY000, kod 1045).`); sürücü mesajı yalnızca log'a yazılır.

#### Güvenli Hata Yönetimi

```php
// Hata yönetimi için safe_execute kullanımı
$result = $db->safe_execute(function() use ($db) {
    return $db->get_row(
        "SELECT * FROM users WHERE id = :id",
        ['id' => 1]
    );
}, 'Kullanıcı bilgileri alınamadı.');

// Üretim ortamında: Genel hata mesajı gösterir
// Geliştirme ortamında: Detaylı hata mesajı gösterir
```

#### Otomatik Loglama

Tüm SQL sorguları ve hatalar otomatik olarak log dosyasına kaydedilir:

```ini
# .env dosyasında log yapılandırması
LOG_FILE=error_log.txt
```

Log formatı:
```
[2025-05-21 10:30:15] SQL Sorgusu: SELECT * FROM users WHERE id = '1'
Parametreler: {"id": 1}
```

---

### 🧪 Test


### Unit Tests

Testler PHPUnit ile yazılmıştır. Test sınıfları `tests` dizini altında bulunmaktadır.

#### Test Sınıfı Örneği

```php
class NsqlTest extends TestCase
{
    private ?nsql $db = null;

    protected function setUp(): void
    {
        $this->db = new Nsql(
            host: 'localhost',
            db: 'test_db',
            user: 'test_user',
            pass: 'test_pass'
        );
    }

    public function testCRUD()
    {
        // Insert test
        $id = $this->db->insert(
            "INSERT INTO test_table (name) VALUES (:name)",
            ['name' => 'Test Name']
        );
        $this->assertIsInt($id);
        
        // Read test
        $row = $this->db->get_row(
            "SELECT * FROM test_table WHERE id = :id",
            ['id' => $id]
        );
        $this->assertEquals('Test Name', $row->name);
    }

    // Edge case örneği: Boş veri ekleme
    public function testInsertEmptyName()
    {
        $id = $this->db->insert(
            "INSERT INTO test_table (name) VALUES (:name)",
            ['name' => '']
        );
        $this->assertIsInt($id);
    }

    // Entegrasyon testi örneği: Transaction
    public function testTransactionRollback()
    {
        $this->db->begin();
        $id = $this->db->insert(
            "INSERT INTO test_table (name) VALUES (:name)",
            ['name' => 'Rollback Test']
        );
        $this->db->rollback();
        $row = $this->db->get_row(
            "SELECT * FROM test_table WHERE id = :id",
            ['id' => $id]
        );
        $this->assertNull($row);
    }
}
```

#### Test Çalıştırma

```powershell
# Tüm testleri çalıştır
./vendor/bin/phpunit tests

# Belirli bir test sınıfını çalıştır
./vendor/bin/phpunit tests/NsqlTest.php

# Belirli bir test metodunu çalıştır
./vendor/bin/phpunit --filter testCRUD tests/NsqlTest.php
```

### Test Kapsamı ve İyi Uygulamalar

- CRUD işlemlerinin yanı sıra edge case ve hata senaryoları için testler yazın (ör. boş veri, hatalı parametre, bağlantı hatası).
- Transaction, rollback, cache, güvenlik ve migration gibi modüller için entegrasyon testleri ekleyin.
- Testlerde assert fonksiyonlarını kullanarak beklenen sonuçları doğrulayın.
- Her yeni fonksiyon veya modül için birim test eklemeyi unutmayın.
- Test veritabanı ile gerçek veritabanını ayırın, test ortamında dummy veri kullanın.
- Kodunuzu test etmeden production ortamına geçmeyin.

---

### 🔒 Oturum (Session) ve Cookie Güvenliği

Oturum başlatırken ve cookie ayarlarında güvenlik için aşağıdaki fonksiyonu kullanabilirsiniz:

```php
use nsql\security\Session;

// Oturum başlatmadan önce çağırın
Session::start();
```

Bu fonksiyon (`SessionManager`);
- Oturum çerezini `HttpOnly` ve `SameSite=Strict` olarak ayarlar; `secure` verilmezse isteğin HTTPS olup olmadığına göre belirlenir (yerel HTTP geliştirmede çerez çalışır).
- Uygulama oturumu zaten başlattıysa oturumu **yok etmez**; mevcut oturumu kullanır.
- `session.use_strict_mode` açılır (v2.5.0): sunucuda olmayan, istemcinin uydurduğu oturum ID'si kabul edilmez. Güvenli oturum ilk kez kurulurken de session ID yenilenir; oturum verisi korunur.
- **Her istekte `validate()` otomatik çalışır (v2.5.0):** boşta kalma (`lifetime`, 1800 sn), en uzun oturum (`max_lifetime`, 12 saat), istek sayısı ve parmak izi kontrol edilir; geçersiz oturum exception yerine yeni, boş bir oturumla değiştirilir (kullanıcı çıkış yapmış olur). Eski davranış: `'auto_validate' => false` (bu durumda `validate()`'i kendiniz çağırın).
- `X-Frame-Options` ve `X-Content-Type-Options` gönderir. HSTS yalnızca HTTPS'te ve `hsts` açıkça verilirse gönderilir; artık önerilmeyen `X-XSS-Protection` gönderilmez.
- Parmak izi varsayılan olarak IP içermez (mobil kullanıcılar atılmaz). İsteğe bağlı: `'fingerprint_ip' => 'prefix'` (IPv4 /24, IPv6 /64) veya `'full'`.
- Session ID `regenerate_interval` (300 sn) saniyede bir yenilenir. Eski ID 60 saniye daha geçerlidir; aynı anda gelen istekler (AJAX, sekmeler) oturumsuz kalmaz.

```php
use nsql\security\Session;

Session::start([
    'hsts' => true,               // veya 'max-age=31536000; includeSubDomains; preload'
    'fingerprint_ip' => 'prefix',
]);

// Kullanıcı adı/şifre doğrulandıktan hemen sonra, kimliği oturuma yazmadan önce:
Session::login();            // eski oturum silinir, yeni ID + yeni CSRF token
$_SESSION['user_id'] = $user->id;
```

Ayarlar ilk `Session::start()` / `Session::manager()` çağrısında verilir; sonraki bir çağrıda farklı ayar verilirse `LogicException` (önceden sessizce yok sayılıyordu).

CSRF token'ın süresi `CSRF_TOKEN_TTL` (varsayılan 7200 sn, `0` = süresiz) sonunda dolar ve yenilenir; `Session::login()` token'ı da döndürür. Başka yetki değişikliklerinden sonra `SessionManager::rotate_csrf_token()` çağırın. `SecurityManager::generate_csrf_token()` / `validate_csrf_token()` oturum yoksa onu `Session::start()` ile (güvenli cookie ayarlarıyla) başlatır.

> 3.0: `SecurityManager::secure_session_start()` kaldırıldı; `Session::start()` kullanın. Tek session API'si `SessionManager`.

---

### 🛡️ XSS ve CSRF Koruması

#### XSS (Cross-Site Scripting) Koruması

Kütüphanede yer alan `SecurityManager::escape_html()` fonksiyonu ile kullanıcıdan gelen verileri HTML'ye basmadan önce güvenle kaçışlayabilirsiniz:

```php
use nsql\security\SecurityManager;

// HTML çıktısı için güvenli şekilde kullanın
echo SecurityManager::escape_html($kullanici->isim);
```

#### CSRF (Cross-Site Request Forgery) Koruması

Formlarınızda CSRF koruması için aşağıdaki fonksiyonları kullanabilirsiniz:

**Token üretimi ve formda kullanımı:**
```php
<input type="hidden" name="csrf_token" value="<?= \nsql\security\SessionManager::get_csrf_token() ?>">
```

**Token doğrulama:**
```php
use nsql\security\Session;

if (!Session::validate_csrf($_POST['csrf_token'] ?? '')) {
    die('Geçersiz CSRF token');
}
```

Bu sayede formlarınızda CSRF saldırılarına karşı koruma sağlayabilirsiniz.

---

### 🔎 Query Builder: Kolon Kuralları ve Raw İfadeler (v1.5.18+)

`select`, `where`, `order_by`, `group_by`, `having` ve `join` yalnızca şu biçimleri kabul eder; hepsi driver'a göre quote edilir:

- `kolon`, `tablo.kolon`, `tablo.*`, `*` (backtick/çift tırnaklı yazım da olur: `` `tablo`.`kolon` ``)
- Aggregate: `COUNT(*)`, `COUNT(DISTINCT kolon)`, `SUM|AVG|MIN|MAX|GROUP_CONCAT(kolon)`
- Yalnızca `select` içinde: `ifade AS takma_ad` ve tamsayı (`select('1')`)

Diğer her şey (`SLEEP(5)`, `IF(...)`, `kolon -- `, tırnaklı alias içinde SQL …) `InvalidArgumentException` fırlatır. Böylece `order_by($_GET['sort'])` SQL injection'a açık olmaz; yine de kullanıcıdan gelen kolonları bir izin listesiyle sınırlamanız önerilir.

Serbest SQL gerekiyorsa raw metodları kullanın. **Raw içerik doğrulanmaz; kullanıcı girdisi koymayın**, değerleri isimli binding ile verin:

```php
$rows = $db->table('orders')
    ->select('id')
    ->select_raw('DATE(created_at) AS day')
    ->where_raw('total > :min', ['min' => 100])
    ->group_by_raw('DATE(created_at)')
    ->having_raw('COUNT(*) > :n', ['n' => 1])
    ->order_by_raw("FIELD(status, 'new', 'paid')")
    ->get();
```

JOIN closure'ının döndürdüğü ON koşulu da raw kabul edilir.

> ⚠️ **Yazmada kolon listesi sizin sorumluluğunuzda:** `insert()`, `insert_many()`, `update()` ve `upsert()` dizi anahtarlarını kolon adı olarak kullanır. Kolon adları doğrulandığı için SQL injection olmaz, ama `->table('users')->insert($_POST)` kullanıcının `is_admin`, `role`, `balance` gibi **her kolonu** doldurmasına izin verir (mass assignment). İzin verilen alanları açıkça seçin ya da `$fillable` korumalı ORM modeli kullanın:
>
> ```php
> $data = array_intersect_key($_POST, array_flip(['name', 'email']));
> $db->table('users')->insert($data);
> ```

`paginate($per_page, $page)` kullanıcı girdisine dayanıklıdır (v2.5.3+): `per_page` `PAGINATE_MAX_PER_PAGE` (varsayılan 1000, 0 = sınırsız) ile sınırlanır; son sayfadan sonraki veya taşan sayfa numarası hata yerine boş `data` döndürür.

---

### 🧩 ORM Model (v1.5.16+)

```php
use nsql\database\orm\Model;

class User extends Model
{
    protected string $table = 'users';
    protected array $fillable = ['name', 'email', 'password'];
    protected array $hidden = ['password'];
}

$user = new User($db, $_POST);   // yalnızca fillable alanlar atanır
$user->save();                   // bool; hidden alanlar da kaydedilir
echo $user->to_json();           // password çıktıda yok

$user->force_fill(['is_admin' => 1]);        // güvenilir veri: fillable kontrolü yok
$user->set_attribute('role', 'editor');
```

- `$fillable` boşsa constructor, `fill()` ve `$model->alan = ...` hiçbir alanı atamaz. Alternatif: `$fillable` boş bırakıp `protected array $guarded = ['id', 'is_admin'];` — guarded dışındaki her alan atanabilir (varsayılan `['*']`).
- Tablo ve kolon adları yalnızca harf, rakam ve `_` içerebilir; aksi halde `InvalidArgumentException`. Aynı doğrulama `batch_insert()` / `batch_update()` için de geçerli (`$db->quote_identifier()`).
- `hidden` yalnızca `to_array()` / `to_json()` çıktısını etkiler.
- `$db` verilmezse `Nsql::connection()` (varsayılan isimlendirilmiş bağlantı) kullanılır.

#### İlişkiler, casting ve soft delete (v1.12.0+)

```php
class Author extends Model
{
    protected array $fillable = ['name', 'settings', 'is_active', 'born_at'];
    protected array $casts = [
        'settings' => 'array',      // json metni ↔ PHP dizisi
        'is_active' => 'bool',
        'born_at' => 'datetime',    // DateTimeImmutable; to_array()'de 'Y-m-d H:i:s'
    ];

    public function posts(): array { return $this->has_many(Post::class, scope: fn ($q) => $q->order_by('id')); }
    public function profile(): ?Profile { return $this->has_one(Profile::class); }
}

class Post extends Model
{
    protected bool $soft_deletes = true;   // delete() → deleted_at; restore(), force_delete(), trashed()

    public function author(): ?Author { return $this->belongs_to(Author::class); }
}

$author = Author::find_or_fail(1, $db);
foreach ($author->posts as $post) {        // ilk erişimde yüklenir, sonra önbellekten
    echo $post->title, ' — ', $post->author->name;
}
$author->load('posts');                    // yeniden yükle
$active = Author::get(fn ($q) => $q->where('is_active', '=', true)->order_by('name'));
$posts = Post::get(null, $db, with: ['author']);   // eager loading (v2.2.0+): 2 sorgu, N+1 yok
echo json_encode($author);                 // cast'li alanlar + yüklenmiş ilişkiler
```

- İlişki metotları: `belongs_to($class, $foreign_key = '<ilişkili>_id', $owner_key = pk)`, `has_one` / `has_many($class, $foreign_key = '<bu_model>_id', $local_key = pk)`. Anahtar adları sınıfın snake_case adından türetilir (`BlogPost` → `blog_post_id`). İlişki metotları model örnekleri döndürür (v1.12.0 öncesi `has_many()` satır nesneleri döndürüyordu; özellik erişimi aynı çalışır).
- **İlişki sayılma kuralı (v2.5.1+):** `$model->ad`, `load()` ve eager loading yalnızca ilişki metodunu çalıştırır. Metodun dönüş tipi bildirilmiş olmalı (`?Author`, `array`) ve gövdesinde `$this->belongs_to(` / `has_one(` / `has_many(` çağrısı geçmeli; aksi halde `$model->ad` `null` döner ve metod çalışmaz (önceden `$model->{$alan}` erişimi `close_account()` gibi parametresiz iş metodlarını yürütüyordu). İlişkiyi yardımcı bir metod üzerinden kuruyorsanız modelde açık liste verin: `protected ?array $allowed_relations = ['posts', 'author'];`
- **Strict atama (v2.5.1+):** `ORM_STRICT_ASSIGNMENT=true` iken fillable/guarded dışı `$model->alan = …` ataması sessizce yok sayılmaz, `InvalidArgumentException` verir (yazım hatalarını yakalar). `fill()` ve constructor etkilenmez; fillable/guarded karşılaştırması v2.5.1'den beri harf büyüklüğüne duyarsızdır.
- Cast tipleri: `int`, `float`/`decimal`, `bool`, `string`, `array`/`json`, `object`, `datetime`, `date`. Ham değer: `get_raw_attribute()`.
- Eager loading: `get(..., with: ['author'])`, `first(..., with: [...])`, `Model::eager_load($models, 'author')`; ilişki başına tek `WHERE ... IN (...)` sorgusu ([ayrıntı](api-reference.md#eager-loading-v220)).
- Statik yardımcılar: `get(?scope)`, `first(?scope)`, `find()`, `find_or_fail()` (`ModelNotFoundException`, `DatabaseException` alt sınıfı), `hydrate($rows)`. `all()` da model örnekleri döndürür (3.0+).
- Tablo adı: `$table` verilmezse `Inflector` ile türetilir: `BlogPost` → `blog_posts`, `Category` → `categories`, `Person` → `people` (2.0 varsayılanı). 1.x davranışı (`strtolower(Sınıf) . 's'`): `ORM_TABLE_NAMING=legacy`.

---

### 🔄 Veritabanı Bağlantı Güncelliği

`nsql` sınıfı, her sorgudan önce veritabanı bağlantısının canlı olup olmadığını otomatik olarak kontrol eder. Eğer bağlantı kopmuşsa, otomatik olarak yeniden bağlanır.

Bu özellik sayesinde uzun süreli çalışan uygulamalarda veya bağlantı kopmalarında veri kaybı ve hata riski en aza indirilir.

Manuel olarak bağlantı kontrolü yapmak isterseniz:

```php
$db->ensure_connection(); // Bağlantı kopmuşsa otomatik olarak yeniden bağlanır
$db->reconnect();         // Bağlantıyı açıkça yeniler (v1.5.15+)
```

> **v1.5.15+**: Sorgu sırasında bağlantı koparsa (MySQL 2006/2013) kopan bağlantı atılır, statement cache temizlenir ve sorgu yeni bağlantıda yeniden hazırlanıp çalıştırılır. Transaction içindeyken bağlantı koparsa sessizce yeniden bağlanılmaz; `nsql\database\exceptions\ConnectionException` fırlatılır ve transaction baştan tekrarlanmalıdır.

Her sorgudan önce bu kontrol otomatik olarak yapılır, ekstra bir işlem yapmanıza gerek yoktur.

---

## nsql Kullanımı ve Büyük Veri Desteği

### Temel Veri Çekme

```php
$sonuclar = $db->get_results("SELECT * FROM kullanicilar", []);
$db->debug(); // Sonuçlar tablo olarak gösterilir
```

### Büyük Veri Setleri İçin Memory Friendly Kullanım

Çok fazla satırlı sorgularda belleği şişirmemek için generator tabanlı `get_yield` fonksiyonunu kullanın:

```php
foreach ($db->get_yield("SELECT * FROM cok_buyuk_tablo", []) as $row) {
    // Her satırı tek tek işle
}
```

> Not: `get_yield` fonksiyonu generator döndürür, debug() ile toplu sonuç göstermez. Sadece satır satır işleme için uygundur.

#### Streaming ve keyset chunk (v1.6.0+)

```php
// Gerçek streaming: tek sorgu, OFFSET yok, sabit bellek (MySQL unbuffered)
foreach ($db->get_yield("SELECT * FROM cok_buyuk_tablo", [], unbuffered: true) as $row) {
    // Akış sürerken aynı $db ile başka sorgu çalıştırılamaz
}

// Döngü içinde yazma gerekiyorsa: birincil anahtara göre parça parça (OFFSET yok)
foreach ($db->chunk_by_id("SELECT id, email FROM users WHERE active = :a", ['a' => 1], 'id', 1000) as $rows) {
    foreach ($rows as $user) {
        $db->update("UPDATE users SET notified = 1 WHERE id = :id", ['id' => $user->id]);
    }
}
```

- `YIELD_UNBUFFERED=true` ile `get_yield()` varsayılan olarak streaming çalışır (1.x'te varsayılan `false`, v2.0.0'da `true`). Kapalıyken eski LIMIT/OFFSET davranışı korunur.
- 1M satırlık ölçüm (`benchmarks/yield_streaming.php`, yerel MariaDB): unbuffered `get_yield` 1,05 sn / ~47 KB tepe, `chunk_by_id(5000)` 1,06 sn, LIMIT/OFFSET `get_yield` 95 sn.
- Bellek eşikleri `memory_limit`'e oranlanır: uyarı `MEMORY_WARNING_RATIO` (0.75), kritik `MEMORY_CRITICAL_RATIO` (0.9). Mutlak değer için `MEMORY_LIMIT_WARNING` / `MEMORY_LIMIT_CRITICAL`.

### get_results vs get_yield: Hangi Durumda Hangisi Kullanılmalı?

- **get_results()**: Tüm sorgu sonucunu dizi olarak belleğe yükler. Küçük ve orta ölçekli veri setleri (ör. 10.000 satır veya ~10 MB altı) için hızlı ve kullanışlıdır. Sonuçlar üzerinde toplu işlem yapmak ve debug() ile tablo halinde görmek için idealdir.
- **get_yield()**: Sonuçları generator ile satır satır döndürür, belleği şişirmez. Çok büyük veri setlerinde (10.000+ satır veya 10 MB üzeri) kullanılması önerilir. Özellikle milyonlarca satırlık sorgularda PHP'nin memory_limit sınırına takılmadan güvenle çalışır.

#### Pratik Sınır ve Tavsiye
- 10.000 satıra kadar veya toplamda 10 MB altı veri için `get_results` kullanabilirsiniz.
- 10.000 satırdan fazla veya büyük veri setlerinde (50 MB ve üzeri) `get_yield` kullanmak daha güvenlidir.
- Sınır, sunucunuzun RAM kapasitesine ve PHP memory_limit ayarına göre değişebilir. Kendi ortamınızda test ederek en iyi sonucu bulabilirsiniz.

> **Not:** `get_yield()` ile alınan sonuçlar debug() ile toplu olarak gösterilmez, sadece foreach ile satır satır işlenir. `get_results()` ise debug() ile tablo halinde gösterilir.

---

### 📦 Kütüphane ve Bağımlılık Güncelliği

- Kütüphanenin ve kullandığınız tüm harici bağımlılıkların (ör. PDO, PHP sürümü, ek güvenlik kütüphaneleri) güncel tutulması önerilir.
- Güvenlik açıklarını önlemek için düzenli olarak güncellemeleri ve güvenlik bültenlerini takip edin.

- PHP sürümünüzü ve eklentilerinizi güncel tutmak için sunucu sağlayıcınızın veya kendi sisteminizin güncelleme araçlarını kullanın.

---

### 🔍 **Hata Yönetimi ve Debug**

`debug()` metodunu kullanarak son yapılan sorguyu, parametreleri ve sonucu detaylı bir şekilde görebilirsiniz:

```php
$db->debug();
```

**Debug çıktısı** şunları içerir:

* Son SQL sorgusu
* Parametreler
* Sonuç verisi (Varsa)
* Hata mesajları (Varsa)

---

### ⚡ **Performans ve Güvenlik**

* **Parametre Bağlama**: `nsql`, SQL sorgularını parametrelerle hazırlayarak SQL enjeksiyonlarına karşı korur.
* **Hazırlıklı İfadeler (Prepared Statements)**: Tüm sorgular PDO'nun hazırlıklı ifadeleri kullanılarak yapılır, bu da güvenliği artırır ve performansı optimize eder.
* **Otomatik Parametre Hazırlama**: SQL sorgusunu otomatik olarak analiz eder ve parametreleri güvenli şekilde bağlar.
* **Sorgu Önbelleği**: Aynı sorgular için hazırlıklı ifadeler bir kez oluşturulur ve cache'den tekrar kullanılır, böylece sorguların veritabanına her defasında tekrar hazırlanmasını engeller.

---

## 🌐 Uluslararasılaştırma ve Lokalizasyon (i18n & l10n)

nsql kütüphanesi, çoklu dil desteği ve lokalizasyon için aşağıdaki imkanları sunar:

### 1. Veritabanı Charset ve Collation
- Tüm örneklerde ve .env dosyasında `DB_CHARSET=utf8mb4` kullanılır. Bu ayar, Unicode karakter desteği sağlar ve çoklu dil veri saklama için uygundur.
- Tablo oluştururken charset ve collation ayarlarını belirtin:

```sql
CREATE TABLE kullanicilar (
    id INT PRIMARY KEY,
    ad VARCHAR(255),
    email VARCHAR(255)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
```

### 2. Dil Dosyası Entegrasyonu
- Uygulamanızda hata mesajları, arayüz metinleri ve loglar için dil dosyası kullanabilirsiniz.
- Örnek PHP dil dosyası:

```php
// lang/tr.php
return [
    'user_not_found' => 'Kullanıcı bulunamadı',
    'db_error' => 'Veritabanı hatası oluştu',
    'login_success' => 'Giriş başarılı',
];
```

Kullanım:
```php
$lang = require 'lang/tr.php';
echo $lang['user_not_found'];
```

### 3. Dinamik Dil Seçimi
- Kullanıcıya göre dil dosyası seçimi yapılabilir:

```php
// Kullanıcı girdisi dosya yoluna doğrudan konmaz (path traversal): izin listesi kullanın
$requested = $_GET['lang'] ?? 'tr';
$locale = in_array($requested, ['tr', 'en'], true) ? $requested : 'tr';
$lang = require __DIR__ . "/lang/{$locale}.php";
```

### 4. Tarih, Para ve Sayı Formatları
- PHP `Intl` eklentisi ile tarih, para ve sayı formatlarını yerelleştirebilirsiniz:

```php
$fmt = new NumberFormatter('tr_TR', NumberFormatter::CURRENCY);
echo $fmt->formatCurrency(1234.56, 'TRY'); // 1.234,56 TL
```

### 5. Çoklu Dil İçin Entegrasyon Önerisi
- Tüm hata mesajlarını ve arayüz metinlerini dil dosyalarından çekin.
- Veritabanı charset ayarlarını her ortamda kontrol edin.
- Kullanıcıya dil seçimi imkanı sunun.
