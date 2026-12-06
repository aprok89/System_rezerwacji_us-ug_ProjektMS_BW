<?php
require __DIR__ . '/_init.php';
require __DIR__ . '/../includes/mail.php';

// ---- wysyłka testowego e-maila na adres zalogowanego administratora ----
if (is_post()) {
    csrf_verify();
    $sent = send_mail((string)$admin['email'], 'Test poczty - Gabinet masażu',
        "To jest testowa wiadomość z systemu rezerwacji.\nJeśli ją widzisz, wysyłka e-maili działa.");
    if ($sent) {
        flash(MAIL_MODE === 'log'
            ? 'Tryb log: wiadomość zapisano w storage/mail.log (nie została wysłana).'
            : 'Wiadomość testowa została przyjęta do wysłania na adres ' . $admin['email'] . '. Sprawdź skrzynkę (także SPAM).');
    } else {
        flash('Nie udało się wysłać wiadomości. Sprawdź dane SMTP w mail.local.php oraz log błędów PHP.', 'error');
    }
    redirect('diagnostyka.php');
}

$count = function (string $sql) use ($pdo): int {
    try {
        return (int)$pdo->query($sql)->fetchColumn();
    } catch (PDOException $ex) {
        return -1;
    }
};

$checks = [];
$add = function (string $label, bool $ok, string $detail = '') use (&$checks): void {
    $checks[] = [$label, $ok, $detail];
};

$add('Wersja PHP (wymagana 8.0+)', version_compare(PHP_VERSION, '8.0.0', '>='), PHP_VERSION);
foreach (['pdo_mysql', 'mbstring', 'openssl', 'session'] as $ext) {
    $add('Rozszerzenie PHP: ' . $ext, extension_loaded($ext));
}
try {
    $version = (string)$pdo->query('SELECT VERSION()')->fetchColumn();
    $add('Połączenie z bazą danych', true, $version);
} catch (PDOException $ex) {
    $add('Połączenie z bazą danych', false);
}

$tables   = $count("SELECT COUNT(*) FROM information_schema.TABLES   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'");
$views    = $count('SELECT COUNT(*) FROM information_schema.VIEWS    WHERE TABLE_SCHEMA = DATABASE()');
$funcs    = $count("SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_TYPE = 'FUNCTION'");
$triggers = $count('SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()');
$add('Tabele w bazie (oczekiwane 12)',  $tables === 12,  (string)$tables);
$add('Widoki w bazie (6 = pełne, 0 = tryb zastępczy)', $views === 6 || $views === 0,
     $views === 0 ? '0 - hosting nie pozwala na CREATE VIEW, aplikacja używa zapytań zastępczych' : (string)$views);
$add('Funkcje SQL (oczekiwane 3)',      $funcs === 3 || $funcs === 0, $funcs === 0 ? '0 - brak uprawnień, logika w PHP' : (string)$funcs);
$procs = $count("SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_TYPE = 'PROCEDURE'");
$add('Procedury (oczekiwane 3)',         $procs === 3 || $procs === 0, $procs === 0 ? '0 - brak uprawnień, logika w PHP' : (string)$procs);
$add('Wyzwalacze (oczekiwane 6)',       $triggers === 6 || $triggers === 0, $triggers === 0 ? '0 - brak uprawnień, logika w PHP' : (string)$triggers);
$add('Użytkownicy testowi w bazie',     $count('SELECT COUNT(*) FROM users') >= 1, (string)$count('SELECT COUNT(*) FROM users'));

$mailOk = MAIL_MODE === 'smtp' ? (SMTP_HOST !== '' && SMTP_USER !== '') : true;
$add('Poczta: tryb ' . MAIL_MODE, $mailOk, MAIL_MODE === 'smtp' ? 'serwer ' . SMTP_HOST . ':' . SMTP_PORT : '');
$add('Adres aplikacji w mailach (APP_URL)', true, app_url());

$pageTitle = 'Diagnostyka serwera';
$activeNav = 'diag';
require __DIR__ . '/_header.php';
?>
<p class="muted">Strona dla administratora: sprawdza środowisko po wdrożeniu na serwer. Nie wyświetla haseł.</p>
<div class="table-wrap">
<table>
    <thead><tr><th>Sprawdzenie</th><th>Wynik</th><th>Szczegóły</th></tr></thead>
    <tbody>
    <?php foreach ($checks as [$label, $ok, $detail]): ?>
        <tr>
            <td><?= e($label) ?></td>
            <td><span class="badge badge-<?= $ok ? 'on' : 'cancelled' ?>"><?= $ok ? 'OK' : 'BŁĄD' ?></span></td>
            <td><?= e($detail) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<p class="muted">Jeśli widoki, funkcje lub wyzwalacze mają wartość 0, hosting nie pozwolił ich utworzyć. Aplikacja działa bez funkcji i wyzwalaczy (kontrole są też w PHP), ale zaimportuj plik 02 jeszcze raz albo opisz to w dokumentacji.</p>

<form class="card form-narrow" method="post">
    <?= csrf_field() ?>
    <p>Wyślij testową wiadomość na adres <strong><?= e($admin['email']) ?></strong>.</p>
    <button class="btn" type="submit">Wyślij testowy e-mail</button>
</form>
<?php require __DIR__ . '/_footer.php'; ?>
