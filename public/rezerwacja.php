<?php
declare(strict_types=1);
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/booking.php';
require __DIR__ . '/includes/mail.php';

// Rezerwować mogą tylko zalogowani KLIENCI.
if (empty($_SESSION['user_id'])) {
    flash('Zaloguj się lub załóż konto, aby zarezerwować wizytę.', 'error');
    redirect('login.php');
}
$user = require_role(['client'], 'login.php');
$pdo  = db();

/* ---------- krok 6: zapis rezerwacji (POST) ---------- */
if (is_post()) {
    csrf_verify();
    $serviceId  = (int)($_POST['service'] ?? 0);
    $employeeId = (int)($_POST['employee'] ?? 0);
    $date       = is_string($_POST['date'] ?? null) ? trim($_POST['date']) : '';
    $time       = is_string($_POST['time'] ?? null) ? trim($_POST['time']) : '';
    $comment    = is_string($_POST['comment'] ?? null) ? trim($_POST['comment']) : '';

    $back = 'rezerwacja.php?' . http_build_query(['service' => $serviceId, 'employee' => $employeeId, 'date' => $date]);

    if (mb_strlen($comment) > 500) {
        flash('Komentarz może mieć maksymalnie 500 znaków.', 'error');
        redirect($back);
    }
    // Kolizje i wszystkie warunki są sprawdzane PONOWNIE na serwerze, tuż przed zapisem.
    [$ok, $message, $newId] = booking_create($pdo, (int)$user['id'], $serviceId, $employeeId, $date, $time, $comment);
    if ($ok) {
        mail_reservation_confirmation($pdo, (int)$newId, (string)$user['email']);   // potwierdzenie e-mailem
        flash($message);
        redirect('moje_rezerwacje.php');
    }
    flash($message, 'error');
    redirect($back);
}

/* ---------- kroki 1-5 (GET): usługa -> pracownik -> data -> godzina -> potwierdzenie ---------- */
$serviceId = (int)($_GET['service'] ?? 0);
$service   = booking_get_service($pdo, $serviceId);
if (!$service) {
    flash('Nie znaleziono usługi.', 'error');
    redirect('uslugi.php');
}

$employees  = booking_get_employees($pdo, $serviceId);
$employeeId = (int)($_GET['employee'] ?? 0);
$employee   = $employeeId > 0 ? booking_get_employee($pdo, $employeeId, $serviceId) : false;

$date = is_string($_GET['date'] ?? null) ? trim($_GET['date']) : '';
$time = is_string($_GET['time'] ?? null) ? trim($_GET['time']) : '';
$slots = [];
if (!$employee || !valid_date($date)) {
    $date = '';
    $time = '';
} else {
    $slots = booking_slots($pdo, $employeeId, (int)$service['duration'], $date);
    if (!in_array($time, $slots, true)) {
        $time = '';
    }
}

$stepNow   = !$employee ? 2 : ($date === '' ? 3 : ($time === '' ? 4 : 5));
$stepNames = [1 => 'Usługa', 2 => 'Pracownik', 3 => 'Data', 4 => 'Godzina', 5 => 'Potwierdzenie'];

$link = fn(array $extra) => 'rezerwacja.php?' . http_build_query(array_merge(['service' => $serviceId], $extra));

$pageTitle = 'Rezerwacja: ' . $service['name'];
$activeNav = 'offer';
require __DIR__ . '/includes/site_header.php';
?>
<ol class="steps">
    <?php foreach ($stepNames as $n => $label): ?>
        <li class="<?= $n < $stepNow ? 'done' : ($n === $stepNow ? 'current' : '') ?>"><?= $n ?>. <?= e($label) ?></li>
    <?php endforeach; ?>
</ol>

<div class="card">
    <dl class="summary">
        <dt>Usługa</dt><dd><?= e($service['name']) ?> <a href="uslugi.php" class="muted">(zmień)</a></dd>
        <dt>Czas i cena</dt><dd><?= (int)$service['duration'] ?> min, <?= number_format((float)$service['price'], 2, ',', ' ') ?> zł</dd>
        <?php if ($employee): ?>
            <dt>Pracownik</dt><dd><?= e($employee['name'] . ' ' . $employee['surname']) ?> <a href="<?= e($link([])) ?>" class="muted">(zmień)</a></dd>
        <?php endif; ?>
        <?php if ($date !== ''): ?>
            <dt>Data</dt><dd><?= e(date('d.m.Y', strtotime($date))) ?> <a href="<?= e($link(['employee' => $employeeId])) ?>" class="muted">(zmień)</a></dd>
        <?php endif; ?>
        <?php if ($time !== ''): ?>
            <dt>Godzina</dt><dd><?= e($time) ?>-<?= e(min_to_time(time_to_min($time) + (int)$service['duration'])) ?>
                <a href="<?= e($link(['employee' => $employeeId, 'date' => $date])) ?>" class="muted">(zmień)</a></dd>
        <?php endif; ?>
    </dl>
</div>

