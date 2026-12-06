-- Hosting nie wyszedł ale warto i dać uzyć w phpmyadmin tych 3 plików aby mieć pewnosc że wszystko chodzi spójnie i tak jak powinno --
SET NAMES utf8mb4;

DROP VIEW IF EXISTS v_active_services;
DROP VIEW IF EXISTS v_employees;
DROP VIEW IF EXISTS v_reservation_details;
DROP VIEW IF EXISTS v_monthly_revenue;
DROP VIEW IF EXISTS v_dashboard_stats;
DROP VIEW IF EXISTS v_daily_load;


-- [ZMIANA] dodane kolumny category_id i staff_count (filtry oferty w aplikacji)
CREATE OR REPLACE VIEW v_active_services AS
SELECT s.id AS service_id, s.name AS service_name, s.description,
       s.duration, s.price, s.category_id, c.name AS category_name,
       (SELECT COUNT(*)
          FROM employee_services es
          JOIN employees em ON em.id = es.employee_id
          JOIN users u ON u.id = em.user_id
         WHERE es.service_id = s.id AND em.active = 1 AND u.active = 1) AS staff_count
FROM services s
JOIN service_categories c ON c.id = s.category_id
WHERE s.active = 1;

CREATE OR REPLACE VIEW v_employees AS
SELECT e.id AS employee_id, u.name, u.surname, u.email, u.phone,
       e.description, e.active
FROM employees e
JOIN users u ON u.id = e.user_id;

CREATE OR REPLACE VIEW v_reservation_details AS
SELECT r.id AS reservation_id, r.reservation_date, r.start_time, r.end_time,
       r.status, r.comment, r.created_at,
       uc.id AS client_id, CONCAT(uc.name, ' ', uc.surname) AS client_name,
       uc.email AS client_email, uc.phone AS client_phone,
       e.id AS employee_id, CONCAT(ue.name, ' ', ue.surname) AS employee_name,
       s.id AS service_id, s.name AS service_name, s.duration, s.price,
       c.name AS category_name
FROM reservations r
JOIN users uc ON uc.id = r.user_id
JOIN employees e ON e.id = r.employee_id
JOIN users ue ON ue.id = e.user_id
JOIN services s ON s.id = r.service_id
JOIN service_categories c ON c.id = s.category_id;

CREATE OR REPLACE VIEW v_monthly_revenue AS
SELECT YEAR(r.reservation_date) AS year_no,
       MONTH(r.reservation_date) AS month_no,
       COUNT(*) AS completed_visits,
       SUM(s.price) AS revenue
FROM reservations r
JOIN services s ON s.id = r.service_id
WHERE r.status = 'zrealizowana'
GROUP BY YEAR(r.reservation_date), MONTH(r.reservation_date);

-- [DODATEK] liczniki dashboardu administratora (jeden wiersz)
CREATE OR REPLACE VIEW v_dashboard_stats AS
SELECT (SELECT COUNT(*) FROM users        WHERE role = 'client')              AS clients,
       (SELECT COUNT(*) FROM employees    WHERE active = 1)                   AS employees,
       (SELECT COUNT(*) FROM services     WHERE active = 1)                   AS services,
       (SELECT COUNT(*) FROM reservations)                                    AS reservations,
       (SELECT COUNT(*) FROM reservations WHERE reservation_date = CURDATE()) AS reservations_today;

-- [DODATEK] obłożenie dni (bez anulowanych) - kalendarz administratora
CREATE OR REPLACE VIEW v_daily_load AS
SELECT reservation_date, employee_id, COUNT(*) AS total
FROM reservations
WHERE status <> 'anulowana'
GROUP BY reservation_date, employee_id;

