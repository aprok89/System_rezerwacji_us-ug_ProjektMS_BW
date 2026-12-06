<?php
require __DIR__ . '/_init.php';
require_once __DIR__ . '/../includes/booking.php';

/*
 * Strona demonstracyjna dla nauczyciela (tylko administrator): pokazuje, które obiekty SQL istnieją,
 * gdzie są używane w aplikacji, i pozwala je uruchomić. Demonstracje nie zostawiają śmieci w bazie:
 * operacje testowe są wycofywane (ROLLBACK), a jedyny zapis (rezerwacja testowa) jest od razu anulowany.
 */

$out = [];

function render_out(?array $o): void
{
    if (!$o) {
        return;
    }
    ?>
    <div class="alert alert-<?= $o['ok'] ? 'success' : 'error' ?>">
        <?php foreach ($o['lines'] as $line): ?><div><?= e($line) ?></div><?php endforeach; ?>
    </div>
    <?php
}

/** Pierwszy wolny termin (usługa + pracownik + data + godzina) w ciągu 30 dni. */
function demo_find_slot(PDO $pdo): ?array
{
    $ids = $pdo->query('SELECT id FROM services WHERE active = 1 ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $sid) {
        $svc = booking_get_service($pdo, (int)$sid);
        if (!$svc) {
            continue;
        }
        foreach (booking_get_employees($pdo, (int)$sid) as $emp) {
            for ($d = 1; $d <= 30; $d++) {
                $date  = date('Y-m-d', strtotime("+$d days"));
                $slots = booking_slots($pdo, (int)$emp['id'], (int)$svc['duration'], $date);
                if ($slots) {
                    return ['service' => $svc, 'employee' => $emp, 'date' => $date, 'time' => $slots[0]];
                }
            }
        }
    }
    return null;
}

$firstClient = (int)$pdo->query("SELECT id FROM users WHERE role = 'client' AND active = 1 ORDER BY id LIMIT 1")->fetchColumn();

