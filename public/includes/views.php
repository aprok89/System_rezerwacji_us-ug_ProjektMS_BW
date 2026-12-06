<?php
declare(strict_types=1);

/*
 * Obiekty bazy (widoki, funkcje, wyzwalacze, procedury) z bezpiecznym zamiennikiem.
 *
 * Niektóre hostingi (np. darmowy InfinityFree) nie dają użytkownikowi bazy praw do CREATE VIEW,
 * wyzwalaczy, funkcji i procedur. Aplikacja działa wtedy tak samo:
 *  - db_view() zwraca to samo zapytanie jako tabelę pochodną (podzapytanie),
 *  - db_object_exists() pozwala kodowi PHP sprawdzić, czy dany obiekt istnieje, i w razie braku
 *    wykonać tę samą logikę w PHP (np. historia statusów, zapis rezerwacji).
 * Tam, gdzie obiekty istnieją (np. XAMPP), używane są prawdziwe widoki, funkcje i procedury.
 *
 * Użycie:  "SELECT ... FROM " . db_view('v_reservation_details') . " v WHERE ..."   (alias jest obowiązkowy)
 */

/** Czy w bieżącej bazie istnieje obiekt: $type = 'TRIGGER' | 'FUNCTION' | 'PROCEDURE'. */
function db_object_exists(string $type, string $name): bool
{
    static $cache = null;
    if ($cache === null) {
        $cache = ['TRIGGER' => [], 'FUNCTION' => [], 'PROCEDURE' => []];
        try {
            $pdo = db();
            foreach ($pdo->query('SELECT TRIGGER_NAME AS n FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()')->fetchAll() as $r) {
                $cache['TRIGGER'][] = $r['n'];
            }
            foreach ($pdo->query('SELECT ROUTINE_TYPE AS t, ROUTINE_NAME AS n FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE()')->fetchAll() as $r) {
                $cache[strtoupper($r['t'])][] = $r['n'];
            }
        } catch (PDOException $ex) {
            // brak dostępu do information_schema = traktujemy obiekty jako nieistniejące
        }
    }
    return in_array($name, $cache[$type] ?? [], true);
}

function db_view(string $name): string
{
    static $existing = null;
    if ($existing === null) {
        try {
            $existing = db()->query('SELECT TABLE_NAME FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE()')
                            ->fetchAll(PDO::FETCH_COLUMN);
        } catch (PDOException $ex) {
            $existing = [];
        }
    }
    if (in_array($name, $existing, true)) {
        return $name;
    }

    $fallback = [
        'v_active_services' =>
            "(SELECT s.id AS service_id, s.name AS service_name, s.description, s.duration, s.price,
                     s.category_id, c.name AS category_name,
                     (SELECT COUNT(*) FROM employee_services es
                        JOIN employees em ON em.id = es.employee_id
                        JOIN users u      ON u.id  = em.user_id
                       WHERE es.service_id = s.id AND em.active = 1 AND u.active = 1) AS staff_count
              FROM services s JOIN service_categories c ON c.id = s.category_id
              WHERE s.active = 1)",
        'v_employees' =>
            "(SELECT e.id AS employee_id, u.name, u.surname, u.email, u.phone, e.description, e.active
              FROM employees e JOIN users u ON u.id = e.user_id)",
        'v_reservation_details' =>
            "(SELECT r.id AS reservation_id, r.reservation_date, r.start_time, r.end_time,
                     r.status, r.comment, r.created_at,
                     uc.id AS client_id, CONCAT(uc.name, ' ', uc.surname) AS client_name,
                     uc.email AS client_email, uc.phone AS client_phone,
                     e.id AS employee_id, CONCAT(ue.name, ' ', ue.surname) AS employee_name,
                     s.id AS service_id, s.name AS service_name, s.duration, s.price,
                     c.name AS category_name
              FROM reservations r
              JOIN users uc    ON uc.id = r.user_id
              JOIN employees e ON e.id  = r.employee_id
              JOIN users ue    ON ue.id = e.user_id
              JOIN services s  ON s.id  = r.service_id
              JOIN service_categories c ON c.id = s.category_id)",
        'v_monthly_revenue' =>
            "(SELECT YEAR(r.reservation_date) AS year_no, MONTH(r.reservation_date) AS month_no,
                     COUNT(*) AS completed_visits, SUM(s.price) AS revenue
              FROM reservations r JOIN services s ON s.id = r.service_id
              WHERE r.status = 'zrealizowana'
              GROUP BY YEAR(r.reservation_date), MONTH(r.reservation_date))",
        'v_dashboard_stats' =>
            "(SELECT (SELECT COUNT(*) FROM users WHERE role = 'client')              AS clients,
                     (SELECT COUNT(*) FROM employees WHERE active = 1)                AS employees,
                     (SELECT COUNT(*) FROM services WHERE active = 1)                 AS services,
                     (SELECT COUNT(*) FROM reservations)                              AS reservations,
                     (SELECT COUNT(*) FROM reservations WHERE reservation_date = CURDATE()) AS reservations_today)",
        'v_daily_load' =>
            "(SELECT reservation_date, employee_id, COUNT(*) AS total
              FROM reservations WHERE status <> 'anulowana'
              GROUP BY reservation_date, employee_id)",
    ];
    if (!isset($fallback[$name])) {
        throw new InvalidArgumentException('Nieznany widok: ' . $name);
    }
    return $fallback[$name];
}
