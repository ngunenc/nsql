<?php

namespace nsql\security;

use RuntimeException;

/**
 * Encryption Key Manager
 *
 * Güvenli key yönetimi, rotation ve storage sağlar
 */
class KeyManager
{
    private const KEY_STORAGE_FILE = 'storage/keys/encryption.key';
    private const KEY_MIN_LENGTH = 32;
    private const KEY_MAX_LENGTH = 64;

    /** @var array<string, true> İzin uyarısı verilmiş dosyalar (her istekte log taşmasın diye süreç başına bir kez) */
    private static array $permission_warned = [];

    /**
     * Mevcut encryption key'i alır
     *
     * Öncelik sırası:
     * 1. Environment variable (ENCRYPTION_KEY)
     * 2. Config dosyası (encryption_key)
     * 3. Güvenli key storage dosyası
     * 4. Yeni key oluştur ve sakla
     *
     * @return string Encryption key
     */
    public static function get_key(): string
    {
        // 1. Environment variable'dan al
        $key = getenv('ENCRYPTION_KEY');
        if (!empty($key)) {
            return self::validate_key($key);
        }

        // 2. Config'den al
        $key = \nsql\database\Config::get('encryption_key');
        if (!empty($key)) {
            return self::validate_key($key);
        }

        // 3. Güvenli storage dosyasından al
        $key = self::load_key_from_storage();
        if (!empty($key)) {
            return self::validate_key($key);
        }

        // 4. Yeni key oluştur ve sakla
        if (! self::auto_generate_allowed()) {
            throw new RuntimeException(
                'Encryption key bulunamadı. Production ortamında anahtar otomatik üretilmez: '
                . 'ENCRYPTION_KEY ortam değişkenini tanımlayın (veya bilerek ENCRYPTION_KEY_AUTO_GENERATE=true).'
            );
        }

        $key = self::generate_key();
        self::save_key_to_storage($key);

        return $key;
    }

    /**
     * get_key()'in anahtarı nereden aldığı (anahtar üretmeden): `env` (ENCRYPTION_KEY ortam değişkeni),
     * `config` (.env / Config::set), `storage` (anahtar dosyası) veya `none` (get_key() üretecek).
     *
     * @return 'env'|'config'|'storage'|'none'
     */
    public static function key_source(): string
    {
        if (! empty(getenv('ENCRYPTION_KEY'))) {
            return 'env';
        }
        if (! empty(\nsql\database\Config::get('encryption_key'))) {
            return 'config';
        }

        return self::load_key_from_storage() !== null ? 'storage' : 'none';
    }

