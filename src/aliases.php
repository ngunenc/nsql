<?php

/**
 * Taşınan sınıfların eski adları (4.0'da kaldırılacak).
 *
 * Takma adı yeni sınıf dosyası tanımlar; burada yalnızca eski ad ilk istendiğinde o dosya yükletilir.
 */

spl_autoload_register(static function (string $class): void {
    static $moved = [
        'nsql\\database\\security\\queryanalyzer' => 'nsql\\database\\sql\\QueryAnalyzer',
        'nsql\\database\\security\\sensitivedatafilter' => 'nsql\\database\\sql\\SensitiveDataFilter',
        'nsql\\database\\security\\sqltext' => 'nsql\\database\\sql\\SqlText',
        'nsql\\security\\ipresolver' => 'nsql\\database\\support\\IpResolver',
        'nsql\\security\\phpsecurityadvisories' => 'nsql\\database\\support\\PhpSecurityAdvisories',
    ];

    $new = $moved[strtolower($class)] ?? null;
    if ($new !== null) {
        class_exists($new);
    }
});
