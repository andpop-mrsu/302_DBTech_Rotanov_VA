PRAGMA foreign_keys = ON;
BEGIN;

CREATE TABLE specializations (
    id   INTEGER PRIMARY KEY,
    name TEXT    NOT NULL UNIQUE CHECK (length(trim(name)) > 0)
) STRICT;

CREATE TABLE doctors (
    id                INTEGER PRIMARY KEY,
    specialization_id INTEGER NOT NULL REFERENCES specializations (id) ON DELETE RESTRICT,
    full_name         TEXT    NOT NULL CHECK (length(trim(full_name)) > 0),
    phone             TEXT    NOT NULL UNIQUE CHECK (length(trim(phone)) BETWEEN 7 AND 20),
    hired_on          TEXT    NOT NULL CHECK (date(hired_on, '+0 days') IS hired_on),
    dismissed_on      TEXT    CHECK (dismissed_on IS NULL OR
                             (date(dismissed_on, '+0 days') IS dismissed_on AND dismissed_on >= hired_on)),
    salary_rate_bp    INTEGER NOT NULL DEFAULT 3000 CHECK (salary_rate_bp BETWEEN 0 AND 10000)
) STRICT;

CREATE TABLE service_categories (
    id   INTEGER PRIMARY KEY,
    name TEXT    NOT NULL UNIQUE CHECK (length(trim(name)) > 0)
) STRICT;

CREATE TABLE services (
    id           INTEGER PRIMARY KEY,
    category_id  INTEGER NOT NULL REFERENCES service_categories (id) ON DELETE RESTRICT,
    name         TEXT    NOT NULL CHECK (length(trim(name)) > 0),
    duration_min INTEGER NOT NULL CHECK (duration_min BETWEEN 1 AND 1440),
    price_kopeck INTEGER NOT NULL CHECK (price_kopeck BETWEEN 0 AND 1000000000),
    is_active    INTEGER NOT NULL DEFAULT 1 CHECK (is_active IN (0, 1)),
    UNIQUE (category_id, name)
) STRICT;

CREATE TABLE patients (
    id        INTEGER PRIMARY KEY,
    full_name TEXT    NOT NULL CHECK (length(trim(full_name)) > 0),
    phone     TEXT    NOT NULL CHECK (length(trim(phone)) BETWEEN 7 AND 20)
) STRICT;

CREATE TABLE doctor_shifts (
    id        INTEGER PRIMARY KEY,
    doctor_id INTEGER NOT NULL REFERENCES doctors (id) ON DELETE RESTRICT,
    work_date TEXT    NOT NULL CHECK (date(work_date, '+0 days') IS work_date),
    start_min INTEGER NOT NULL CHECK (start_min BETWEEN 0 AND 1439),
    end_min   INTEGER NOT NULL CHECK (end_min BETWEEN 1 AND 1440),
    UNIQUE (doctor_id, work_date),
    CHECK (end_min > start_min)
) STRICT;

CREATE TABLE appointments (
    id           INTEGER PRIMARY KEY,
    shift_id     INTEGER NOT NULL REFERENCES doctor_shifts (id) ON DELETE RESTRICT,
    patient_id   INTEGER NOT NULL REFERENCES patients (id) ON DELETE RESTRICT,
    service_id   INTEGER NOT NULL REFERENCES services (id) ON DELETE RESTRICT,
    start_min    INTEGER NOT NULL CHECK (start_min BETWEEN 0 AND 1439),
    duration_min INTEGER NOT NULL CHECK (duration_min BETWEEN 1 AND 1440),
    status       TEXT    NOT NULL DEFAULT 'booked' CHECK (status IN ('booked', 'cancelled', 'no_show')),
    CHECK (start_min + duration_min <= 1440)
) STRICT;
CREATE TABLE performed_procedures (
    appointment_id INTEGER PRIMARY KEY REFERENCES appointments (id) ON DELETE RESTRICT,
    performed_at   TEXT    NOT NULL CHECK (datetime(performed_at, '+0 seconds') IS performed_at),
    price_kopeck   INTEGER NOT NULL CHECK (price_kopeck BETWEEN 0 AND 1000000000),
    salary_rate_bp INTEGER NOT NULL CHECK (salary_rate_bp BETWEEN 0 AND 10000)
) STRICT;

CREATE INDEX idx_appointments_shift_start ON appointments (shift_id, start_min);
CREATE INDEX idx_appointments_patient ON appointments (patient_id);
CREATE INDEX idx_appointments_service ON appointments (service_id);
CREATE TRIGGER doctors_keep_history_delete
BEFORE DELETE ON doctors
BEGIN
    SELECT RAISE(ABORT, 'Set dismissed_on instead of deleting a doctor');
END;

CREATE TRIGGER doctors_employment_dates_update
BEFORE UPDATE OF hired_on, dismissed_on ON doctors
WHEN EXISTS (
    SELECT 1
    FROM doctor_shifts AS sh
    JOIN appointments AS a ON a.shift_id = sh.id
    WHERE sh.doctor_id = OLD.id AND a.status <> 'cancelled'
      AND (sh.work_date < NEW.hired_on OR sh.work_date > NEW.dismissed_on)
)
BEGIN
    SELECT RAISE(ABORT, 'Employment dates exclude a non-cancelled appointment');
