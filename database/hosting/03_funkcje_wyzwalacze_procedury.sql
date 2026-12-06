-- Hosting nie wyszedł ale warto i dać uzyć w phpmyadmin tych 3 plików aby mieć pewnosc że wszystko chodzi spójnie i tak jak powinno --
SET NAMES utf8mb4;

DROP TRIGGER IF EXISTS trg_reservations_before_insert;
DROP TRIGGER IF EXISTS trg_reservations_before_update;
DROP TRIGGER IF EXISTS trg_reservations_after_insert;
DROP TRIGGER IF EXISTS trg_reservations_after_update;
DROP TRIGGER IF EXISTS trg_users_protect_last_admin_update;
DROP TRIGGER IF EXISTS trg_users_protect_last_admin_delete;
DROP PROCEDURE IF EXISTS sp_create_reservation;
DROP PROCEDURE IF EXISTS sp_change_reservation_status;
DROP PROCEDURE IF EXISTS sp_cancel_reservation;
DROP FUNCTION IF EXISTS fn_service_price;
DROP FUNCTION IF EXISTS fn_employee_available;
DROP FUNCTION IF EXISTS fn_month_revenue;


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

-- [ZMIANA] walidacja tylko przy zmianie terminu/pracownika/usługi lub przywróceniu anulowanej rezerwacji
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

-- [DODATEK] ochrona konta: nie wolno wyłączyć, zdegradować ani usunąć ostatniego aktywnego administratora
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

