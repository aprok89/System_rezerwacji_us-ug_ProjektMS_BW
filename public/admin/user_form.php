<?php
require __DIR__ . '/_init.php';

$id   = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$usr  = ['name' => '', 'surname' => '', 'email' => '', 'phone' => '', 'role' => 'client', 'active' => 1];

if ($id) {
    $st = $pdo->prepare('SELECT id, name, surname, email, phone, role, active FROM users WHERE id = ?');
    $st->execute([$id]);
    $usr = $st->fetch();
    if (!$usr) {
        flash('Nie znaleziono użytkownika.', 'error');
        redirect('users.php');
    }
    if ($usr['role'] === 'employee') {
        flash('Pracowników edytujesz w zakładce Pracownicy.', 'error');
        redirect('employees.php');
    }
}

$errors = [];
if (is_post()) {
    csrf_verify();
    foreach (['name', 'surname', 'email', 'phone'] as $k) {
        $usr[$k] = is_string($_POST[$k] ?? null) ? trim($_POST[$k]) : '';
    }
    $usr['active'] = isset($_POST['active']) ? 1 : 0;
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    if (!$id) {
        $usr['role'] = ($_POST['role'] ?? '') === 'admin' ? 'admin' : 'client';   // tylko dwie dozwolone role
    }
    if ($id && (int)$id === (int)$admin['id']) {
        $usr['active'] = 1;   // własnego konta nie da się wyłączyć
    }

    if (mb_strlen($usr['name']) < 2 || mb_strlen($usr['name']) > 50)       $errors[] = 'Imię musi mieć od 2 do 50 znaków.';
    if (mb_strlen($usr['surname']) < 2 || mb_strlen($usr['surname']) > 50) $errors[] = 'Nazwisko musi mieć od 2 do 50 znaków.';
    if (!filter_var($usr['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($usr['email']) > 100) $errors[] = 'Podaj poprawny adres e-mail.';
    if (!preg_match('/^[0-9 +\-]{9,20}$/', $usr['phone']))                  $errors[] = 'Podaj poprawny numer telefonu.';
    if (!$id && strlen($password) < 8)                                      $errors[] = 'Hasło musi mieć co najmniej 8 znaków.';
    if ($id && $password !== '' && strlen($password) < 8)                   $errors[] = 'Nowe hasło musi mieć co najmniej 8 znaków.';

    if (!$errors) {
        $st = $pdo->prepare('SELECT COUNT(*) FROM users WHERE email = ? AND id <> ?');
        $st->execute([$usr['email'], $id]);
        if ($st->fetchColumn() > 0) $errors[] = 'Ten adres e-mail jest już zajęty.';
    }

    if (!$errors) {
        try {
            if ($id) {
                $pdo->prepare('UPDATE users SET name = ?, surname = ?, email = ?, phone = ?, active = ? WHERE id = ?')
                    ->execute([$usr['name'], $usr['surname'], $usr['email'], $usr['phone'], $usr['active'], $id]);
                if ($password !== '') {
                    $pdo->prepare('UPDATE users SET password = ? WHERE id = ?')
                        ->execute([password_hash($password, PASSWORD_DEFAULT), $id]);
                }
                log_admin('Zmieniono dane użytkownika: ' . $usr['name'] . ' ' . $usr['surname'], 'users', $id);
                flash('Dane użytkownika zostały zapisane.');
            } else {
                $pdo->prepare('INSERT INTO users (name, surname, email, password, phone, role, active) VALUES (?,?,?,?,?,?,?)')
                    ->execute([$usr['name'], $usr['surname'], $usr['email'], password_hash($password, PASSWORD_DEFAULT),
                               $usr['phone'], $usr['role'], $usr['active']]);
                $newId = (int)$pdo->lastInsertId();
                log_admin('Dodano użytkownika (' . $usr['role'] . '): ' . $usr['name'] . ' ' . $usr['surname'], 'users', $newId);
                flash('Użytkownik został dodany.');
            }
            redirect('users.php');
        } catch (PDOException $ex) {
            if ($ex->getCode() === '45002') {   // wyzwalacz: ostatni administrator
                $errors[] = 'Nie można wyłączyć ani zdegradować ostatniego aktywnego administratora.';
            } else {
                error_log($ex->getMessage());
                $errors[] = 'Nie udało się zapisać danych. Spróbuj ponownie.';
            }
        }
    }
}

// historia rezerwacji klienta (widok v_reservation_details)
$history = [];
if ($id && $usr['role'] === 'client') {
    $st = $pdo->prepare('SELECT reservation_id, reservation_date, start_time, end_time, service_name, employee_name, price, status
                         FROM ' . db_view('v_reservation_details') . ' v WHERE client_id = ? ORDER BY reservation_date DESC, start_time DESC LIMIT 20');
    $st->execute([$id]);
    $history = $st->fetchAll();
}

$pageTitle = $id ? 'Edycja użytkownika' : 'Nowy użytkownik';
$activeNav = 'users';
require __DIR__ . '/_header.php';
?>
<?php if ($errors): ?><div class="alert alert-error"><ul><?php foreach ($errors as $m): ?><li><?= e($m) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<form class="card form-narrow" method="post" novalidate>
    <?= csrf_field() ?>
    <input type="hidden" name="id" value="<?= $id ?>">
    <div class="grid2">
        <label>Imię <input type="text" name="name" maxlength="50" value="<?= e($usr['name']) ?>" required></label>
        <label>Nazwisko <input type="text" name="surname" maxlength="50" value="<?= e($usr['surname']) ?>" required></label>
        <label>E-mail <input type="email" name="email" maxlength="100" value="<?= e($usr['email']) ?>" required></label>
        <label>Telefon <input type="text" name="phone" maxlength="20" value="<?= e($usr['phone'] ?? '') ?>" required></label>
    </div>
    <?php if (!$id): ?>
        <label>Rola
            <select name="role">
                <option value="client"<?= $usr['role'] === 'client' ? ' selected' : '' ?>>Klient</option>
                <option value="admin"<?= $usr['role'] === 'admin' ? ' selected' : '' ?>>Administrator</option>
            </select>
        </label>
    <?php else: ?>
        <p class="muted">Rola: <strong><?= e($usr['role'] === 'admin' ? 'Administrator' : 'Klient') ?></strong></p>
    <?php endif; ?>
    <label><?= $id ? 'Nowe hasło (zostaw puste, aby nie zmieniać)' : 'Hasło (min. 8 znaków)' ?>
        <input type="password" name="password" autocomplete="new-password"<?= $id ? '' : ' required' ?>>
    </label>
    <label class="check"><input type="checkbox" name="active" value="1"<?= $usr['active'] ? ' checked' : '' ?>> Konto aktywne</label>
    <button class="btn" type="submit">Zapisz</button>
    <a class="btn btn-light" href="users.php">Anuluj</a>
</form>

<?php if ($id && $usr['role'] === 'client'): ?>
<h2>Historia rezerwacji klienta</h2>
<div class="table-wrap">
<table>
    <thead><tr><th>Data</th><th>Godzina</th><th>Usługa</th><th>Pracownik</th><th>Cena</th><th>Status</th><th></th></tr></thead>
    <tbody>
    <?php if (!$history): ?><tr><td colspan="7" class="empty">Klient nie ma jeszcze rezerwacji.</td></tr><?php endif; ?>
    <?php foreach ($history as $h): ?>
        <tr>
            <td><?= e(date('d.m.Y', strtotime($h['reservation_date']))) ?></td>
            <td><?= e(substr($h['start_time'], 0, 5)) ?>-<?= e(substr($h['end_time'], 0, 5)) ?></td>
            <td><?= e($h['service_name']) ?></td>
            <td><?= e($h['employee_name']) ?></td>
            <td><?= number_format((float)$h['price'], 2, ',', ' ') ?> zł</td>
            <td><?= status_badge($h['status']) ?></td>
            <td><a class="btn btn-sm btn-light" href="reservation_view.php?id=<?= (int)$h['reservation_id'] ?>">Szczegóły</a></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php endif; ?>
<?php require __DIR__ . '/_footer.php'; ?>