END;

CREATE TRIGGER shifts_validate_insert
BEFORE INSERT ON doctor_shifts
WHEN NOT EXISTS (
    SELECT 1 FROM doctors AS d
    WHERE d.id = NEW.doctor_id AND NEW.work_date >= d.hired_on
      AND (d.dismissed_on IS NULL OR NEW.work_date <= d.dismissed_on)
)
BEGIN
    SELECT RAISE(ABORT, 'Shift is outside the employment period');
END;

CREATE TRIGGER shifts_validate_update
BEFORE UPDATE ON doctor_shifts
BEGIN
    SELECT RAISE(ABORT, 'Shift is outside the employment period')
    WHERE NOT EXISTS (
        SELECT 1 FROM doctors AS d
        WHERE d.id = NEW.doctor_id AND NEW.work_date >= d.hired_on
          AND (d.dismissed_on IS NULL OR NEW.work_date <= d.dismissed_on)
    );

    SELECT RAISE(ABORT, 'Shift change conflicts with existing appointments')
    WHERE EXISTS (
        SELECT 1 FROM appointments AS a
        WHERE a.shift_id = OLD.id
          AND (NEW.doctor_id <> OLD.doctor_id OR NEW.work_date <> OLD.work_date
               OR (a.status <> 'cancelled' AND
                   (a.start_min < NEW.start_min OR a.start_min + a.duration_min > NEW.end_min)))
    );
END;
CREATE TRIGGER appointments_validate_insert
BEFORE INSERT ON appointments
BEGIN
    SELECT RAISE(ABORT, 'Select an active service and use its duration')
    WHERE NOT EXISTS (
        SELECT 1 FROM services AS s
        WHERE s.id = NEW.service_id AND s.is_active = 1 AND s.duration_min = NEW.duration_min
    );

    SELECT RAISE(ABORT, 'Appointment is outside the shift or employment period')
    WHERE NOT EXISTS (
        SELECT 1 FROM doctor_shifts AS sh JOIN doctors AS d ON d.id = sh.doctor_id
        WHERE sh.id = NEW.shift_id
          AND NEW.start_min >= sh.start_min AND NEW.start_min + NEW.duration_min <= sh.end_min
          AND sh.work_date >= d.hired_on AND (d.dismissed_on IS NULL OR sh.work_date <= d.dismissed_on)
    );

    SELECT RAISE(ABORT, 'Appointment overlaps another appointment')
    WHERE NEW.status <> 'cancelled' AND EXISTS (
        SELECT 1 FROM appointments AS a
        WHERE a.shift_id = NEW.shift_id AND a.status <> 'cancelled'
          AND a.start_min < NEW.start_min + NEW.duration_min
          AND NEW.start_min < a.start_min + a.duration_min
    );
END;

CREATE TRIGGER appointments_validate_update
BEFORE UPDATE ON appointments
BEGIN
    SELECT RAISE(ABORT, 'A performed appointment cannot be changed')
    WHERE EXISTS (SELECT 1 FROM performed_procedures WHERE appointment_id = OLD.id);

    SELECT RAISE(ABORT, 'Select an active service and use its duration')
    WHERE NEW.status = 'booked'
      AND (NEW.service_id <> OLD.service_id OR NEW.duration_min <> OLD.duration_min
           OR OLD.status <> 'booked')
      AND NOT EXISTS (
          SELECT 1 FROM services AS s
          WHERE s.id = NEW.service_id AND s.is_active = 1 AND s.duration_min = NEW.duration_min
      );

    SELECT RAISE(ABORT, 'Appointment is outside the shift or employment period')
    WHERE NEW.status <> 'cancelled' AND NOT EXISTS (
        SELECT 1 FROM doctor_shifts AS sh JOIN doctors AS d ON d.id = sh.doctor_id
        WHERE sh.id = NEW.shift_id
          AND NEW.start_min >= sh.start_min AND NEW.start_min + NEW.duration_min <= sh.end_min
          AND sh.work_date >= d.hired_on AND (d.dismissed_on IS NULL OR sh.work_date <= d.dismissed_on)
    );

    SELECT RAISE(ABORT, 'Appointment overlaps another appointment')
    WHERE NEW.status <> 'cancelled' AND EXISTS (
        SELECT 1 FROM appointments AS a
        WHERE a.id <> OLD.id AND a.shift_id = NEW.shift_id AND a.status <> 'cancelled'
          AND a.start_min < NEW.start_min + NEW.duration_min
          AND NEW.start_min < a.start_min + a.duration_min
    );
END;

