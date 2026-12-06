<?php
require __DIR__ . '/_init.php';

$monthNames = [1 => 'Styczeń', 2 => 'Luty', 3 => 'Marzec', 4 => 'Kwiecień', 5 => 'Maj', 6 => 'Czerwiec',
               7 => 'Lipiec', 8 => 'Sierpień', 9 => 'Wrzesień', 10 => 'Październik', 11 => 'Listopad', 12 => 'Grudzień'];

// Przychód miesięczny z widoku v_monthly_revenue (tylko wizyty zrealizowane).
$monthly = $pdo->query(
    'SELECT year_no, month_no, completed_visits, revenue FROM ' . db_view('v_monthly_revenue') . ' v
     ORDER BY year_no DESC, month_no DESC')->fetchAll();

// Wybrany miesiąc: funkcja SQL fn_month_revenue (gdy istnieje) albo to samo zapytanie w PHP.
$year  = (int)($_GET['year'] ?? date('Y'));
$month = (int)($_GET['month'] ?? date('n'));
if ($year < 2000 || $year > 2100) {
    $year = (int)date('Y');
}
if ($month < 1 || $month > 12) {
    $month = (int)date('n');
}

if (db_object_exists('FUNCTION', 'fn_month_revenue')) {
    $st = $pdo->prepare('SELECT fn_month_revenue(?, ?)');
    $source = 'funkcja SQL fn_month_revenue';
} else {
    $st = $pdo->prepare("SELECT COALESCE(SUM(s.price), 0) FROM reservations r JOIN services s ON s.id = r.service_id
                         WHERE r.status = 'zrealizowana' AND YEAR(r.reservation_date) = ? AND MONTH(r.reservation_date) = ?");
    $source = 'zapytanie zastępcze (baza bez funkcji)';
}
$st->execute([$year, $month]);
$revenue = (float)$st->fetchColumn();

$pageTitle = 'Raporty';
$activeNav = 'reports';
require __DIR__ . '/_header.php';
?>
<form class="card filters" method="get">
    <label>Rok <input type="number" name="year" min="2000" max="2100" value="<?= $year ?>"></label>
    <label>Miesiąc
        <select name="month">
            <?php foreach ($monthNames as $n => $label): ?>
                <option value="<?= $n ?>"<?= $month === $n ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <button class="btn" type="submit">Pokaż przychód</button>
</form>

<div class="stats">
    <div class="stat">
        <div class="num"><?= number_format($revenue, 2, ',', ' ') ?> zł</div>
        <div class="lbl">Przychód: <?= e($monthNames[$month] . ' ' . $year) ?> (<?= e($source) ?>)</div>
    </div>
</div>

<h2>Przychód miesięczny (wizyty zrealizowane)</h2>
<div class="table-wrap">
<table>
    <thead><tr><th>Miesiąc</th><th>Zrealizowane wizyty</th><th>Przychód</th></tr></thead>
    <tbody>
    <?php if (!$monthly): ?><tr><td colspan="3" class="empty">Brak zrealizowanych wizyt.</td></tr><?php endif; ?>
    <?php foreach ($monthly as $m): ?>
        <tr>
            <td><?= e($monthNames[(int)$m['month_no']] . ' ' . $m['year_no']) ?></td>
            <td><?= (int)$m['completed_visits'] ?></td>
            <td><?= number_format((float)$m['revenue'], 2, ',', ' ') ?> zł</td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php require __DIR__ . '/_footer.php'; ?>