<?php if (!$employee): /* ---- krok 2: pracownik ---- */ ?>
    <h2>Wybierz pracownika</h2>
    <?php if (!$employees): ?>
        <div class="alert alert-error">Brak dostępnych pracowników dla tej usługi.</div>
    <?php endif; ?>
    <div class="choices">
        <?php foreach ($employees as $emp): ?>
            <a class="choice" href="<?= e($link(['employee' => (int)$emp['id']])) ?>">
                <strong><?= e($emp['name'] . ' ' . $emp['surname']) ?></strong>
                <div class="muted"><?= e($emp['description']) ?></div>
            </a>
        <?php endforeach; ?>
    </div>

<?php elseif ($date === ''): /* ---- krok 3: data (kalendarz) ---- */ ?>
    <?php
    $monthParam = is_string($_GET['month'] ?? null) ? $_GET['month'] : date('Y-m');
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $monthParam)) {
        $monthParam = date('Y-m');
    }
    $minMonth = date('Y-m');
    $maxMonth = date('Y-m', strtotime(booking_max_date()));
    $monthParam = max($minMonth, min($maxMonth, $monthParam));
    [$cy, $cm] = array_map('intval', explode('-', $monthParam));

    $avail     = booking_month_availability($pdo, $employeeId, (int)$service['duration'], $cy, $cm);
    $firstDow  = (int)date('N', mktime(0, 0, 0, $cm, 1, $cy));   // 1 = poniedziałek
    $prevMonth = date('Y-m', mktime(0, 0, 0, $cm - 1, 1, $cy));
    $nextMonth = date('Y-m', mktime(0, 0, 0, $cm + 1, 1, $cy));
    $monthNames = [1 => 'Styczeń', 2 => 'Luty', 3 => 'Marzec', 4 => 'Kwiecień', 5 => 'Maj', 6 => 'Czerwiec',
                   7 => 'Lipiec', 8 => 'Sierpień', 9 => 'Wrzesień', 10 => 'Październik', 11 => 'Listopad', 12 => 'Grudzień'];
    ?>
    <h2>Wybierz datę</h2>
    <div class="card">
        <div class="cal-nav">
            <?php if ($monthParam > $minMonth): ?>
                <a class="btn btn-sm btn-light" href="<?= e($link(['employee' => $employeeId, 'month' => $prevMonth])) ?>">&laquo; Poprzedni</a>
            <?php else: ?><span></span><?php endif; ?>
            <strong><?= e($monthNames[$cm] . ' ' . $cy) ?></strong>
            <?php if ($monthParam < $maxMonth): ?>
                <a class="btn btn-sm btn-light" href="<?= e($link(['employee' => $employeeId, 'month' => $nextMonth])) ?>">Następny &raquo;</a>
            <?php else: ?><span></span><?php endif; ?>
        </div>
        <div class="calendar">
            <?php foreach (['Pn', 'Wt', 'Śr', 'Cz', 'Pt', 'So', 'Nd'] as $h): ?><div class="cal-head"><?= e($h) ?></div><?php endforeach; ?>
            <?php for ($i = 1; $i < $firstDow; $i++): ?><div class="cal-empty"></div><?php endfor; ?>
            <?php foreach ($avail as $day => $count): ?>
                <?php $dateStr = sprintf('%04d-%02d-%02d', $cy, $cm, $day); ?>
                <?php if ($count > 0): ?>
                    <a class="cal-day free" href="<?= e($link(['employee' => $employeeId, 'date' => $dateStr])) ?>">
                        <span class="n"><?= $day ?></span><span class="c"><?= $count ?> wolnych</span>
                    </a>
                <?php else: ?>
                    <div class="cal-day off"><span class="n"><?= $day ?></span></div>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
        <p class="muted">Zielone dni mają wolne terminy. Szare są niedostępne (pracownik nie pracuje, ma urlop, wszystko zajęte lub dzień minął).</p>
    </div>

<?php elseif ($time === ''): /* ---- krok 4: godzina ---- */ ?>
    <h2>Wybierz godzinę</h2>
    <?php if (!$slots): ?>
        <div class="alert alert-error">Brak wolnych terminów w tym dniu (pracownik nie pracuje, ma urlop albo wszystkie godziny są zajęte). Wybierz inną datę.</div>
        <a class="btn btn-light" href="<?= e($link(['employee' => $employeeId])) ?>">Zmień datę</a>
    <?php else: ?>
        <div class="slots">
            <?php foreach ($slots as $slot): ?>
                <a class="slot" href="<?= e($link(['employee' => $employeeId, 'date' => $date, 'time' => $slot])) ?>"><?= e($slot) ?></a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

<?php else: /* ---- krok 5: potwierdzenie ---- */ ?>
    <h2>Potwierdź rezerwację</h2>
    <form class="card form-narrow" method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="service" value="<?= $serviceId ?>">
        <input type="hidden" name="employee" value="<?= $employeeId ?>">
        <input type="hidden" name="date" value="<?= e($date) ?>">
        <input type="hidden" name="time" value="<?= e($time) ?>">
        <label>Komentarz do wizyty (opcjonalnie)
            <textarea name="comment" maxlength="500"></textarea>
        </label>
        <button class="btn" type="submit">Potwierdzam rezerwację</button>
        <a class="btn btn-light" href="uslugi.php">Anuluj</a>
    </form>
<?php endif; ?>
<?php require __DIR__ . '/includes/site_footer.php'; ?>
