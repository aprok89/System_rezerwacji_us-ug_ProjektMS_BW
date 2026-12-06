<?php
declare(strict_types=1);
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/mail.php';

$done  = false;
$error = '';
$email = '';

if (is_post()) {
    csrf_verify();
    $email = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Podaj poprawny adres e-mail.';
    } else {
        $pdo = db();
        try {
            $st = $pdo->prepare('SELECT id, name FROM users WHERE email = ? AND active = 1');
            $st->execute([$email]);
            $user = $st->fetch();

            if ($user) {
                $token = bin2hex(random_bytes(32));          // jednorazowy, losowy token
                $pdo->beginTransaction();
                $pdo->prepare('DELETE FROM password_resets WHERE user_id = ? AND used_at IS NULL')->execute([$user['id']]);
                // w bazie tylko skrót tokenu - wyciek bazy nie ujawnia działających linków
                $pdo->prepare('INSERT INTO password_resets (user_id, token_hash, expires_at) VALUES (?, ?, ?)')
                    ->execute([$user['id'], hash('sha256', $token), date('Y-m-d H:i:s', time() + 3600)]);
                $pdo->commit();

                send_mail($email, 'Reset hasła - Gabinet masażu',
                    "Witaj {$user['name']}!\n\nAby ustawić nowe hasło, otwórz link (ważny 1 godzinę):\n"
                    . app_url() . '/haslo_nowe.php?token=' . $token
                    . "\n\nJeśli to nie Ty prosiłeś o reset, zignoruj tę wiadomość.");
            }
            $done = true;   // ZAWSZE ten sam komunikat - nie zdradzamy, czy konto istnieje
        } catch (PDOException $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log($ex->getMessage());
            $error = 'Nie udało się wykonać operacji. Spróbuj ponownie.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Reset hasła</title>
    <link rel="stylesheet" href="admin/assets/admin.css">
</head>
<body class="login-page">
<main class="login-box">
    <h1>Reset hasła</h1>
    <?php if ($done): ?>
        <div class="alert alert-success">Jeśli konto z tym adresem istnieje, wysłaliśmy na nie link do ustawienia nowego hasła (ważny 1 godzinę).</div>
    <?php else: ?>
        <?php if ($error): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>
        <form method="post" novalidate>
            <?= csrf_field() ?>
            <label>Twój adres e-mail
                <input type="email" name="email" value="<?= e($email) ?>" required autofocus>
            </label>
            <button class="btn" type="submit">Wyślij link</button>
        </form>
    <?php endif; ?>
    <p class="muted"><a href="login.php">Wróć do logowania</a></p>
</main>
</body>
</html>
