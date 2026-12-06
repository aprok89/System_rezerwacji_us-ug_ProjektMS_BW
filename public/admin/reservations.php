<?php
require __DIR__ . '/_init.php';

// ---- filtry (GET) ----
$dateFrom = $_GET['date_from'] ?? '';
$dateTo   = $_GET['date_to'] ?? '';
$status   = $_GET['status'] ?? '';
$employee = (int)($_GET['employee'] ?? 0);
$q        = trim($_GET['q'] ?? '');

$validDate = fn(string $d) => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false;
if (!$validDate($dateFrom)) $dateFrom = '';
if (!$validDate($dateTo))   $dateTo = '';
if (!isset(RESERVATION_STATUSES[$status])) $status = '';

$where = []; $params = [];
if ($dateFrom !== '') { $where[] = 'v.reservation_date >= ?'; $params[] = $dateFrom; }
if ($dateTo !== '')   { $where[] = 'v.reservation_date <= ?'; $params[] = $dateTo; }
if ($status !== '')   { $where[] = 'v.status = ?';            $params[] = $status; }
if ($employee > 0)    { $where[] = 'v.employee_id = ?';       $params[] = $employee; }
if ($q !== '') {
    $where[] = '(v.client_name LIKE ? OR v.client_email LIKE ? OR v.service_name LIKE ?)';
    array_push($params, "%$q%", "%$q%", "%$q%");
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

// Widok v_reservation_details zastępuje czteroczłonowe złączenie JOIN w każdym zapytaniu.
$perPage = 15;
$st = $pdo->prepare("SELECT COUNT(*) FROM " . db_view('v_reservation_details') . " v $whereSql");
$st->execute($params);
[$page, $pages, $offset] = paginate((int)$st->fetchColumn(), $perPage, (int)($_GET['page'] ?? 1));

$rows = fetch_page($pdo,
    "SELECT v.reservation_id AS id, v.reservation_date, v.start_time, v.end_time, v.status,
            v.service_name, v.price, v.client_name, v.employee_name
     FROM " . db_view('v_reservation_details') . " v $whereSql
     ORDER BY v.reservation_date DESC, v.start_time DESC",
    $params, $perPage, $offset);

$employees = $pdo->query('SELECT employee_id AS id, CONCAT(name, " ", surname) AS full_name FROM ' . db_view('v_employees') . ' v ORDER BY surname, name')->fetchAll();

$pageTitle = 'Rezerwacje';
$activeNav = 'reservations';
require __DIR__ . '/_header.php';
?>
<form class="card filters" method="get">
    <label>Od daty <input type="date" name="date_from" value="<?= e($dateFrom) ?>"></label>
    <label>Do daty <input type="date" name="date_to" value="<?= e($dateTo) ?>"></label>
    <label>Status
        <select name="status">
            <option value="">Wszystkie</option>
            <?php foreach (RESERVATION_STATUSES as $k => $label): ?>
                <option value="<?= e($k) ?>"<?= $status === $k ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label>Pracownik
        <select name="employee">
            <option value="0">Wszyscy</option>
            <?php foreach ($employees as $emp): ?>
                <option value="<?= (int)$emp['id'] ?>"<?= $employee === (int)$emp['id'] ? ' selected' : '' ?>><?= e($emp['full_name']) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label>Szukaj <input type="text" name="q" value="<?= e($q) ?>" placeholder="Klient lub usługa"></label>
    <button class="btn" type="submit">Filtruj</button>
    <a class="btn btn-light" href="reservations.php">Wyczyść</a>
</form>

<div class="table-wrap">
<table>
    <thead><tr><th>#</th><th>Data</th><th>Godzina</th><th>Klient</th><th>Usługa</th><th>Pracownik</th><th>Cena</th><th>Status</th><th></th></tr></thead>
    <tbody>
    <?php if (!$rows): ?><tr><td colspan="9" class="empty">Brak rezerwacji dla wybranych filtrów.</td></tr><?php endif; ?>
    <?php foreach ($rows as $r): ?>
        <tr>
            <td><?= (int)$r['id'] ?></td>
            <td><?= e($r['reservation_date']) ?></td>
            <td><?= e(substr($r['start_time'], 0, 5)) ?>-<?= e(substr($r['end_time'], 0, 5)) ?></td>
            <td><?= e($r['client_name']) ?></td>
            <td><?= e($r['service_name']) ?></td>
            <td><?= e($r['employee_name']) ?></td>
            <td><?= number_format((float)$r['price'], 2, ',', ' ') ?> zł</td>
            <td><?= status_badge($r['status']) ?></td>
            <td class="actions"><a class="btn btn-sm btn-light" href="reservation_view.php?id=<?= (int)$r['id'] ?>">Szczegóły</a></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?= pagination_links($page, $pages) ?>
<?php require __DIR__ . '/_footer.php'; ?>
