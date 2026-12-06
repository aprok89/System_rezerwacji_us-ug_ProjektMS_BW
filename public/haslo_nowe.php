<?php
declare(strict_types=1);
require __DIR__ . '/includes/auth.php';

$pdo   = db();
$token = is_post() ? ($_POST['token'] ?? '') : ($_GET['token'] ?? '');
$token = is_string($token) ? $token : '';

$reset = false;
if (preg_match('/^[a-f0-9]{64}$/', $token)) {
    $st = $pdo->prepare('SELECT id, user_id, expires_at FROM password_resets WHERE token_hash = ? AND used_at IS NULL');
    $st->execute([hash('sha256', $token)]);
    $reset = $st->fetch();
    if ($reset && strtotime($reset['expires_at']) < time()) {
        $reset = false;   // link wygasł
    }
}

$errors = [];
if ($reset && is_post()) {
    csrf_verify();
    $p1 = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    $p2 = is_string($_POST['password2'] ?? null) ? $_POST['password2'] : '';
    if (strlen($p1) < 8) $errors[] = 'Hasło musi mieć co najmniej 8 znaków.';
    if ($p1 !== $p2)     $errors[] = 'Hasła nie są takie same.';

    if (!$errors) {
        try {
            $pdo->beginTransaction();
            $pdo->prepare('UPDATE users SET password = ? WHERE id = ?')
                ->execute([password_hash($p1, PASSWORD_DEFAULT), $reset['user_id']]);
            $pdo->prepare('UPDATE password_resets SET used_at = ? WHERE id = ?')
                ->execute([date('Y-m-d H:i:s'), $reset['id']]);                 // token działa tylko raz
            $pdo->prepare('DELETE FROM password_resets WHERE user_id = ? AND used_at IS NULL')
                ->execute([$reset['user_id']]);
            $st = $pdo->prepare('SELECT email FROM users WHERE id = ?');
            $st->execute([$reset['user_id']]);
            $email = (string)$st->fetchColumn();
            $pdo->commit();

            login_clear_failures($email);   // zdejmujemy ewentualną blokadę logowania
            flash('Hasło zostało zmienione. Możesz się zalogować.');
            redirect('login.php');
        } catch (PDOException $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log($ex->getMessage());
            $errors[] = 'Nie udało się zmienić hasła. Spróbuj ponownie.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Nowe hasło</title>
    <link rel="stylesheet" href="admin/assets/admin.css">
</head>
<body class="login-page">
<main class="login-box">
    <h1>Nowe hasło</h1>
    <?php if (!$reset): ?>
        <div class="alert alert-error">Link jest nieprawidłowy, został już użyty albo wygasł.</div>
        <p><a class="btn" href="haslo_reset.php">Poproś o nowy link</a></p>
    <?php else: ?>
        <?php if ($errors): ?><div class="alert alert-error"><ul><?php foreach ($errors as $m): ?><li><?= e($m) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
        <form method="post" novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="token" value="<?= e($token) ?>">
            <label>Nowe hasło (min. 8 znaków) <input type="password" name="password" autocomplete="new-password" required></label>
            <label>Powtórz hasło <input type="password" name="password2" autocomplete="new-password" required></label>
            <button class="btn" type="submit">Zapisz hasło</button>
        </form>
    <?php endif; ?>
    <p class="muted"><a href="login.php">Wróć do logowania</a></p>
</main>
</body>
</html>
