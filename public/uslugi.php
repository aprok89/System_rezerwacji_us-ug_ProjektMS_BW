<?php
declare(strict_types=1);
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/booking.php';
$pdo = db();

// ---- filtry: kategoria, dostępność, data z kalendarza ----
$category      = (int)($_GET['category'] ?? 0);
$onlyAvailable = ($_GET['available'] ?? '') === '1';
$date          = is_string($_GET['date'] ?? null) ? trim($_GET['date']) : '';
if ($date !== '' && (!valid_date($date) || $date < date('Y-m-d') || $date > booking_max_date())) {
    $date = '';
}

// Widok v_active_services: tylko aktywne usługi + liczba pracowników, którzy je wykonują.
$categories = $pdo->query('SELECT DISTINCT category_id, category_name FROM ' . db_view('v_active_services') . ' v ORDER BY category_name')->fetchAll();

$sql = 'SELECT service_id AS id, service_name AS name, description, duration, price, category_name, staff_count
        FROM ' . db_view('v_active_services') . ' v WHERE 1 = 1';
$params = [];
if ($category > 0) {
    $sql .= ' AND category_id = ?';
    $params[] = $category;
}
if ($onlyAvailable || $date !== '') {
    $sql .= ' AND staff_count > 0';
}
$st = $pdo->prepare($sql . ' ORDER BY category_name, name');
$st->execute($params);

$grouped = [];
foreach ($st->fetchAll() as $row) {
    // filtr daty: zostają usługi, które mają wolną godzinę u któregoś pracownika w wybranym dniu
    if ($date !== '' && !booking_service_has_slots($pdo, (int)$row['id'], (int)$row['duration'], $date)) {
        continue;
    }
    $grouped[$row['category_name']][] = $row;
}

$pageTitle = 'Oferta usług';
$activeNav = 'offer';
require __DIR__ . '/includes/site_header.php';
?>
<form class="card filters" method="get">
    <label>Kategoria
        <select name="category">
            <option value="0">Wszystkie</option>
            <?php foreach ($categories as $c): ?>
                <option value="<?= (int)$c['category_id'] ?>"<?= $category === (int)$c['category_id'] ? ' selected' : '' ?>><?= e($c['category_name']) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label>Wolny termin w dniu
        <input type="date" name="date" value="<?= e($date) ?>" min="<?= e(date('Y-m-d')) ?>" max="<?= e(booking_max_date()) ?>">
    </label>
    <label class="check"><input type="checkbox" name="available" value="1"<?= $onlyAvailable ? ' checked' : '' ?>> Tylko dostępne</label>
    <button class="btn" type="submit">Filtruj</button>
    <a class="btn btn-light" href="uslugi.php">Wyczyść</a>
</form>

<?php if ($date !== ''): ?>
    <p class="muted">Pokazuję usługi z wolnym terminem w dniu <?= e(date('d.m.Y', strtotime($date))) ?>.</p>
<?php endif; ?>

<?php if (!$grouped): ?>
    <div class="card"><p class="muted">Brak usług spełniających wybrane kryteria.</p></div>
<?php endif; ?>

<?php foreach ($grouped as $catName => $services): ?>
    <h2><?= e($catName) ?></h2>
    <div class="cards">
    <?php foreach ($services as $s): ?>
        <article class="service-card">
            <h3><?= e($s['name']) ?></h3>
            <div class="meta"><?= (int)$s['duration'] ?> min</div>
            <p class="grow muted"><?= e(mb_strimwidth((string)$s['description'], 0, 110, '…')) ?></p>
            <div class="price"><?= number_format((float)$s['price'], 2, ',', ' ') ?> zł</div>
            <div class="buttons">
                <a class="btn btn-light btn-sm" href="usluga.php?id=<?= (int)$s['id'] ?>">Szczegóły</a>
                <?php if ((int)$s['staff_count'] > 0): ?>
                    <a class="btn btn-sm" href="rezerwacja.php?service=<?= (int)$s['id'] ?>">Zarezerwuj</a>
                <?php else: ?>
                    <span class="muted">Chwilowo niedostępna</span>
                <?php endif; ?>
            </div>
        </article>
    <?php endforeach; ?>
    </div>
<?php endforeach; ?>
<?php require __DIR__ . '/includes/site_footer.php'; ?>
