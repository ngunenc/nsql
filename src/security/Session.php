<?php

namespace nsql\security;

/**
 * İstek boyunca tek SessionManager örneği üzerinden session / CSRF kısayolları.
 */
final class Session
{
    private static ?SessionManager $manager = null;
    /** @var array<string, mixed> */
    private static array $config = [];

    /**
     * Session manager'ı başlatır veya mevcut instance'ı döndürür.
     *
     * @param array<string, mixed> $config
     *
     * @throws \LogicException Örnek zaten farklı ayarlarla oluşturulduysa (ayarlar sessizce yok sayılmaz)
     */
    public static function manager(array $config = []): SessionManager
    {
        if (self::$manager === null) {
            self::$manager = new SessionManager($config);
            self::$config = $config;
        } elseif ($config !== [] && $config !== self::$config) {
            throw new \LogicException(
                'Session manager zaten farklı ayarlarla oluşturuldu; ayarları ilk Session::start() / manager() çağrısında verin.'
            );
        }

        return self::$manager;
    }

    /**
     * Güvenli oturum başlatma ve cookie ayarları
     *
     * @param array<string, mixed> $config
     */
    public static function start(array $config = []): void
    {
        self::manager($config)->start();
    }

    /**
     * Oturum açıldıktan sonra çağırın: oturum ID'si ve CSRF token'ı yenilenir (session fixation).
     */
    public static function login(): void
    {
        self::manager()->login();
    }

    /**
     * Session güvenli şekilde sonlandır
     */
    public static function end(): void
    {
        if (self::$manager !== null) {
            self::$manager->destroy();
            self::$manager = null;
            self::$config = [];
        }
    }

    /**
     * CSRF token al veya oluştur
     */
    public static function csrf_token(): string
    {
        return self::manager()->get_csrf_token();
    }

    /**
     * CSRF token doğrulaması yap
     *
     * @param bool $consume true ise başarılı doğrulamadan sonra token yenilenir (tek kullanımlık)
     */
    public static function validate_csrf(mixed $token, bool $consume = false): bool
    {
        return self::manager()->validate_csrf_token($token, $consume);
    }
}
