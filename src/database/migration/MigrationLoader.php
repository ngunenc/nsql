<?php

namespace nsql\database\migration;

use nsql\database\Migration;
use nsql\database\Nsql;

/**
 * Migration ve seeder dosyalarını yükler. Dosya ya bir nesne döndürür
 * (`return new class extends BaseMigration {...};`) ya da tarih öneki çıkarılmış dosya adıyla aynı
 * isimde bir sınıf tanımlar.
 *
 * @internal
 */
final class MigrationLoader
{
    private const DATE_PREFIX_PATTERN = '/^\d{4}_\d{2}_\d{2}_\d{6}_/';

    /**
     * require_once ikinci çağrıda dosyanın döndürdüğü nesneyi vermez; sonuçlar süreç boyunca saklanır.
     *
     * @var array<string, mixed>
     */
    private static array $included_files = [];

    public function __construct(private readonly Nsql $db)
    {
    }

    /**
     * @return array{0: array<string, Migration>, 1: array<string, list<string>>} migration'lar (ad sırasıyla)
     *         ve dosyaların bildirdiği bağımlılıklar
     */
    public function load(string $path): array
    {
        $migrations = [];
        $dependencies = [];

        $files = glob($path . '/*.php');
        if ($files === false) {
            $files = [];
        }
        sort($files, SORT_STRING);

        foreach ($files as $file) {
            $migration_name = basename($file);
            $migration = $this->instantiate($file, Migration::class);
            if (! $migration instanceof Migration) {
                throw new \RuntimeException("Migration dosyası bir migration nesnesi veya sınıfı sağlamıyor: {$migration_name}");
            }

            if (method_exists($migration, 'set_connection')) {
                $migration->set_connection($this->db);
            }

            $migrations[$migration_name] = $migration;

            foreach ($migration->get_dependencies() as $dep) {
                $dependencies[$migration_name] ??= [];
                if (! in_array($dep, $dependencies[$migration_name], true)) {
                    $dependencies[$migration_name][] = $dep;
                }
            }
        }

        return [$migrations, $dependencies];
    }

    /**
     * Dosyanın döndürdüğü nesneyi veya dosyada tanımlı sınıfın örneğini verir.
     */
    public function instantiate(string $file, string $expected_type): ?object
    {
        $key = realpath($file) ?: $file;
        if (! array_key_exists($key, self::$included_files)) {
            self::$included_files[$key] = (static fn (string $__file) => require_once $__file)($file);
        }

        $returned = self::$included_files[$key];
        if (is_object($returned)) {
            return $returned instanceof $expected_type || $expected_type === 'object' ? $returned : null;
        }

        foreach ($this->class_candidates($file) as $class_name) {
            if (class_exists($class_name, false)) {
                $instance = new $class_name();

                return $instance instanceof $expected_type || $expected_type === 'object' ? $instance : null;
            }
        }

        return null;
    }

    /**
     * @return array<string>
     */
    private function class_candidates(string $file): array
    {
        $base = basename($file, '.php');
        $short = preg_replace(self::DATE_PREFIX_PATTERN, '', $base) ?? $base;

        $namespace = '';
        $source = file_get_contents($file);
        if ($source !== false && preg_match('/^\s*namespace\s+([A-Za-z0-9_\\\\]+)\s*;/m', $source, $m)) {
            $namespace = $m[1] . '\\';
        }

        return array_values(array_unique([
            $namespace . $short,
            $namespace . $base,
            'nsql\\database\\migrations\\' . $short,
            'nsql\\database\\seeds\\' . $short,
        ]));
    }
}
