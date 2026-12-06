<?php
// Skopiuj jako mail.local.php i uzupełnij. Plik NIE trafia do repozytorium (.gitignore).
// Na InfinityFree funkcja mail() jest zablokowana - użyj zewnętrznego SMTP (np. Brevo, SMTP2GO) na porcie 587.
define('MAIL_MODE', 'smtp');
define('MAIL_FROM', 'twoj-zweryfikowany-adres@example.com');   // adres nadawcy zweryfikowany u dostawcy SMTP
define('APP_URL',   'https://twoja-domena.infinityfreeapp.com'); // adres aplikacji, bez ukośnika na końcu
define('SMTP_HOST', 'smtp-relay.brevo.com');                    // z panelu dostawcy SMTP
define('SMTP_PORT', 587);                                       // jedyny port SMTP dozwolony na InfinityFree
define('SMTP_USER', 'LOGIN_SMTP');
define('SMTP_PASS', 'HASLO_LUB_KLUCZ_SMTP');
