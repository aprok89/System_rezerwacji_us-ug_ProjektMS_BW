<?php
declare(strict_types=1);

/*
 * Połączenie z bazą danych (PDO).
 * Na serwerze utwórz plik db.local.php (patrz db.local.example.php) - jest w .gitignore,
 * więc hasła do bazy nie trafiają do repozytorium. Bez niego działają ustawienia domyślne (XAMPP).
 */
if (is_file(__DIR__ . '/db.local.php')) {
    require __DIR__ . '/db.local.php';
}
defined('DB_DSN')  || define('DB_DSN', 'mysql:host=localhost;dbname=masaz_rezerwacje;charset=utf8mb4');
defined('DB_USER') || define('DB_USER', 'root');
defined('DB_PASS') || define('DB_PASS', '');

try {
    $pdo = new PDO(DB_DSN, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE               => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE    => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES      => false,
    ]);
} catch (PDOException $ex) {
    error_log($ex->getMessage());
    http_response_code(500);
    exit('Błąd połączenia z bazą danych.');
}
?>
