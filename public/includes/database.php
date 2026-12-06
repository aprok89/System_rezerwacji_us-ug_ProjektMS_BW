<?php
declare(strict_types=1);

/**
 * Udostępnia połączenie PDO z Waszego pliku public/db.php (zmienna $pdo).
 * Dzięki temu cały projekt korzysta z jednej konfiguracji bazy.
 */
function db(): PDO
{
    static $conn = null;
    if ($conn === null) {
        $load = static function (): PDO {
            require __DIR__ . '/../db.php';
            return $pdo;
        };
        $conn = $load();
    }
    return $conn;
}
