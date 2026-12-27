# Kurulum ve Yapılandırma

#### Alternatif: VCS (GitHub)

Packagist kullanılamıyorsa:

```json
{
    "repositories": [
        {
            "type": "vcs",
            "url": "https://github.com/ngunenc/nsql.git"
        }
    ],
    "require": {
        "ngunenc/nsql": "^3.5.0"
    }
}
```

```bash
composer require ngunenc/nsql:^3.5.0 --prefer-dist --repository='{"type":"vcs","url":"https://github.com/ngunenc/nsql.git"}'
```

### Güvenlik paketi (4.0+)

Şifreleme, anahtar yönetimi (`vendor/bin/nsql key:generate`), oturum/CSRF, rate limit ve audit sınıfları ayrı pakettedir:

```bash
composer require ngunenc/nsql-security
```

VCS kurulumunda `repositories` listesine `https://github.com/ngunenc/nsql-security.git` adresini de ekleyin.

### Composer: `has uncommitted changes` hatası

Source kurulumda şu hata görülebilir:

```text
Source directory .../vendor/ngunenc/nsql has uncommitted changes.
```

**Kurtarma:**

```bash
cd vendor/ngunenc/nsql
git status
git checkout -- .
cd ../../..
composer clear-cache
composer update ngunenc/nsql --prefer-dist
```

Temiz kurulum gerekirse:

```bash
rm -rf vendor/ngunenc/nsql
composer install --prefer-dist
```

v1.5.10+ runtime dosyaları (key/log) uygulama köküne yazılır; yine de dist kurulumu tercih edin.

### Manuel Kurulum

```bash
git clone https://github.com/ngunenc/nsql.git
cd nsql
composer install
```

### Geliştirme Ortamı Kurulumu

```bash
# Bağımlılıkları yükle
composer install

# Test veritabanını kur
composer test:setup

# Testleri çalıştır
composer test

# Kod kalitesini kontrol et
composer lint
composer stan
```

### Yapılandırma

1. `.env.example` dosyasını `.env` olarak kopyalayın:
```bash
cp .env.example .env
```

2. `.env` dosyasındaki değerleri güncelleyin:
```env
db_host=localhost
db_name=your_database
db_user=your_username
db_pass=your_password
DEBUG_MODE=false
```

## 🗂️ .env Dosyası Örneği

Proje kök dizininde `.env` dosyası oluşturun ve aşağıdaki örneği kullanın:

```ini
DB_HOST=localhost
DB_NAME=veritabani_adi
DB_USER=kullanici
DB_PASS=sifre
DB_CHARSET=utf8mb4
QUERY_CACHE_ENABLED=true
STATEMENT_CACHE_LIMIT=100
RATE_LIMIT_ENABLED=true
ENCRYPTION_KEY=your-secure-key
LOG_FILE=error_log.txt
DEBUG_MODE=false
```

Açıklamalar:
- `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS`: Veritabanı bağlantı bilgileri
- `DB_CHARSET`: Karakter seti
- `QUERY_CACHE_ENABLED`: Sorgu önbelleği
- `STATEMENT_CACHE_LIMIT`: Statement cache limiti
- `RATE_LIMIT_ENABLED`: Rate limit aktif/pasif
- `ENCRYPTION_KEY`: Şifreleme anahtarı
- `LOG_FILE`: Hata log dosyası
- `DEBUG_MODE`: Geliştirme/üretim modu
    user: 'kullanici',
    pass: 'sifre',
    charset: 'utf8mb4',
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
```

#### Veri Manipülasyonu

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


---

### Örnek Uygulama Akışı

Aşağıda, nsql kütüphanesinin bir web uygulamasında kullanıcı ekleme, listeleme ve güncelleme işlemleri için nasıl kullanılabileceğine dair tam bir akış örneği verilmiştir:

```php
use nsql\database\Nsql;

// Bağlantı
$db = new Nsql();

// 1. Kullanıcı ekleme
$db->insert("INSERT INTO kullanicilar (ad, email) VALUES (:ad, :email)", [
    'ad' => 'Ayşe',
    'email' => 'ayse@ornek.com'
]);
$yeni_id = $db->insert_id();

// 2. Tüm kullanıcıları listeleme
$kullanicilar = $db->get_results("SELECT * FROM kullanicilar");
foreach ($kullanicilar as $kullanici) {
    echo $kullanici->ad . " - " . $kullanici->email . "<br>";
}

// 3. Kullanıcı güncelleme
$db->update("UPDATE kullanicilar SET ad = :ad WHERE id = :id", [
    'ad' => 'Ayşe Yılmaz',
    'id' => $yeni_id
]);

// 4. Tek bir kullanıcıyı getirme
$ayse = $db->get_row("SELECT * FROM kullanicilar WHERE id = :id", ['id' => $yeni_id]);
echo "Güncellenen kullanıcı: " . $ayse->ad;

// 5. Kullanıcı silme
$db->delete("DELETE FROM kullanicilar WHERE id = :id", ['id' => $yeni_id]);
```

Bu örnek, nsql ile tipik bir CRUD (Create, Read, Update, Delete) akışının nasıl gerçekleştirileceğini göstermektedir. Tüm işlemler güvenli parametre bağlama ile yapılır ve hata yönetimi için try-catch blokları eklenebilir.

Kütüphanenin daha fazla özelliği ve gelişmiş kullanım örnekleri için [docs/kullanim-klavuzu.md](kullanim-klavuzu.md) dosyasını inceleyebilirsiniz.

## 🔧 Örnek `.env` Yapılandırması

Kurulum adımları için yukarıdaki [README kurulum](../README.md#-kurulum) bölümüne bakın. Kapsamlı bir örnek:
```ini
db_host=localhost
db_name=database_name
db_user=database_user
db_pass=database_password
DB_CHARSET=utf8mb4

# Cache ayarları
QUERY_CACHE_ENABLED=true
QUERY_CACHE_DRIVER=redis   # production: redis; varsayılan memory (tek süreç)
STATEMENT_CACHE_LIMIT=100

# Güvenlik ayarları
RATE_LIMIT_ENABLED=true
# Production'da zorunlu önerilir (git'e eklemeyin):
# php -r "echo base64_encode(random_bytes(32)), PHP_EOL;"
ENCRYPTION_KEY=your-secure-base64-key
```

> **Güvenlik (v1.5.3+)**: `storage/keys/encryption.key` asla commit edilmemelidir. Anahtar yoksa kütüphane otomatik üretir; production'da `ENCRYPTION_KEY` kullanın. Detay: [`storage/keys/README.md`](../storage/keys/README.md).
