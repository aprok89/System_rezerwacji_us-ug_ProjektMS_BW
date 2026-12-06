<?php
require __DIR__ . '/_init.php';

$roleLabels = ['client' => 'Klient', 'employee' => 'Pracownik', 'admin' => 'Administrator'];

// ---- operacje POST: aktywność / usuwanie ----
if (is_post()) {
    csrf_verify();
    $id     = (int)($_POST['id'] ?? 0);
    $action = $_POST['action'] ?? '';

    $st = $pdo->prepare('SELECT id, name, surname, role, active FROM users WHERE id = ?');
    $st->execute([$id]);
    $target = $st->fetch();

    if (!$target) {
        flash('Nie znaleziono użytkownika.', 'error');
    } elseif ((int)$target['id'] === (int)$admin['id']) {
        flash('Własnego konta nie wyłączysz ani nie usuniesz z tej listy.', 'error');
    } elseif ($target['role'] === 'employee') {
        flash('Pracowników zarządzasz w zakładce Pracownicy.', 'error');
    } else {
        $who = $target['name'] . ' ' . $target['surname'];
        try {
            if ($action === 'toggle') {
                $pdo->prepare('UPDATE users SET active = 1 - active WHERE id = ?')->execute([$id]);
                log_admin('Zmieniono aktywność użytkownika: ' . $who, 'users', $id);
                flash('Zmieniono aktywność konta.');
            } elseif ($action === 'delete') {
                $st = $pdo->prepare('SELECT COUNT(*) FROM reservations WHERE user_id = ?');
                $st->execute([$id]);
                if ($target['role'] === 'admin' || (int)$st->fetchColumn() > 0) {
                    // administratora i klienta z historią rezerwacji tylko wyłączamy
                    $pdo->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$id]);
                    log_admin('Dezaktywowano użytkownika: ' . $who, 'users', $id);
                    flash('Konto ma powiązane dane, dlatego zostało tylko wyłączone.', 'error');
                } else {
                    $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
                    log_admin('Usunięto użytkownika: ' . $who, 'users', $id);
                    flash('Użytkownik został usunięty.');
                }
            }
        } catch (PDOException $ex) {
            // SQLSTATE 45002 pochodzi z wyzwalacza chroniącego ostatniego administratora
            if ($ex->getCode() === '45002') {
                flash('Nie można wyłączyć ani usunąć ostatniego aktywnego administratora.', 'error');
            } else {
                error_log($ex->getMessage());
                flash('Nie udało się wykonać operacji.', 'error');
            }
        }
    }
    redirect('users.php');
}

// ---- lista ----
$q    = trim($_GET['q'] ?? '');
$role = $_GET['role'] ?? '';
if (!isset($roleLabels[$role])) {
    $role = '';
}
$like = '%' . $q . '%';
$where = ['(u.name LIKE ? OR u.surname LIKE ? OR u.email LIKE ?)'];
$params = [$like, $like, $like];
if ($role !== '') {
    $where[] = 'u.role = ?';
    $params[] = $role;
}
$whereSql = implode(' AND ', $where);
$perPage = 10;

$st = $pdo->prepare("SELECT COUNT(*) FROM users u WHERE $whereSql");
$st->execute($params);
[$page, $pages, $offset] = paginate((int)$st->fetchColumn(), $perPage, (int)($_GET['page'] ?? 1));

$rows = fetch_page($pdo,
    "SELECT u.id, u.name, u.surname, u.email, u.phone, u.role, u.active, u.created_at,
            (SELECT COUNT(*) FROM reservations r WHERE r.user_id = u.id) AS res_count
     FROM users u WHERE $whereSql ORDER BY u.surname, u.name",
    $params, $perPage, $offset);

$pageTitle = 'Użytkownicy';
$activeNav = 'users';
require __DIR__ . '/_header.php';
?>
<div class="toolbar">
    <form class="filters grow" method="get">
        <label>Szukaj <input type="text" name="q" value="<?= e($q) ?>" placeholder="Imię, nazwisko lub e-mail"></label>
        <label>Rola
            <select name="role">
                <option value="">Wszystkie</option>
                <?php foreach ($roleLabels as $k => $label): ?>
                    <option value="<?= e($k) ?>"<?= $role === $k ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <button class="btn btn-light" type="submit">Filtruj</button>
    </form>
    <a class="btn" href="user_form.php">+ Dodaj użytkownika</a>
</div>

<div class="table-wrap">
<table>
    <thead><tr><th>Użytkownik</th><th>Kontakt</th><th>Rola</th><th>Rezerwacje</th><th>Stan</th><th></th></tr></thead>
    <tbody>
    <?php if (!$rows): ?><tr><td colspan="6" class="empty">Brak użytkowników.</td></tr><?php endif; ?>
    <?php foreach ($rows as $r): ?>
        <tr>
            <td><?= e($r['name'] . ' ' . $r['surname']) ?></td>
            <td><?= e($r['email']) ?><br><span class="muted"><?= e($r['phone'] ?? '') ?></span></td>
            <td><?= e($roleLabels[$r['role']] ?? $r['role']) ?></td>
            <td><?= (int)$r['res_count'] ?></td>
            <td><span class="badge badge-<?= $r['active'] ? 'on' : 'off' ?>"><?= $r['active'] ? 'Aktywne' : 'Wyłączone' ?></span></td>
            <td class="actions">
                <?php if ($r['role'] === 'employee'): ?>
                    <a class="btn btn-sm btn-light" href="employees.php?q=<?= e(rawurlencode($r['email'])) ?>">Pracownicy</a>
                <?php else: ?>
                    <a class="btn btn-sm btn-light" href="user_form.php?id=<?= (int)$r['id'] ?>">Edytuj</a>
                    <?php if ((int)$r['id'] !== (int)$admin['id']): ?>
                        <form class="inline" method="post">
                            <?= csrf_field() ?>
                            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                            <input type="hidden" name="action" value="toggle">
                            <button class="btn btn-sm btn-light" type="submit"><?= $r['active'] ? 'Wyłącz' : 'Włącz' ?></button>
                        </form>
                        <form class="inline" method="post" data-confirm="Na pewno usunąć użytkownika <?= e($r['name'] . ' ' . $r['surname']) ?>?">
                            <?= csrf_field() ?>
                            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                            <input type="hidden" name="action" value="delete">
                            <button class="btn btn-sm btn-danger" type="submit">Usuń</button>
                        </form>
                    <?php endif; ?>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?= pagination_links($page, $pages) ?>
<?php require __DIR__ . '/_footer.php'; ?>
