<?php
declare(strict_types=1);

/*
 * Wysyłanie e-maili (potwierdzenie rejestracji, potwierdzenie rezerwacji, reset hasła).
 *
 * Ustawienia (MAIL_MODE, MAIL_FROM, APP_URL, SMTP_*) są w pliku public/mail.local.php,
 * który NIE trafia do repozytorium (patrz mail.local.example.php).
 *
 * MAIL_MODE:
 *   'log'  - wiadomość zapisuje się do pliku storage/mail.log (lokalnie, XAMPP nie ma serwera pocztowego),
 *   'smtp' - wysyłka przez zewnętrzny serwer SMTP (port 587 + STARTTLS). To działa na InfinityFree,
 *            bo tamtejsza funkcja mail() jest zablokowana,
 *   'mail' - funkcja mail() (tylko na hostingach, które ją wspierają).
 * Błąd wysyłki NIGDY nie przerywa działania aplikacji.
 */
if (is_file(__DIR__ . '/../mail.local.php')) {
    require __DIR__ . '/../mail.local.php';
}
defined('MAIL_MODE') || define('MAIL_MODE', 'log');
defined('MAIL_FROM') || define('MAIL_FROM', 'rezerwacje@masaz.local');
defined('APP_URL')   || define('APP_URL', '');          // np. 'https://twoja-domena.infinityfreeapp.com'
defined('SMTP_HOST') || define('SMTP_HOST', '');
defined('SMTP_PORT') || define('SMTP_PORT', 587);
defined('SMTP_USER') || define('SMTP_USER', '');
defined('SMTP_PASS') || define('SMTP_PASS', '');

function app_url(): string
{
    if (APP_URL !== '') {
        return rtrim(APP_URL, '/');
    }
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host   = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    if (!preg_match('/^[A-Za-z0-9.\-:\[\]]+$/', $host)) {   // ochrona przed podstawionym nagłówkiem Host
        $host = 'localhost';
    }
    $dir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? ''))), '/');
    return $scheme . '://' . $host . $dir;
}

/** Buduje pełną wiadomość (nagłówki + treść w base64) do wysyłki przez SMTP. */
function mail_build_message(string $to, string $subject, string $body): string
{
    $domain = substr(strrchr(MAIL_FROM, '@') ?: '@localhost', 1);
    $headers = [
        'Date: ' . date('r'),
        'From: ' . MAIL_FROM,
        'To: ' . $to,
        'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
        'Message-ID: <' . bin2hex(random_bytes(8)) . '@' . $domain . '>',
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: base64',
    ];
    return implode("\r\n", $headers) . "\r\n\r\n" . chunk_split(base64_encode($body));
}