/* ====================== uruchamianie demonstracji (POST) ====================== */
if (is_post()) {
    csrf_verify();
    $action = $_POST['action'] ?? '';
    $date   = is_string($_POST['date'] ?? null) ? trim($_POST['date']) : '';
    $time   = is_string($_POST['time'] ?? null) ? trim($_POST['time']) : '';
    $empId  = (int)($_POST['employee_id'] ?? 0);
    $svcId  = (int)($_POST['service_id'] ?? 0);

    try {
        switch ($action) {
            case 'fn_price':
                if (db_object_exists('FUNCTION', 'fn_service_price')) {
                    $st  = $pdo->prepare('SELECT fn_service_price(?)');
                    $src = 'funkcja SQL fn_service_price';
                } else {
                    $st  = $pdo->prepare('SELECT price FROM services WHERE id = ? AND active = 1');
                    $src = 'zapytanie zastępcze (baza bez funkcji)';
                }
                $st->execute([$svcId]);
                $v = $st->fetchColumn();
                $out['fn_price'] = ['ok' => true, 'lines' => [
                    "Cena usługi #$svcId: " . ($v === false || $v === null ? 'brak (usługa nieaktywna lub nie istnieje)' : number_format((float)$v, 2, ',', ' ') . ' zł'),
                    "Źródło wyniku: $src",
                ]];
                break;

            case 'fn_avail':
                if (!valid_date($date) || !valid_time($time)) {
                    $out['fn_avail'] = ['ok' => false, 'lines' => ['Podaj poprawną datę i godzinę.']];
                    break;
                }
                [$phpErr] = booking_validate($pdo, $svcId, $empId, $date, $time);
                if (db_object_exists('FUNCTION', 'fn_employee_available')) {
                    $st = $pdo->prepare('SELECT fn_employee_available(?, ?, ?, ?)');
                    $st->execute([$empId, $svcId, $date, $time . ':00']);
                    $r = (int)$st->fetchColumn();
                    $src = 'funkcja SQL fn_employee_available';
                } else {
                    $r = $phpErr === null ? 1 : 0;
                    $src = 'booking_validate w PHP (baza bez funkcji)';
                }
                $out['fn_avail'] = ['ok' => true, 'lines' => [
                    "fn_employee_available(pracownik $empId, usługa $svcId, $date, $time) = $r (" . ($r === 1 ? 'termin możliwy' : 'termin niedostępny') . ')',
                    'Źródło wyniku: ' . $src,
                    'Kontrola w PHP (booking_validate): ' . ($phpErr ?? 'OK, termin wolny'),
                ]];
                break;

            case 'fn_revenue':
                $y = (int)($_POST['year'] ?? date('Y'));
                $m = (int)($_POST['month'] ?? date('n'));
                if (db_object_exists('FUNCTION', 'fn_month_revenue')) {
                    $st  = $pdo->prepare('SELECT fn_month_revenue(?, ?)');
                    $src = 'funkcja SQL fn_month_revenue';
                } else {
                    $st  = $pdo->prepare("SELECT COALESCE(SUM(s.price), 0) FROM reservations r JOIN services s ON s.id = r.service_id
                                          WHERE r.status = 'zrealizowana' AND YEAR(r.reservation_date) = ? AND MONTH(r.reservation_date) = ?");
                    $src = 'zapytanie zastępcze (baza bez funkcji)';
                }
                $st->execute([$y, $m]);
                $out['fn_revenue'] = ['ok' => true, 'lines' => [
                    "Przychód $m/$y: " . number_format((float)$st->fetchColumn(), 2, ',', ' ') . ' zł',
                    "Źródło wyniku: $src",
                ]];
                break;

            case 'trg_overlap':
                $st = $pdo->prepare('SELECT duration FROM services WHERE id = ?');
                $st->execute([$svcId]);
                $dur = (int)$st->fetchColumn();
                if (!$dur || !valid_date($date) || !valid_time($time)) {
                    $out['trg_overlap'] = ['ok' => false, 'lines' => ['Podaj poprawną usługę, datę i godzinę.']];
                    break;
                }
                $end = min_to_time(time_to_min($time) + $dur) . ':00';
                [$phpErr] = booking_validate($pdo, $svcId, $empId, $date, $time);
                $lines = ["Próba dodania rezerwacji: pracownik #$empId, usługa #$svcId, $date $time",
                          'Walidacja PHP: ' . ($phpErr ?? 'OK (termin wolny)')];
                try {
                    $pdo->beginTransaction();
                    $pdo->prepare("INSERT INTO reservations (user_id, employee_id, service_id, reservation_date, start_time, end_time, status, comment)
                                   VALUES (?, ?, ?, ?, ?, ?, 'oczekująca', 'DEMO')")
                        ->execute([$firstClient, $empId, $svcId, $date, $time . ':00', $end]);
                    $lines[] = 'Baza przyjęła wiersz (żaden wyzwalacz nie zgłosił sprzeciwu). Zmianę wycofano (ROLLBACK), nic nie zapisano.';
                } catch (PDOException $ex) {
                    $lines[] = $ex->getCode() === '45000'
                        ? 'Wyzwalacz bazy ZABLOKOWAŁ zapis: ' . ($ex->errorInfo[2] ?? '')
                        : 'Baza odrzuciła zapis (kod ' . $ex->getCode() . ').';
                } finally {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                }
                $out['trg_overlap'] = ['ok' => true, 'lines' => $lines];
                break;

            case 'trg_history':
                $rid = (int)($_POST['reservation_id'] ?? 0);
                $st = $pdo->prepare('SELECT status FROM reservations WHERE id = ?');
                $st->execute([$rid]);
                $cur = $st->fetchColumn();
                if ($cur === false) {
                    $out['trg_history'] = ['ok' => false, 'lines' => ['Nie znaleziono rezerwacji.']];
                    break;
                }
                $new = $cur === 'potwierdzona' ? 'oczekująca' : 'potwierdzona';
                $count = function () use ($pdo, $rid): int {
                    $c = $pdo->prepare('SELECT COUNT(*) FROM reservation_status_history WHERE reservation_id = ?');
                    $c->execute([$rid]);
                    return (int)$c->fetchColumn();
                };
                $lines = ["Rezerwacja #$rid: zmiana statusu $cur → $new (w transakcji, potem ROLLBACK)"];
                try {
                    $before = $count();
                    $pdo->beginTransaction();
                    $pdo->prepare('UPDATE reservations SET status = ? WHERE id = ?')->execute([$new, $rid]);
                    $after = $count();
                    $lines[] = "Wpisów w historii: przed = $before, po UPDATE = $after";
                    $lines[] = $after > $before
                        ? 'Wyzwalacz trg_reservations_after_update automatycznie dopisał wiersz do historii.'
                        : 'Brak wyzwalacza: w aplikacji historię dopisuje PHP (reservation_history_record).';
                } catch (PDOException $ex) {
                    $lines[] = $ex->getCode() === '45000'
                        ? 'Wyzwalacz bazy zablokował zmianę: ' . ($ex->errorInfo[2] ?? '')
                        : 'Baza odrzuciła zmianę (kod ' . $ex->getCode() . ').';
                } finally {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                }
                $lines[] = 'Zmiana została wycofana, dane pozostały bez zmian.';
                $out['trg_history'] = ['ok' => true, 'lines' => $lines];
                break;

            case 'trg_admin':
                $active = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND active = 1")->fetchColumn();
                $lines = ["Aktywnych administratorów: $active. Próba wyłączenia wszystkich naraz (w transakcji, potem ROLLBACK)."];
                try {
                    $pdo->beginTransaction();
                    $pdo->exec("UPDATE users SET active = 0 WHERE role = 'admin'");
                    $lines[] = 'Baza wykonała zmianę (brak wyzwalacza ochronnego). Zmianę wycofano, konta pozostały aktywne.';
                } catch (PDOException $ex) {
                    $lines[] = $ex->getCode() === '45002'
                        ? 'Wyzwalacz bazy ZABLOKOWAŁ operację: ' . ($ex->errorInfo[2] ?? '')
                        : 'Baza odrzuciła zmianę (kod ' . $ex->getCode() . ').';
                } finally {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                }
                $out['trg_admin'] = ['ok' => true, 'lines' => $lines];
                break;

            case 'proc_flow':
                $slot = demo_find_slot($pdo);
                if (!$slot || !$firstClient) {
                    $out['proc_flow'] = ['ok' => false, 'lines' => ['Nie znaleziono wolnego terminu lub konta klienta do demonstracji.']];
                    break;
                }
                $createWith = db_object_exists('PROCEDURE', 'sp_create_reservation') ? 'procedura SQL sp_create_reservation' : 'transakcja w PHP (booking_create)';
                [$ok, $msg, $rid] = booking_create($pdo, $firstClient, (int)$slot['service']['id'], (int)$slot['employee']['id'],
                                                   $slot['date'], $slot['time'], 'DEMO - rezerwacja testowa');
                $lines = ["Termin: {$slot['service']['name']}, {$slot['employee']['name']} {$slot['employee']['surname']}, {$slot['date']} {$slot['time']}",
                          "Tworzenie rezerwacji: $createWith"];
                if (!$ok) {
                    $lines[] = 'Nie udało się: ' . $msg;
                    $out['proc_flow'] = ['ok' => false, 'lines' => $lines];
                    break;
                }
                $lines[] = "Utworzono rezerwację #$rid ze statusem oczekująca.";
                $cancelWith = db_object_exists('PROCEDURE', 'sp_cancel_reservation') ? 'procedura SQL sp_cancel_reservation' : 'transakcja w PHP (reservation_change_status)';
                $changed = reservation_change_status($pdo, (int)$rid, 'oczekująca', 'anulowana', (int)$admin['id']);
                $lines[] = "Anulowanie: $cancelWith" . ($changed ? '' : ' (status zdążył się zmienić)');
                $h = $pdo->prepare('SELECT old_status, new_status, changed_by FROM reservation_status_history WHERE reservation_id = ? ORDER BY id');
                $h->execute([$rid]);
                foreach ($h->fetchAll() as $row) {
                    $lines[] = 'Historia: ' . ($row['old_status'] ?? '(nowa)') . ' → ' . $row['new_status']
                             . ' (autor: ' . ($row['changed_by'] !== null ? 'użytkownik #' . $row['changed_by'] : 'system') . ')';
                }
                log_admin('Demonstracja SQL: utworzono i anulowano testową rezerwację #' . $rid, 'reservations', (int)$rid);
                $out['proc_flow'] = ['ok' => true, 'lines' => $lines];
                break;

            case 'tx_demo':
                $name = 'DEMO_TX_' . bin2hex(random_bytes(3));
                $count = fn(): int => (int)$pdo->query('SELECT COUNT(*) FROM service_categories')->fetchColumn();
                $before = $count();
                $pdo->beginTransaction();
                $pdo->prepare('INSERT INTO service_categories (name, description) VALUES (?, ?)')->execute([$name, 'demo']);
                $inside = $count();
                $pdo->rollBack();
                $after = $count();
                $out['tx_demo'] = ['ok' => $before === $after, 'lines' => [
                    "START TRANSACTION → INSERT kategorii „{$name}”",
                    "Liczba kategorii: przed = $before, w transakcji = $inside, po ROLLBACK = $after",
                    'ROLLBACK cofnął zmianę: transakcja jest „wszystko albo nic”.',
                ]];
                break;
        }
    } catch (PDOException $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('demo_sql: ' . $ex->getMessage());
        $out[$action] = ['ok' => false, 'lines' => ['Wystąpił błąd bazy danych (szczegóły w logu serwera).']];
    }
}

/* ====================== dane do wyświetlenia ====================== */
$sample = $pdo->query("SELECT employee_id, service_id, reservation_date, start_time FROM reservations
                       WHERE status <> 'anulowana' ORDER BY id DESC LIMIT 1")->fetch() ?: null;
$services  = $pdo->query('SELECT id, name FROM services ORDER BY name')->fetchAll();
$employees = $pdo->query('SELECT employee_id AS id, CONCAT(name, " ", surname) AS full_name FROM ' . db_view('v_employees') . ' v ORDER BY surname, name')->fetchAll();
$recent    = $pdo->query('SELECT id, reservation_date, start_time, status FROM reservations ORDER BY id DESC LIMIT 20')->fetchAll();

$fetchNames = function (string $sql, string $key) use ($pdo): array {
    try {
        return array_column($pdo->query($sql)->fetchAll(), $key);
    } catch (PDOException $ex) {
        return [];
    }
};
$existingViews = $fetchNames('SELECT TABLE_NAME AS n FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE()', 'n');

$objects = [
    ['WIDOK', 'v_active_services', 'public/uslugi.php (oferta, filtry kategorii, dostępności i daty)'],
    ['WIDOK', 'v_employees', 'admin/reservations.php i admin/calendar.php (listy pracowników)'],
    ['WIDOK', 'v_reservation_details', 'listy rezerwacji: admin, klient, pracownik, kalendarz, mail z potwierdzeniem'],
    ['WIDOK', 'v_monthly_revenue', 'admin/raporty.php (przychód miesięczny)'],
    ['WIDOK', 'v_dashboard_stats', 'admin/index.php (liczniki dashboardu)'],
    ['WIDOK', 'v_daily_load', 'admin/calendar.php (obłożenie dni)'],
    ['FUNKCJA', 'fn_service_price', 'dostępna w bazie; aplikacja pobiera cenę z tabeli services (demo poniżej)'],
    ['FUNKCJA', 'fn_employee_available', 'includes/booking.php (booking_validate), procedura sp_create_reservation'],
    ['FUNKCJA', 'fn_month_revenue', 'admin/raporty.php'],
    ['WYZWALACZ', 'trg_reservations_before_insert', 'każda nowa rezerwacja (kolizje, godziny pracy, urlopy, usługa pracownika)'],
    ['WYZWALACZ', 'trg_reservations_before_update', 'przywracanie anulowanej rezerwacji, zmiana terminu'],
    ['WYZWALACZ', 'trg_reservations_after_insert', 'automatyczna historia statusów (nowa rezerwacja)'],
    ['WYZWALACZ', 'trg_reservations_after_update', 'automatyczna historia statusów (zmiana statusu)'],
    ['WYZWALACZ', 'trg_users_protect_last_admin_update', 'admin/users.php (ochrona ostatniego administratora)'],
    ['WYZWALACZ', 'trg_users_protect_last_admin_delete', 'admin/users.php (ochrona ostatniego administratora)'],
    ['PROCEDURA', 'sp_create_reservation', 'includes/booking.php (zapis rezerwacji klienta)'],
    ['PROCEDURA', 'sp_change_reservation_status', 'zmiana statusu: panel admina i pracownika'],
    ['PROCEDURA', 'sp_cancel_reservation', 'anulowanie rezerwacji: klient, panel admina i pracownika'],
];
$typeMap = ['FUNKCJA' => 'FUNCTION', 'WYZWALACZ' => 'TRIGGER', 'PROCEDURA' => 'PROCEDURE'];

$exists = function (array $o) use ($existingViews, $typeMap): bool {
    return $o[0] === 'WIDOK' ? in_array($o[1], $existingViews, true) : db_object_exists($typeMap[$o[0]], $o[1]);
};

// definicje (information_schema) - pokazywane po rozwinięciu
$defs = [];
try {
    foreach ($pdo->query('SELECT TABLE_NAME AS n, VIEW_DEFINITION AS d FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE()')->fetchAll() as $r) {
        $defs[$r['n']] = (string)$r['d'];
    }
    foreach ($pdo->query('SELECT ROUTINE_NAME AS n, ROUTINE_DEFINITION AS d FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE()')->fetchAll() as $r) {
        $defs[$r['n']] = (string)$r['d'];
    }
    foreach ($pdo->query('SELECT TRIGGER_NAME AS n, ACTION_TIMING AS t, EVENT_MANIPULATION AS ev, EVENT_OBJECT_TABLE AS tb, ACTION_STATEMENT AS d
                          FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()')->fetchAll() as $r) {
        $defs[$r['n']] = "-- {$r['t']} {$r['ev']} ON {$r['tb']}\n" . $r['d'];
    }
} catch (PDOException $ex) {
    // brak uprawnień do podglądu definicji - tabela pokaże tylko status
}

$sampleEmp  = $sample['employee_id'] ?? ($employees[0]['id'] ?? 1);
$sampleSvc  = $sample['service_id'] ?? ($services[0]['id'] ?? 1);
$sampleDate = $sample['reservation_date'] ?? date('Y-m-d', strtotime('+1 day'));
$sampleTime = substr($sample['start_time'] ?? '10:00:00', 0, 5);

$pageTitle = 'Demonstracja obiektów SQL';
$activeNav = 'demo';
require __DIR__ . '/_header.php';

$employeeSelect = function (string $name = 'employee_id') use ($employees, $sampleEmp): void {
    echo '<select name="' . e($name) . '">';
    foreach ($employees as $emp) {
        echo '<option value="' . (int)$emp['id'] . '"' . ((int)$emp['id'] === (int)$sampleEmp ? ' selected' : '') . '>' . e($emp['full_name']) . '</option>';
    }
    echo '</select>';
};
$serviceSelect = function (string $name = 'service_id') use ($services, $sampleSvc): void {
    echo '<select name="' . e($name) . '">';
    foreach ($services as $s) {
        echo '<option value="' . (int)$s['id'] . '"' . ((int)$s['id'] === (int)$sampleSvc ? ' selected' : '') . '>' . e($s['name']) . '</option>';
    }
    echo '</select>';
};
?>
<p class="muted">Strona dla nauczyciela: pokazuje widoki, funkcje, wyzwalacze, procedury i transakcje oraz miejsca ich użycia w aplikacji.
Demonstracje są bezpieczne: operacje testowe są wycofywane (ROLLBACK), a rezerwacja testowa jest od razu anulowana.
Jeśli hosting nie pozwolił utworzyć danego obiektu, aplikacja używa zamiennika w PHP i strona to pokazuje.</p>

<h2>1. Obiekty bazy i ich użycie w aplikacji</h2>
<div class="table-wrap">
<table>
    <thead><tr><th>Typ</th><th>Nazwa</th><th>Stan w bazie</th><th>Gdzie w aplikacji</th></tr></thead>
    <tbody>
    <?php foreach ($objects as $o): $ok = $exists($o); ?>
        <tr>
            <td><?= e($o[0]) ?></td>
            <td>
                <strong><?= e($o[1]) ?></strong>
                <?php if (isset($defs[$o[1]])): ?>
                    <details><summary class="muted">Pokaż definicję</summary><pre class="code"><?= e($defs[$o[1]]) ?></pre></details>
                <?php endif; ?>
            </td>
            <td><span class="badge badge-<?= $ok ? 'on' : 'off' ?>"><?= $ok ? 'istnieje' : 'brak (zamiennik w PHP)' ?></span></td>
            <td><?= e($o[2]) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>

<h2>2. Widoki: podgląd danych (do 5 wierszy)</h2>
<?php foreach (array_filter($objects, fn($o) => $o[0] === 'WIDOK') as $o): ?>
    <?php
    $src = in_array($o[1], $existingViews, true) ? 'widok SQL' : 'zapytanie zastępcze';
    $rows = [];
    try {
        $rows = $pdo->query('SELECT * FROM ' . db_view($o[1]) . ' v LIMIT 5')->fetchAll();
    } catch (PDOException $ex) {
        error_log('demo_sql view: ' . $ex->getMessage());
    }
    ?>
    <h3><?= e($o[1]) ?> <span class="muted">(<?= e($src) ?>)</span></h3>
    <div class="table-wrap">
    <table>
        <?php if ($rows): ?>
            <thead><tr><?php foreach (array_keys($rows[0]) as $col): ?><th><?= e($col) ?></th><?php endforeach; ?></tr></thead>
            <tbody>
            <?php foreach ($rows as $row): ?>
                <tr><?php foreach ($row as $val): ?><td><?= e($val ?? '') ?></td><?php endforeach; ?></tr>
            <?php endforeach; ?>
            </tbody>
        <?php else: ?>
            <tbody><tr><td class="empty">Brak danych.</td></tr></tbody>
        <?php endif; ?>
    </table>
    </div>
<?php endforeach; ?>

<h2>3. Funkcje SQL</h2>
<div class="card">
    <h3>fn_service_price(id usługi)</h3>
    <form method="post" class="filters">
        <?= csrf_field() ?><input type="hidden" name="action" value="fn_price">
        <label>Usługa <?php $serviceSelect(); ?></label>
        <button class="btn" type="submit">Uruchom</button>
    </form>
    <?php render_out($out['fn_price'] ?? null); ?>
</div>
<div class="card">
    <h3>fn_employee_available(pracownik, usługa, data, godzina)</h3>
    <form method="post" class="filters">
        <?= csrf_field() ?><input type="hidden" name="action" value="fn_avail">
        <label>Pracownik <?php $employeeSelect(); ?></label>
        <label>Usługa <?php $serviceSelect(); ?></label>
        <label>Data <input type="date" name="date" value="<?= e($sampleDate) ?>"></label>
        <label>Godzina <input type="time" name="time" value="<?= e($sampleTime) ?>"></label>
        <button class="btn" type="submit">Uruchom</button>
    </form>
    <p class="muted">Domyślnie wpisany jest termin istniejącej rezerwacji, więc wynik powinien być 0 (zajęty). Zmień godzinę, aby zobaczyć 1.</p>
    <?php render_out($out['fn_avail'] ?? null); ?>
</div>
<div class="card">
    <h3>fn_month_revenue(rok, miesiąc)</h3>
    <form method="post" class="filters">
        <?= csrf_field() ?><input type="hidden" name="action" value="fn_revenue">
        <label>Rok <input type="number" name="year" min="2000" max="2100" value="<?= (int)date('Y') ?>"></label>
        <label>Miesiąc <input type="number" name="month" min="1" max="12" value="<?= (int)date('n') ?>"></label>
        <button class="btn" type="submit">Uruchom</button>
    </form>
    <?php render_out($out['fn_revenue'] ?? null); ?>
</div>

<h2>4. Wyzwalacze</h2>
<div class="card">
    <h3>Kolizja terminów (trg_reservations_before_insert)</h3>
    <form method="post" class="filters">
        <?= csrf_field() ?><input type="hidden" name="action" value="trg_overlap">
        <label>Pracownik <?php $employeeSelect(); ?></label>
        <label>Usługa <?php $serviceSelect(); ?></label>
        <label>Data <input type="date" name="date" value="<?= e($sampleDate) ?>"></label>
        <label>Godzina <input type="time" name="time" value="<?= e($sampleTime) ?>"></label>
        <button class="btn" type="submit">Spróbuj dodać rezerwację</button>
    </form>
    <p class="muted">Domyślnie ten sam termin co istniejąca rezerwacja: wyzwalacz powinien zablokować zapis. Operacja jest wycofywana.</p>
    <?php render_out($out['trg_overlap'] ?? null); ?>
</div>
<div class="card">
    <h3>Automatyczna historia statusów (trg_reservations_after_update)</h3>
    <form method="post" class="filters">
        <?= csrf_field() ?><input type="hidden" name="action" value="trg_history">
        <label>Rezerwacja
            <select name="reservation_id">
                <?php foreach ($recent as $r): ?>
                    <option value="<?= (int)$r['id'] ?>">#<?= (int)$r['id'] ?> – <?= e($r['reservation_date']) ?> <?= e(substr($r['start_time'], 0, 5)) ?> (<?= e($r['status']) ?>)</option>
                <?php endforeach; ?>
            </select>
        </label>
        <button class="btn" type="submit">Zmień status i sprawdź historię</button>
    </form>
    <?php render_out($out['trg_history'] ?? null); ?>
</div>
<div class="card">
    <h3>Ochrona ostatniego administratora (trg_users_protect_last_admin_update)</h3>
    <form method="post" class="filters" data-confirm="Uruchomić test? Operacja zostanie wycofana (ROLLBACK).">
        <?= csrf_field() ?><input type="hidden" name="action" value="trg_admin">
        <button class="btn" type="submit">Spróbuj wyłączyć wszystkich administratorów</button>
    </form>
    <?php render_out($out['trg_admin'] ?? null); ?>
</div>

<h2>5. Procedury składowane i transakcje</h2>
<div class="card">
    <h3>Utworzenie i anulowanie rezerwacji (sp_create_reservation, sp_cancel_reservation)</h3>
    <form method="post" class="filters" data-confirm="Zostanie utworzona testowa rezerwacja i od razu anulowana. Kontynuować?">
        <?= csrf_field() ?><input type="hidden" name="action" value="proc_flow">
        <button class="btn" type="submit">Utwórz i anuluj rezerwację testową</button>
    </form>
    <p class="muted">System znajduje pierwszy wolny termin, tworzy rezerwację na koncie pierwszego klienta, anuluje ją i pokazuje historię statusów z autorem zmiany.</p>
    <?php render_out($out['proc_flow'] ?? null); ?>
</div>
<div class="card">
    <h3>Transakcja z ROLLBACK</h3>
    <form method="post" class="filters">
        <?= csrf_field() ?><input type="hidden" name="action" value="tx_demo">
        <button class="btn" type="submit">Uruchom transakcję testową</button>
    </form>
    <?php render_out($out['tx_demo'] ?? null); ?>
</div>
<?php require __DIR__ . '/_footer.php'; ?>
