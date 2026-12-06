SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;
DROP DATABASE IF EXISTS masaz_rezerwacje;
CREATE DATABASE masaz_rezerwacje CHARACTER SET utf8mb4 COLLATE utf8mb4_polish_ci;
USE masaz_rezerwacje;
SET FOREIGN_KEY_CHECKS = 1;


CREATE TABLE users (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(50) NOT NULL,
    surname VARCHAR(50) NOT NULL,
    email VARCHAR(100) NOT NULL,
    password VARCHAR(255) NOT NULL COMMENT 'Hash hasła, np. password_hash() w PHP',
    phone VARCHAR(20) NULL,
    role ENUM('client','employee','admin') NOT NULL DEFAULT 'client',
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_users_email UNIQUE (email)
) ENGINE=InnoDB;
CREATE INDEX idx_users_role ON users(role);

CREATE TABLE service_categories (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    description TEXT NULL,
    CONSTRAINT uq_category_name UNIQUE(name)
) ENGINE=InnoDB;

CREATE TABLE services (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    category_id INT UNSIGNED NOT NULL,
    name VARCHAR(100) NOT NULL,
    description TEXT NULL,
    duration SMALLINT UNSIGNED NOT NULL COMMENT 'Czas trwania w minutach',
    price DECIMAL(8,2) NOT NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    CONSTRAINT fk_services_category FOREIGN KEY(category_id)
        REFERENCES service_categories(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT chk_services_duration CHECK(duration > 0),
    CONSTRAINT chk_services_price CHECK(price >= 0)
) ENGINE=InnoDB;
CREATE INDEX idx_services_category ON services(category_id);
CREATE INDEX idx_services_active ON services(active);

CREATE TABLE employees (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    description VARCHAR(255) NOT NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    CONSTRAINT fk_employees_user FOREIGN KEY(user_id)
        REFERENCES users(id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT uq_employees_user UNIQUE(user_id)
) ENGINE=InnoDB;

CREATE TABLE employee_services (
    employee_id INT UNSIGNED NOT NULL,
    service_id INT UNSIGNED NOT NULL,
    PRIMARY KEY(employee_id, service_id),
    CONSTRAINT fk_es_employee FOREIGN KEY(employee_id)
        REFERENCES employees(id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_es_service FOREIGN KEY(service_id)
        REFERENCES services(id) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE employee_availability (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_id INT UNSIGNED NOT NULL,
    day_of_week TINYINT UNSIGNED NOT NULL COMMENT '1=Pn ... 7=Nd',
    start_time TIME NOT NULL,
    end_time TIME NOT NULL,
    CONSTRAINT fk_availability_employee FOREIGN KEY(employee_id)
        REFERENCES employees(id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT chk_availability_day CHECK(day_of_week BETWEEN 1 AND 7),
    CONSTRAINT chk_availability_time CHECK(end_time > start_time)
) ENGINE=InnoDB;
CREATE INDEX idx_availability_employee ON employee_availability(employee_id, day_of_week);

CREATE TABLE employee_absences (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_id INT UNSIGNED NOT NULL,
    date_from DATE NOT NULL,
    date_to DATE NOT NULL,
    reason VARCHAR(255) NULL,
    CONSTRAINT fk_absences_employee FOREIGN KEY(employee_id)
        REFERENCES employees(id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT chk_absences_dates CHECK(date_to >= date_from)
) ENGINE=InnoDB;
CREATE INDEX idx_absences_employee ON employee_absences(employee_id, date_from, date_to);

CREATE TABLE reservations (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL COMMENT 'Klient',
    employee_id INT UNSIGNED NOT NULL,
    service_id INT UNSIGNED NOT NULL,
    reservation_date DATE NOT NULL,
    start_time TIME NOT NULL,
    end_time TIME NOT NULL,
    status ENUM('oczekująca','potwierdzona','zrealizowana','anulowana')
        NOT NULL DEFAULT 'oczekująca',
    comment VARCHAR(500) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_reservations_user FOREIGN KEY(user_id)
        REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_reservations_employee FOREIGN KEY(employee_id)
        REFERENCES employees(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_reservations_service FOREIGN KEY(service_id)
        REFERENCES services(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT chk_reservations_time CHECK(end_time > start_time)
) ENGINE=InnoDB;
CREATE INDEX idx_reservations_employee_date ON reservations(employee_id, reservation_date, status);
CREATE INDEX idx_reservations_user ON reservations(user_id);
CREATE INDEX idx_reservations_status ON reservations(status);

CREATE TABLE reservation_status_history (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    reservation_id INT UNSIGNED NOT NULL,
    old_status ENUM('oczekująca','potwierdzona','zrealizowana','anulowana') NULL,
    new_status ENUM('oczekująca','potwierdzona','zrealizowana','anulowana') NOT NULL,
    changed_by INT UNSIGNED NULL COMMENT 'Użytkownik, który zmienił status; NULL dla operacji systemowej',
    changed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_history_reservation FOREIGN KEY(reservation_id)
        REFERENCES reservations(id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_history_user FOREIGN KEY(changed_by)
        REFERENCES users(id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB;
CREATE INDEX idx_history_reservation ON reservation_status_history(reservation_id);

CREATE TABLE admin_logs (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    admin_id INT UNSIGNED NOT NULL,
    action VARCHAR(255) NOT NULL,
    target_table VARCHAR(50) NULL,
    target_id INT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_logs_admin FOREIGN KEY(admin_id)
        REFERENCES users(id) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE login_attempts (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(100) NOT NULL,
    ip VARCHAR(45) NOT NULL,
    attempted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_login_attempts_email_time(email, attempted_at)
) ENGINE=InnoDB;


CREATE TABLE password_resets (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_password_resets_token UNIQUE(token_hash),
    CONSTRAINT fk_password_resets_user FOREIGN KEY(user_id)
        REFERENCES users(id) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB;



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


CREATE OR REPLACE VIEW v_dashboard_stats AS
SELECT (SELECT COUNT(*) FROM users        WHERE role = 'client')              AS clients,
       (SELECT COUNT(*) FROM employees    WHERE active = 1)                   AS employees,
       (SELECT COUNT(*) FROM services     WHERE active = 1)                   AS services,
       (SELECT COUNT(*) FROM reservations)                                    AS reservations,
       (SELECT COUNT(*) FROM reservations WHERE reservation_date = CURDATE()) AS reservations_today;


CREATE OR REPLACE VIEW v_daily_load AS
SELECT reservation_date, employee_id, COUNT(*) AS total
FROM reservations
WHERE status <> 'anulowana'
GROUP BY reservation_date, employee_id;


DELIMITER $$

CREATE FUNCTION fn_service_price(p_service_id INT UNSIGNED)
RETURNS DECIMAL(8,2)
READS SQL DATA
BEGIN
    DECLARE v_price DECIMAL(8,2) DEFAULT NULL;
    SELECT price INTO v_price FROM services
    WHERE id = p_service_id AND active = 1;
    RETURN v_price;
END$$

CREATE FUNCTION fn_employee_available(
    p_employee_id INT UNSIGNED,
    p_service_id INT UNSIGNED,
    p_date DATE,
    p_start TIME
) RETURNS TINYINT
READS SQL DATA
BEGIN
    DECLARE v_duration INT DEFAULT NULL;
    DECLARE v_end TIME;
    DECLARE v_count INT DEFAULT 0;

    SELECT s.duration INTO v_duration
    FROM services s
    JOIN employee_services es ON es.service_id = s.id
    JOIN employees e ON e.id = es.employee_id
    JOIN users u ON u.id = e.user_id
    WHERE s.id = p_service_id AND e.id = p_employee_id
      AND s.active = 1 AND e.active = 1 AND u.active = 1;

    IF v_duration IS NULL THEN RETURN 0; END IF;
    SET v_end = ADDTIME(p_start, SEC_TO_TIME(v_duration * 60));

    SELECT COUNT(*) INTO v_count
    FROM employee_availability
    WHERE employee_id = p_employee_id
      AND day_of_week = WEEKDAY(p_date) + 1
      AND p_start >= start_time AND v_end <= end_time;
    IF v_count = 0 THEN RETURN 0; END IF;

    SELECT COUNT(*) INTO v_count
    FROM employee_absences
    WHERE employee_id = p_employee_id
      AND p_date BETWEEN date_from AND date_to;
    IF v_count > 0 THEN RETURN 0; END IF;

    SELECT COUNT(*) INTO v_count
    FROM reservations
    WHERE employee_id = p_employee_id
      AND reservation_date = p_date
      AND status <> 'anulowana'
      AND p_start < end_time
      AND v_end > start_time;
    IF v_count > 0 THEN RETURN 0; END IF;

    RETURN 1;
END$$

CREATE FUNCTION fn_month_revenue(p_year INT, p_month INT)
RETURNS DECIMAL(12,2)
READS SQL DATA
BEGIN
    DECLARE v_total DECIMAL(12,2) DEFAULT 0.00;
    SELECT COALESCE(SUM(s.price), 0.00) INTO v_total
    FROM reservations r
    JOIN services s ON s.id = r.service_id
    WHERE r.status = 'zrealizowana'
      AND YEAR(r.reservation_date) = p_year
      AND MONTH(r.reservation_date) = p_month;
    RETURN v_total;
END$$


CREATE TRIGGER trg_reservations_before_insert
BEFORE INSERT ON reservations
FOR EACH ROW
BEGIN
    DECLARE v_duration INT DEFAULT NULL;
    DECLARE v_count INT DEFAULT 0;

    IF NEW.status <> 'anulowana' THEN
        SELECT s.duration INTO v_duration
        FROM services s
        JOIN employee_services es ON es.service_id = s.id
        JOIN employees e ON e.id = es.employee_id
        JOIN users u ON u.id = e.user_id
        WHERE s.id = NEW.service_id AND e.id = NEW.employee_id
          AND s.active = 1 AND e.active = 1 AND u.active = 1;

        IF v_duration IS NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Nieaktywna usługa/pracownik lub pracownik nie wykonuje tej usługi.';
        END IF;

        IF NEW.end_time <> ADDTIME(NEW.start_time, SEC_TO_TIME(v_duration * 60)) THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Godzina zakończenia nie odpowiada czasowi trwania usługi.';
        END IF;

        SELECT COUNT(*) INTO v_count
        FROM employee_availability
        WHERE employee_id = NEW.employee_id
          AND day_of_week = WEEKDAY(NEW.reservation_date) + 1
          AND NEW.start_time >= start_time AND NEW.end_time <= end_time;
        IF v_count = 0 THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Masażysta nie pracuje w wybranym dniu lub godzinach.';
        END IF;

        SELECT COUNT(*) INTO v_count
        FROM employee_absences
        WHERE employee_id = NEW.employee_id
          AND NEW.reservation_date BETWEEN date_from AND date_to;
        IF v_count > 0 THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Masażysta jest nieobecny w wybranym terminie.';
        END IF;

        SELECT COUNT(*) INTO v_count
        FROM reservations
        WHERE employee_id = NEW.employee_id
          AND reservation_date = NEW.reservation_date
          AND status <> 'anulowana'
          AND NEW.start_time < end_time
          AND NEW.end_time > start_time;
        IF v_count > 0 THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Termin koliduje z inną aktywną rezerwacją tego pracownika.';
        END IF;
    END IF;
END$$


CREATE TRIGGER trg_reservations_before_update
BEFORE UPDATE ON reservations
FOR EACH ROW
BEGIN
    DECLARE v_duration INT DEFAULT NULL;
    DECLARE v_count INT DEFAULT 0;

    IF NEW.status <> 'anulowana'
       AND (OLD.status = 'anulowana'
            OR NEW.employee_id      <> OLD.employee_id
            OR NEW.service_id       <> OLD.service_id
            OR NEW.reservation_date <> OLD.reservation_date
            OR NEW.start_time       <> OLD.start_time
            OR NEW.end_time         <> OLD.end_time) THEN
        SELECT s.duration INTO v_duration
        FROM services s
        JOIN employee_services es ON es.service_id = s.id
        JOIN employees e ON e.id = es.employee_id
        JOIN users u ON u.id = e.user_id
        WHERE s.id = NEW.service_id AND e.id = NEW.employee_id
          AND s.active = 1 AND e.active = 1 AND u.active = 1;
        IF v_duration IS NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Nieaktywna usługa/pracownik lub pracownik nie wykonuje tej usługi.';
        END IF;
        IF NEW.end_time <> ADDTIME(NEW.start_time, SEC_TO_TIME(v_duration * 60)) THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Godzina zakończenia nie odpowiada czasowi trwania usługi.';
        END IF;
        SELECT COUNT(*) INTO v_count
        FROM employee_availability
        WHERE employee_id = NEW.employee_id
          AND day_of_week = WEEKDAY(NEW.reservation_date) + 1
          AND NEW.start_time >= start_time AND NEW.end_time <= end_time;
        IF v_count = 0 THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Masażysta nie pracuje w wybranym dniu lub godzinach.';
        END IF;
        SELECT COUNT(*) INTO v_count
        FROM employee_absences
        WHERE employee_id = NEW.employee_id
          AND NEW.reservation_date BETWEEN date_from AND date_to;
        IF v_count > 0 THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Masażysta jest nieobecny w wybranym terminie.';
        END IF;
        SELECT COUNT(*) INTO v_count
        FROM reservations
        WHERE employee_id = NEW.employee_id
          AND reservation_date = NEW.reservation_date
          AND id <> OLD.id
          AND status <> 'anulowana'
          AND NEW.start_time < end_time
          AND NEW.end_time > start_time;
        IF v_count > 0 THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Termin koliduje z inną aktywną rezerwacją tego pracownika.';
        END IF;
    END IF;
END$$

CREATE TRIGGER trg_reservations_after_insert
AFTER INSERT ON reservations
FOR EACH ROW
BEGIN
    INSERT INTO reservation_status_history(reservation_id, old_status, new_status, changed_by)
    VALUES(NEW.id, NULL, NEW.status, NULL);
END$$

CREATE TRIGGER trg_reservations_after_update
AFTER UPDATE ON reservations
FOR EACH ROW
BEGIN
    IF OLD.status <> NEW.status THEN
        INSERT INTO reservation_status_history(reservation_id, old_status, new_status, changed_by)
        VALUES(NEW.id, OLD.status, NEW.status, NULL);
    END IF;
END$$


CREATE TRIGGER trg_users_protect_last_admin_update
BEFORE UPDATE ON users
FOR EACH ROW
BEGIN
    IF OLD.role = 'admin' AND (NEW.role <> 'admin' OR NEW.active = 0) THEN
        IF (SELECT COUNT(*) FROM users WHERE role = 'admin' AND active = 1 AND id <> OLD.id) = 0 THEN
            SIGNAL SQLSTATE '45002'
                SET MESSAGE_TEXT = 'Nie można wyłączyć ani zmienić roli ostatniego aktywnego administratora.';
        END IF;
    END IF;
END$$

CREATE TRIGGER trg_users_protect_last_admin_delete
BEFORE DELETE ON users
FOR EACH ROW
BEGIN
    IF OLD.role = 'admin' THEN
        IF (SELECT COUNT(*) FROM users WHERE role = 'admin' AND active = 1 AND id <> OLD.id) = 0 THEN
            SIGNAL SQLSTATE '45002'
                SET MESSAGE_TEXT = 'Nie można usunąć ostatniego aktywnego administratora.';
        END IF;
    END IF;
END$$


CREATE PROCEDURE sp_create_reservation(
    IN p_user_id INT UNSIGNED,
    IN p_employee_id INT UNSIGNED,
    IN p_service_id INT UNSIGNED,
    IN p_date DATE,
    IN p_start TIME,
    IN p_comment VARCHAR(500),
    OUT p_reservation_id INT UNSIGNED
)
BEGIN
    DECLARE v_duration INT DEFAULT NULL;
    DECLARE v_end TIME;
    DECLARE v_lock_id INT UNSIGNED;
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    SET p_reservation_id = NULL;
    START TRANSACTION;


    SELECT id INTO v_lock_id FROM employees
    WHERE id = p_employee_id AND active = 1 FOR UPDATE;
    IF v_lock_id IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Nie znaleziono aktywnego masażysty.';
    END IF;

    SELECT s.duration INTO v_duration
    FROM services s
    JOIN employee_services es ON es.service_id = s.id
    JOIN employees e ON e.id = es.employee_id
    JOIN users u ON u.id = e.user_id
    WHERE s.id = p_service_id AND e.id = p_employee_id
      AND s.active = 1 AND e.active = 1 AND u.active = 1;
    IF v_duration IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Wybrany masażysta nie wykonuje tej aktywnej usługi.';
    END IF;

    SET v_end = ADDTIME(p_start, SEC_TO_TIME(v_duration * 60));

    IF NOT EXISTS (SELECT 1 FROM users WHERE id = p_user_id AND role = 'client' AND active = 1) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Nie znaleziono aktywnego konta klienta.';
    END IF;

    IF fn_employee_available(p_employee_id, p_service_id, p_date, p_start) = 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Wybrany termin jest niedostępny.';
    END IF;

    INSERT INTO reservations(user_id, employee_id, service_id, reservation_date,
                             start_time, end_time, status, comment)
    VALUES(p_user_id, p_employee_id, p_service_id, p_date,
           p_start, v_end, 'oczekująca', p_comment);

    SET p_reservation_id = LAST_INSERT_ID();
    COMMIT;
END$$

CREATE PROCEDURE sp_change_reservation_status(
    IN p_reservation_id INT UNSIGNED,
    IN p_new_status VARCHAR(20),
    IN p_changed_by INT UNSIGNED
)
BEGIN
    DECLARE v_reservation_id INT UNSIGNED DEFAULT NULL;
    DECLARE v_employee_id INT UNSIGNED DEFAULT NULL;
    DECLARE v_old_status VARCHAR(20) DEFAULT NULL;
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    START TRANSACTION;
    SELECT employee_id, status INTO v_employee_id, v_old_status
    FROM reservations WHERE id = p_reservation_id FOR UPDATE;
    IF v_employee_id IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Rezerwacja nie istnieje.';
    END IF;
    IF p_new_status NOT IN ('oczekująca','potwierdzona','zrealizowana','anulowana') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Nieprawidłowy status rezerwacji.';
    END IF;
    UPDATE reservations SET status = p_new_status WHERE id = p_reservation_id;

    IF p_changed_by IS NOT NULL AND v_old_status <> p_new_status THEN
        UPDATE reservation_status_history
        SET changed_by = p_changed_by
        WHERE reservation_id = p_reservation_id
          AND new_status = p_new_status
        ORDER BY id DESC LIMIT 1;
    END IF;
    COMMIT;
END$$

CREATE PROCEDURE sp_cancel_reservation(
    IN p_reservation_id INT UNSIGNED,
    IN p_changed_by INT UNSIGNED
)
BEGIN
    CALL sp_change_reservation_status(p_reservation_id, 'anulowana', p_changed_by);
END$$

DELIMITER ;


INSERT INTO users(name,surname,email,password,phone,role,active) VALUES
('Anna','Kowalska','admin@masaz.pl','$2y$10$u7x80CNaRTvi2Tkl5L5hZOL/3YKQWAF1CPEN/v65.kKpVaHwAe.5S','500100100','admin',1),
('Piotr','Nowak','piotr.nowak@masaz.pl','$2y$10$u7x80CNaRTvi2Tkl5L5hZOL/3YKQWAF1CPEN/v65.kKpVaHwAe.5S','500200200','employee',1),
('Katarzyna','Wiśniewska','kasia.w@masaz.pl','$2y$10$u7x80CNaRTvi2Tkl5L5hZOL/3YKQWAF1CPEN/v65.kKpVaHwAe.5S','500200201','employee',1),
('Marek','Zieliński','marek.z@masaz.pl','$2y$10$u7x80CNaRTvi2Tkl5L5hZOL/3YKQWAF1CPEN/v65.kKpVaHwAe.5S','500200202','employee',1),
('Jan','Kowalski','jan.kowalski@wp.pl','$2y$10$u7x80CNaRTvi2Tkl5L5hZOL/3YKQWAF1CPEN/v65.kKpVaHwAe.5S','600300300','client',1),
('Maria','Lewandowska','maria.l@wp.pl','$2y$10$u7x80CNaRTvi2Tkl5L5hZOL/3YKQWAF1CPEN/v65.kKpVaHwAe.5S','600300301','client',1),
('Tomasz','Wójcik','tomasz.w@wp.pl','$2y$10$u7x80CNaRTvi2Tkl5L5hZOL/3YKQWAF1CPEN/v65.kKpVaHwAe.5S','600300302','client',1);

INSERT INTO service_categories(name,description) VALUES
('Masaż relaksacyjny','Masaże wyciszające, redukujące stres i napięcie mięśniowe'),
('Masaż leczniczy','Masaże terapeutyczne zalecane przy dolegliwościach kręgosłupa i mięśni'),
('Masaż sportowy','Masaże dla osób aktywnych fizycznie, regeneracyjne i przygotowujące do wysiłku'),
('Masaże specjalistyczne','Masaż twarzy, gorącymi kamieniami oraz masaż dla kobiet w ciąży');

INSERT INTO services(category_id,name,description,duration,price,active) VALUES
(1,'Masaż relaksacyjny całego ciała','Delikatny masaż redukujący stres, olejki zapachowe',60,150.00,1),
(1,'Masaż relaksacyjny pleców','Krótki masaż odprężający partię pleców i karku',30,80.00,1),
(2,'Masaż leczniczy kręgosłupa','Masaż terapeutyczny dla osób z bólami pleców',45,140.00,1),
(2,'Masaż tkanek głębokich','Intensywny masaż rozluźniający głębokie warstwy mięśni',60,180.00,1),
(3,'Masaż sportowy','Masaż regeneracyjny przed/po wysiłku fizycznym',60,170.00,1),
(4,'Masaż gorącymi kamieniami','Masaż z wykorzystaniem rozgrzanych kamieni bazaltowych',90,220.00,1),
(4,'Masaż twarzy i głowy','Relaksujący masaż okolic twarzy, szyi i skóry głowy',30,70.00,1),
(4,'Masaż dla kobiet w ciąży','Delikatny masaż bezpieczny w okresie ciąży',45,130.00,1);

INSERT INTO employees(user_id,description,active) VALUES
(2,'Masażysta z 8-letnim doświadczeniem, specjalizacja: masaż leczniczy i sportowy',1),
(3,'Certyfikowana masażystka, specjalizacja: relaksacja i masaż gorącymi kamieniami',1),
(4,'Fizjoterapeuta i masażysta, specjalizacja: tkanki głębokie i rehabilitacja',1);

INSERT INTO employee_services(employee_id,service_id) VALUES
(1,3),(1,4),(1,5),
(2,1),(2,2),(2,6),(2,7),
(3,3),(3,4),(3,8);

INSERT INTO employee_availability(employee_id,day_of_week,start_time,end_time) VALUES
(1,1,'08:00:00','16:00:00'),(1,2,'08:00:00','16:00:00'),
(1,3,'08:00:00','16:00:00'),(1,4,'08:00:00','16:00:00'),
(1,5,'08:00:00','14:00:00'),
(2,2,'10:00:00','18:00:00'),(2,3,'10:00:00','18:00:00'),
(2,4,'10:00:00','18:00:00'),(2,5,'10:00:00','18:00:00'),
(2,6,'09:00:00','13:00:00'),
(3,1,'09:00:00','17:00:00'),(3,3,'09:00:00','17:00:00'),
(3,5,'09:00:00','17:00:00'),(3,6,'09:00:00','13:00:00');

INSERT INTO employee_absences(employee_id,date_from,date_to,reason)
VALUES(2,'2026-12-22','2026-12-31','Urlop wypoczynkowy');


INSERT INTO reservations(user_id,employee_id,service_id,reservation_date,start_time,end_time,status,comment) VALUES
(5,1,5,'2026-12-01','10:00:00','11:00:00','potwierdzona','Pierwsza wizyta'),
(6,2,1,'2026-12-02','11:00:00','12:00:00','oczekująca',NULL),
(7,3,3,'2026-12-04','10:00:00','10:45:00','zrealizowana','Zalecenie kontynuacji za 2 tygodnie'),
(5,2,6,'2026-12-05','10:30:00','12:00:00','anulowana','Klient odwołał wizytę'),
(6,1,4,'2026-12-07','13:00:00','14:00:00','potwierdzona',NULL);

INSERT INTO admin_logs(admin_id,action,target_table,target_id)
VALUES(1,'Dodano nową usługę: Masaż dla kobiet w ciąży','services',8);

-- Widoki:
-- SELECT * FROM v_active_services;
-- SELECT * FROM v_employees;
-- SELECT * FROM v_reservation_details ORDER BY reservation_date, start_time;
-- SELECT * FROM v_monthly_revenue;
--
-- Funkcje:
-- SELECT fn_service_price(1) AS cena_uslugi;
-- SELECT fn_employee_available(1,5,'2026-12-07','10:00:00') AS czy_dostepny;
-- SELECT fn_month_revenue(2026,12) AS przychod_grudzien;
--
-- Procedura dodająca rezerwację (przykład: masażysta 1, usługa 5):
-- SET @new_reservation_id = NULL;
-- CALL sp_create_reservation(5,1,5,'2026-12-08','10:00:00','Rezerwacja z aplikacji',@new_reservation_id);
-- SELECT @new_reservation_id AS utworzona_rezerwacja;
--
-- Zmiana statusu / anulowanie:
-- CALL sp_change_reservation_status(1,'zrealizowana',1);
-- CALL sp_cancel_reservation(2,1);
