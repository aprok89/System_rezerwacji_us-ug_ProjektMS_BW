<?php
require __DIR__ . '/_init.php';

// ---- parametry: miesiąc, pracownik, wybrany dzień ----
$monthParam = is_string($_GET['month'] ?? null) ? $_GET['month'] : date('Y-m');
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $monthParam)) {
    $monthParam = date('Y-m');
}
[$cy, $cm] = array_map('intval', explode('-', $monthParam));
$employeeId = (int)($_GET['employee'] ?? 0);
$day = is_string($_GET['day'] ?? null) ? $_GET['day'] : '';
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || strtotime($day) === false) {
    $day = '';
}

$daysInMonth = (int)date('t', mktime(0, 0, 0, $cm, 1, $cy));
$from = sprintf('%04d-%02d-01', $cy, $cm);
$to   = sprintf('%04d-%02d-%02d', $cy, $cm, $daysInMonth);

// widok v_daily_load: liczba (aktywnych) rezerwacji w danym dniu
$sql = 'SELECT reservation_date, SUM(total) AS total FROM ' . db_view('v_daily_load') . ' v WHERE reservation_date BETWEEN ? AND ?';
$params = [$from, $to];
if ($employeeId > 0) {
    $sql .= ' AND employee_id = ?';
    $params[] = $employeeId;
}
$st = $pdo->prepare($sql . ' GROUP BY reservation_date');
$st->execute($params);
$load = [];
foreach ($st->fetchAll() as $r) {
    $load[(int)date('j', strtotime($r['reservation_date']))] = (int)$r['total'];
}

$employees = $pdo->query('SELECT employee_id AS id, CONCAT(name, " ", surname) AS full_name FROM ' . db_view('v_employees') . ' v ORDER BY surname, name')->fetchAll();

// lista wizyt wybranego dnia (widok v_reservation_details)
$dayRows = [];
if ($day !== '') {
    $sql = 'SELECT reservation_id, start_time, end_time, client_name, service_name, employee_name, status
            FROM ' . db_view('v_reservation_details') . ' v WHERE reservation_date = ?';
    $params = [$day];
    if ($employeeId > 0) {
        $sql .= ' AND employee_id = ?';
        $params[] = $employeeId;
    }
    $st = $pdo->prepare($sql . ' ORDER BY start_time');
    $st->execute($params);
    $dayRows = $st->fetchAll();
}

$monthNames = [1 => 'Styczeń', 2 => 'Luty', 3 => 'Marzec', 4 => 'Kwiecień', 5 => 'Maj', 6 => 'Czerwiec',
               7 => 'Lipiec', 8 => 'Sierpień', 9 => 'Wrzesień', 10 => 'Październik', 11 => 'Listopad', 12 => 'Grudzień'];
$firstDow  = (int)date('N', mktime(0, 0, 0, $cm, 1, $cy));
$prevMonth = date('Y-m', mktime(0, 0, 0, $cm - 1, 1, $cy));
$nextMonth = date('Y-m', mktime(0, 0, 0, $cm + 1, 1, $cy));
$url = fn(array $extra) => '?' . http_build_query(array_filter(
    array_merge(['month' => $monthParam, 'employee' => $employeeId ?: null], $extra), fn($v) => $v !== null && $v !== ''));

$pageTitle = 'Kalendarz rezerwacji';
$activeNav = 'calendar';
require __DIR__ . '/_header.php';
?>
<form class="card filters" method="get">
    <input type="hidden" name="month" value="<?= e($monthParam) ?>">
    <label>Pracownik
        <select name="employee">
            <option value="0">Wszyscy</option>
            <?php foreach ($employees as $emp): ?>
                <option value="<?= (int)$emp['id'] ?>"<?= $employeeId === (int)$emp['id'] ? ' selected' : '' ?>><?= e($emp['full_name']) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <button class="btn" type="submit">Pokaż</button>
</form>

<div class="card">
    <div class="cal-nav">
        <a class="btn btn-sm btn-light" href="<?= e($url(['month' => $prevMonth])) ?>">&laquo; Poprzedni</a>
        <strong><?= e($monthNames[$cm] . ' ' . $cy) ?></strong>
        <a class="btn btn-sm btn-light" href="<?= e($url(['month' => $nextMonth])) ?>">Następny &raquo;</a>
    </div>
    <div class="calendar">
        <?php foreach (['Pn', 'Wt', 'Śr', 'Cz', 'Pt', 'So', 'Nd'] as $h): ?><div class="cal-head"><?= e($h) ?></div><?php endforeach; ?>
        <?php for ($i = 1; $i < $firstDow; $i++): ?><div class="cal-empty"></div><?php endfor; ?>
        <?php for ($d = 1; $d <= $daysInMonth; $d++): ?>
            <?php
            $dateStr = sprintf('%04d-%02d-%02d', $cy, $cm, $d);
            $cnt = $load[$d] ?? 0;
            $cls = 'cal-day ' . ($cnt > 0 ? 'has' : 'off') . ($dateStr === date('Y-m-d') ? ' today' : '');
            ?>
            <a class="<?= e($cls) ?>" href="<?= e($url(['day' => $dateStr])) ?>">
                <span class="n"><?= $d ?></span>
                <?php if ($cnt > 0): ?><span class="c"><?= $cnt ?> wiz.</span><?php endif; ?>
            </a>
        <?php endfor; ?>
    </div>
    <p class="muted">Niebieskie dni mają rezerwacje (bez anulowanych). Kliknij dzień, aby zobaczyć wizyty.</p>
</div>

<?php if ($day !== ''): ?>
    <h2>Wizyty: <?= e(date('d.m.Y', strtotime($day))) ?></h2>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Godzina</th><th>Klient</th><th>Usługa</th><th>Pracownik</th><th>Status</th><th></th></tr></thead>
        <tbody>
        <?php if (!$dayRows): ?><tr><td colspan="6" class="empty">Brak wizyt tego dnia.</td></tr><?php endif; ?>
        <?php foreach ($dayRows as $r): ?>
            <tr>
                <td><?= e(substr($r['start_time'], 0, 5)) ?>-<?= e(substr($r['end_time'], 0, 5)) ?></td>
                <td><?= e($r['client_name']) ?></td>
                <td><?= e($r['service_name']) ?></td>
                <td><?= e($r['employee_name']) ?></td>
                <td><?= status_badge($r['status']) ?></td>
                <td><a class="btn btn-sm btn-light" href="reservation_view.php?id=<?= (int)$r['reservation_id'] ?>">Szczegóły</a></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
<?php endif; ?>
<?php require __DIR__ . '/_footer.php'; ?>