/** Prosty klient SMTP: STARTTLS (port 587) + AUTH LOGIN. Zwraca true po przyjęciu wiadomości przez serwer. */
function smtp_send(string $to, string $subject, string $body): bool
{
    if (SMTP_HOST === '' || SMTP_USER === '') {
        error_log('SMTP: brak konfiguracji w mail.local.php');
        return false;
    }
    $fp = @stream_socket_client('tcp://' . SMTP_HOST . ':' . SMTP_PORT, $errno, $errstr, 15);
    if (!$fp) {
        error_log("SMTP: nie można połączyć ($errno) $errstr");
        return false;
    }
    stream_set_timeout($fp, 15);

    $read = function () use ($fp): string {
        $data = '';
        while (($line = fgets($fp, 515)) !== false) {
            $data .= $line;
            if (strlen($line) < 4 || $line[3] !== '-') {
                break;
            }
        }
        return $data;
    };
    $send   = function (string $cmd) use ($fp): void { fwrite($fp, $cmd . "\r\n"); };
    $expect = function (string $reply, string $prefix, string $step): void {
        if (!str_starts_with($reply, $prefix)) {
            throw new RuntimeException("$step: " . trim($reply));
        }
    };

    $ok = false;
    try {
        $expect($read(), '220', 'powitanie');
        $send('EHLO localhost');           $expect($read(), '250', 'EHLO');
        $send('STARTTLS');                 $expect($read(), '220', 'STARTTLS');
        if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            throw new RuntimeException('TLS: nie udało się włączyć szyfrowania');
        }
        $send('EHLO localhost');           $expect($read(), '250', 'EHLO po TLS');
        $send('AUTH LOGIN');               $expect($read(), '334', 'AUTH');
        $send(base64_encode(SMTP_USER));   $expect($read(), '334', 'login');
        $send(base64_encode(SMTP_PASS));   $expect($read(), '235', 'hasło SMTP');
        $send('MAIL FROM:<' . MAIL_FROM . '>'); $expect($read(), '250', 'MAIL FROM');
        $send('RCPT TO:<' . $to . '>');    $expect($read(), '25', 'RCPT TO');
        $send('DATA');                     $expect($read(), '354', 'DATA');
        $message = preg_replace('/^\./m', '..', mail_build_message($to, $subject, $body));   // dot-stuffing
        fwrite($fp, $message . ".\r\n");   $expect($read(), '250', 'wysłanie treści');
        $send('QUIT');
        $ok = true;
    } catch (RuntimeException $ex) {
        error_log('SMTP: ' . $ex->getMessage());
    }
    fclose($fp);
    return $ok;
}

function send_mail(string $to, string $subject, string $body): bool
{
    $to      = str_replace(["\r", "\n"], '', $to);          // ochrona przed wstrzyknięciem nagłówków
    $subject = str_replace(["\r", "\n"], ' ', $subject);
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return false;
    }

    if (MAIL_MODE === 'smtp') {
        return smtp_send($to, $subject, $body);
    }
    if (MAIL_MODE === 'mail') {
        $headers = 'From: ' . MAIL_FROM . "\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\n";
        return @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers);
    }

    // tryb 'log': zapis do pliku (lokalnie)
    $dir = dirname(__DIR__, 2) . '/storage';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $entry = '[' . date('Y-m-d H:i:s') . "] DO: $to\nTEMAT: $subject\n$body\n" . str_repeat('-', 60) . "\n";
    if (@file_put_contents($dir . '/mail.log', $entry, FILE_APPEND | LOCK_EX) === false) {
        error_log('send_mail: nie można zapisać storage/mail.log');
        return false;
    }
    return true;
}

function mail_registration(string $to, string $name): void
{
    send_mail($to, 'Potwierdzenie rejestracji - Gabinet masażu',
        "Witaj $name!\n\nTwoje konto w systemie rezerwacji zostało utworzone.\n"
        . 'Możesz się zalogować: ' . app_url() . "/login.php\n\nZespół Gabinetu masażu");
}

function mail_reservation_confirmation(PDO $pdo, int $reservationId, string $to): void
{
    try {
        $st = $pdo->prepare('SELECT * FROM ' . db_view('v_reservation_details') . ' v WHERE reservation_id = ?');
        $st->execute([$reservationId]);
        $r = $st->fetch();
        if (!$r) {
            return;
        }
        send_mail($to, 'Potwierdzenie rezerwacji nr ' . $reservationId,
            "Dziękujemy za rezerwację!\n\n"
            . 'Usługa:    ' . $r['service_name'] . "\n"
            . 'Pracownik: ' . $r['employee_name'] . "\n"
            . 'Termin:    ' . date('d.m.Y', strtotime($r['reservation_date'])) . ', '
                            . substr($r['start_time'], 0, 5) . '-' . substr($r['end_time'], 0, 5) . "\n"
            . 'Cena:      ' . number_format((float)$r['price'], 2, ',', ' ') . " zł\n"
            . 'Status:    ' . $r['status'] . "\n\n"
            . 'Szczegóły i anulowanie: ' . app_url() . "/moje_rezerwacje.php\n");
    } catch (Throwable $ex) {
        error_log('mail_reservation_confirmation: ' . $ex->getMessage());
    }
}