    /**
     * Mevcut anahtar dışında çözme için denenecek anahtarlar: ENCRYPTION_PREVIOUS_KEYS (virgülle
     * ayrılmış), arşiv ve — anahtar env/config'den geliyorsa — anahtar dosyası (önceki sürümlerde
     * rotate_key() yeni anahtarı oraya yazıyordu; o veriler okunabilir kalır).
     *
     * @return array<string> Base64 anahtarlar
     */
    public static function get_decryption_keys(): array
    {
        $keys = [];
        $configured = \nsql\database\Config::get('encryption_previous_keys');
        if (is_string($configured)) {
            $configured = explode(',', $configured);
        }
        foreach (is_array($configured) ? $configured : [] as $key) {
            if (is_string($key) && trim($key) !== '') {
                $keys[] = self::validate_key($key);
            }
        }

        array_push($keys, ...self::get_archived_keys());

        if (in_array(self::key_source(), ['env', 'config'], true)) {
            $stored = self::load_key_from_storage();
            if ($stored !== null) {
                $keys[] = $stored;
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * Anahtar yokken dosyaya yeni anahtar üretilebilir mi? ENCRYPTION_KEY_AUTO_GENERATE verilmezse
     * production dışındaki ortamlarda evet.
     */
    public static function auto_generate_allowed(): bool
    {
        $flag = \nsql\database\Config::get('encryption_key_auto_generate');
        if ($flag === null || $flag === '') {
            return ! \nsql\database\Config::is_production();
        }

        return filter_var($flag, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Yeni encryption key oluşturur
     *
     * @return string Yeni Encryption key
     */
    public static function generate_key(): string
    {
        // 32 byte (256 bit) güçlü key oluştur
        $key = base64_encode(random_bytes(32));

        return self::validate_key($key);
    }

    /**
     * Key'i güvenli storage'a kaydeder
     *
     * @param string $key Encryption key
     * @return bool Başarılı ise true
     */
    public static function save_key_to_storage(string $key): bool
    {
        $key = self::validate_key($key);
        $storage_path = self::get_storage_path();

        // Storage dizinini oluştur
        $storage_dir = dirname($storage_path);
        if (!is_dir($storage_dir)) {
            if (!mkdir($storage_dir, 0700, true)) {
                throw new RuntimeException("Key storage dizini oluşturulamadı: {$storage_dir}");
            }
        }

        self::write_private_file($storage_path, $key);

        return true;
    }

    /**
     * Key'i güvenli storage'dan yükler
     *
     * @return string|null Key bulunursa key, bulunamazsa null
     */
    public static function load_key_from_storage(): ?string
    {
        $storage_path = self::get_storage_path();

        if (!file_exists($storage_path)) {
            return null;
        }

        // Windows POSIX izinlerini raporlamaz (her zaman 0666 görünür)
        $perms = fileperms($storage_path);
        if (PHP_OS_FAMILY !== 'Windows' && ($perms & 0777) !== 0600 && ! isset(self::$permission_warned[$storage_path])) {
            self::$permission_warned[$storage_path] = true;
            // Güvenlik uyarısı: dosya izinleri güvenli değil
            trigger_error(
                "Key storage dosyası güvenli izinlere sahip değil: {$storage_path}",
                E_USER_WARNING
            );
        }

        $content = file_get_contents($storage_path);
        if ($content === false) {
            return null;
        }

        return self::parse_stored_key($content);
    }

    /**
     * Dosyadaki anahtarı okur. <= 1.5.22 anahtarı ikinci kez base64 ile saklıyordu; o biçim de okunur.
     */
    private static function parse_stored_key(string $content): ?string
    {
        $content = trim($content);

        // Eski biçimin dış katmanı da 32-64 byte'a çözüldüğü için önce iç katman denenir.
        foreach ([base64_decode($content, true), $content] as $candidate) {
            if (! is_string($candidate) || $candidate === '') {
                continue;
            }

            try {
                return self::validate_key($candidate);
            } catch (RuntimeException $e) {
                continue;
            }
        }

        return null;
    }

    /**
     * Arşivlenmiş (rotation öncesi) anahtarlar, en yeniden eskiye.
     *
     * @return array<string> Base64 anahtarlar
     */
    public static function get_archived_keys(): array
    {
        $files = glob(self::get_archive_dir() . '/*.key');
        if ($files === false || $files === []) {
            return [];
        }

        rsort($files, SORT_STRING);

        $keys = [];
        foreach ($files as $file) {
            $content = file_get_contents($file);
            $key = $content === false ? null : self::parse_stored_key($content);
            if ($key !== null && ! in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    private static function get_archive_dir(): string
    {
        return dirname(self::get_storage_path()) . '/archive';
    }

    /**
     * Key rotation yapar (yeni key oluşturur ve eski key'i arşivler)
     *
     * @param string|null $old_key Eski key (opsiyonel, otomatik yüklenir)
     * @return array{new_key: string, old_key: string, rotation_date: string}
     */
    public static function rotate_key(?string $old_key = null): array
    {
        $source = self::key_source();
        if ($source === 'env' || $source === 'config') {
            // Yeni anahtar dosyaya yazılsa da diğer süreçler ENCRYPTION_KEY'i kullanmaya devam eder;
            // rotasyondan sonra şifrelenen veri onlarda (ve yeniden başlatınca burada) çözülemezdi.
            throw new \LogicException(
                'Encryption key ' . ($source === 'env' ? 'ENCRYPTION_KEY ortam değişkeninden' : 'yapılandırmadan (.env)')
                . ' geliyor; rotasyon dosyaya yapılamaz. Elle döndürün: yeni anahtarı ENCRYPTION_KEY\'e, '
                . 'eskisini ENCRYPTION_PREVIOUS_KEYS\'e yazın ve tüm süreçleri yeniden başlatın.'
            );
        }

        $lock = self::acquire_rotation_lock();
        try {
            if ($old_key === null) {
                $old_key = self::get_key();
            }

            // Yeni key oluştur
            $new_key = self::generate_key();

            // Eski key'i arşivle
            self::archive_key($old_key);

            // $old_key bayat olabilir (başka süreç döndürmüş): üzerine yazılacak anahtar da arşivlenir
            $stored = self::load_key_from_storage();
            if ($stored !== null && $stored !== $old_key) {
                self::archive_key($stored);
            }

            // Yeni key'i kaydet
            self::save_key_to_storage($new_key);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return [
            'new_key' => $new_key,
            'old_key' => $old_key,
            'rotation_date' => date('Y-m-d H:i:s'),
        ];
    }

    /**
     * Eşzamanlı rotasyonları tekilleştiren kilit (anahtar dizininde `.rotate.lock`).
     *
     * @return resource
     */
    private static function acquire_rotation_lock()
    {
        $dir = dirname(self::get_storage_path());
        if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException("Key storage dizini oluşturulamadı: {$dir}");
        }

        $handle = fopen($dir . DIRECTORY_SEPARATOR . '.rotate.lock', 'c');
        if ($handle === false || ! flock($handle, LOCK_EX)) {
            throw new RuntimeException("Key rotasyon kilidi alınamadı: {$dir}");
        }

        return $handle;
    }

    /**
     * Dosyayı hiçbir an başkalarınca okunabilir olmadan yazar: geçici dosya umask 0077 ile
     * oluşturulur, 0600 yapılır ve hedefin üzerine atomik olarak taşınır (yarım dosya okunmaz).
     */
    private static function write_private_file(string $path, string $contents): void
    {
        $temp = $path . '.tmp.' . bin2hex(random_bytes(6));
        $previous_umask = umask(0077);
        try {
            if (file_put_contents($temp, $contents, LOCK_EX) === false) {
                throw new RuntimeException("Key dosyasına yazılamadı: {$path}");
            }
            chmod($temp, 0600);
            if (! rename($temp, $path)) {
                throw new RuntimeException("Key dosyası yerine taşınamadı: {$path}");
            }
        } finally {
            umask($previous_umask);
            if (is_file($temp)) {
                @unlink($temp);
            }
        }
    }

    /**
     * Eski key'i arşivler (geçmiş için saklar)
     *
     * @param string $key Eski key
     * @return bool Başarılı ise true
     */
    private static function archive_key(string $key): bool
    {
        $key = self::validate_key($key);
        $archive_dir = self::get_archive_dir();
        if (! is_dir($archive_dir) && ! mkdir($archive_dir, 0700, true)) {
            throw new RuntimeException("Key arşiv dizini oluşturulamadı: {$archive_dir}");
        }

        // Aynı saniyede birden fazla rotation olabilir; sıralama dosya adına göre yapılır.
        $microseconds = sprintf('%06d', (int) (fmod(microtime(true), 1) * 1_000_000));
        $archive_file = $archive_dir . '/key_' . date('Y-m-d_His') . '_' . $microseconds . '_' . bin2hex(random_bytes(2)) . '.key';

        self::write_private_file($archive_file, $key);

        return true;
    }

    /**
     * Key'in geçerli olup olmadığını kontrol eder
     *
     * @param string $key Kontrol edilecek key
     * @return string Geçerli key
     * @throws RuntimeException Key geçersiz ise
     */
    private static function validate_key(string $key): string
    {
        $key = trim($key);

        if (empty($key)) {
            throw new RuntimeException('Encryption key boş olamaz');
        }

        $decoded = base64_decode($key, true);
        if ($decoded === false) {
            throw new RuntimeException('Encryption key geçersiz format (base64 bekleniyor)');
        }

        $length = strlen($decoded);
        if ($length < self::KEY_MIN_LENGTH || $length > self::KEY_MAX_LENGTH) {
            throw new RuntimeException(
                sprintf(
                    'Encryption key uzunluğu geçersiz: %d byte (beklenen: %d-%d byte)',
                    $length,
                    self::KEY_MIN_LENGTH,
                    self::KEY_MAX_LENGTH
                )
            );
        }

        return $key;
    }

    /**
     * Key storage dosya yolunu döndürür
     *
     * @return string Storage dosya yolu
     */
    private static function get_storage_path(): string
    {
        $project_root = \nsql\database\Config::get_project_root();
        if (\nsql\database\Config::is_vendor_package_path($project_root)) {
            $project_root = \nsql\database\Config::resolve_away_from_vendor($project_root);
        }

        $storage_file = \nsql\database\Config::get('encryption_key_storage', self::KEY_STORAGE_FILE);

        if (is_string($storage_file) && preg_match('/^[A-Za-z]:\\\\|^\//', $storage_file)) {
            return $storage_file;
        }

        $relative = is_string($storage_file) ? $storage_file : self::KEY_STORAGE_FILE;

        return rtrim($project_root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }

    /**
     * Key storage dosyasının var olup olmadığını kontrol eder
     *
     * @return bool Key storage dosyası varsa true
     */
    public static function key_exists(): bool
    {
        $storage_path = self::get_storage_path();
        return file_exists($storage_path) && is_readable($storage_path);
    }

    /**
     * Key storage dosyasını siler (dikkatli kullanılmalı!)
     *
     * @return bool Başarılı ise true
     */
    public static function delete_key_storage(): bool
    {
        $storage_path = self::get_storage_path();

        if (file_exists($storage_path)) {
            return unlink($storage_path);
        }

        return true;
    }
}