CREATE TRIGGER procedures_validate_insert
BEFORE INSERT ON performed_procedures
WHEN NOT EXISTS (
    SELECT 1
    FROM appointments AS a
    JOIN doctor_shifts AS sh ON sh.id = a.shift_id
    JOIN doctors AS d ON d.id = sh.doctor_id
    WHERE a.id = NEW.appointment_id AND a.status = 'booked'
      AND date(NEW.performed_at) = sh.work_date
      AND NEW.salary_rate_bp = d.salary_rate_bp
)
BEGIN
    SELECT RAISE(ABORT, 'Procedure requires a booking, its work date and the current doctor rate');
END;

CREATE TRIGGER procedures_keep_appointment_update
BEFORE UPDATE ON performed_procedures
WHEN NEW.appointment_id <> OLD.appointment_id
  OR date(NEW.performed_at) <> date(OLD.performed_at)
  OR NEW.salary_rate_bp <> OLD.salary_rate_bp
BEGIN
    SELECT RAISE(ABORT, 'Procedure booking, work date and stored rate cannot be changed');
END;

CREATE VIEW appointment_register AS
SELECT a.id AS appointment_id, a.patient_id, sh.doctor_id, a.service_id, sh.work_date,
       a.start_min, a.start_min + a.duration_min AS end_min,
       CASE WHEN p.appointment_id IS NOT NULL THEN 'completed' ELSE a.status END AS status
FROM appointments AS a
JOIN doctor_shifts AS sh ON sh.id = a.shift_id
LEFT JOIN performed_procedures AS p ON p.appointment_id = a.id;

CREATE VIEW procedure_ledger AS
SELECT p.appointment_id, sh.doctor_id, a.service_id, p.performed_at, p.price_kopeck,
       p.salary_rate_bp,
       (p.price_kopeck * p.salary_rate_bp + 5000) / 10000 AS salary_kopeck
FROM performed_procedures AS p
JOIN appointments AS a ON a.id = p.appointment_id
JOIN doctor_shifts AS sh ON sh.id = a.shift_id;

CREATE VIEW daily_service_statistics AS
SELECT date(performed_at) AS work_date, doctor_id, service_id,
       count(*) AS procedure_count, sum(price_kopeck) AS revenue_kopeck,
       sum(salary_kopeck) AS salary_kopeck
FROM procedure_ledger
GROUP BY date(performed_at), doctor_id, service_id;
INSERT INTO specializations (id, name) VALUES
    (1, 'Стоматолог-терапевт'), (2, 'Стоматолог-хирург'), (3, 'Ортодонт');

INSERT INTO doctors (id, specialization_id, full_name, phone, hired_on, dismissed_on, salary_rate_bp) VALUES
    (1, 1, 'Анна Волкова', '+70000000001', '2024-05-13', NULL, 3500),
    (2, 2, 'Илья Соколов', '+70000000002', '2023-08-21', NULL, 4000),
    (3, 3, 'Елена Крылова', '+70000000003', '2024-01-15', '2026-11-30', 3250);

INSERT INTO service_categories (id, name) VALUES
    (1, 'Терапевтическая стоматология'), (2, 'Хирургическая стоматология'),
    (3, 'Имплантация'), (4, 'Ортодонтия');

INSERT INTO services (id, category_id, name, duration_min, price_kopeck) VALUES
    (1, 1, 'Лечение кариеса', 45, 490000),
    (2, 1, 'Профессиональная гигиена', 60, 560000),
    (3, 2, 'Удаление зуба', 40, 390000),
    (4, 3, 'Установка импланта', 90, 2950000),
    (5, 4, 'Консультация ортодонта', 30, 180000);

INSERT INTO patients (id, full_name, phone) VALUES
    (1, 'Михаил Орлов', '+70000000101'), (2, 'Нина Лебедева', '+70000000102'),
    (3, 'Софья Миронова', '+70000000103'), (4, 'Павел Власов', '+70000000104');

INSERT INTO doctor_shifts (id, doctor_id, work_date, start_min, end_min) VALUES
    (1, 1, '2026-11-27', 540, 1020), (2, 2, '2026-11-27', 540, 1020),
    (3, 3, '2026-11-30', 600, 960), (4, 1, '2026-12-10', 540, 1020),
    (5, 2, '2026-12-10', 600, 1080);

INSERT INTO appointments (id, shift_id, patient_id, service_id, start_min, duration_min) VALUES
    (1, 1, 1, 1, 540, 45), (2, 1, 2, 2, 585, 60), (3, 2, 3, 4, 600, 90),
    (4, 3, 4, 5, 630, 30), (5, 4, 1, 2, 540, 60), (6, 5, 2, 3, 600, 40);

INSERT INTO appointments (id, shift_id, patient_id, service_id, start_min, duration_min, status) VALUES
    (7, 4, 3, 1, 540, 45, 'cancelled'), (8, 2, 4, 3, 720, 40, 'no_show');

INSERT INTO performed_procedures (appointment_id, performed_at, price_kopeck, salary_rate_bp) VALUES
    (1, '2026-11-27 09:00:00', 490000, 3500), (2, '2026-11-27 09:45:00', 530000, 3500),
    (3, '2026-11-27 10:00:00', 2950000, 4000), (4, '2026-11-30 10:30:00', 180000, 3250);

COMMIT;
