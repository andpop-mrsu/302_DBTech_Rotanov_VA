<?php

declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

$entity = read_text($_GET, 'entity');
$action = read_text($_GET, 'action');
$doctorId = read_id($_GET, 'doctor');
$id = read_id($_GET, 'id');
$mode = read_text($_GET, 'mode') === 'manual' ? 'manual' : 'booking';

if (!in_array($entity, ['doctor', 'shift', 'procedure'], true)
    || !in_array($action, ['add', 'edit', 'delete'], true)) {
    http_response_code(404);
    exit('Форма не найдена.');
}

$doctor = null;
if ($entity !== 'doctor' || $action !== 'add') {
    $doctor = require_row($db, 'SELECT * FROM doctors WHERE id = ?', [$doctorId]);
}
$back = 'index.php';
$values = [];
$record = null;
$history = false;

if ($entity === 'doctor') {
    $specializations = query($db, 'SELECT * FROM specializations ORDER BY name')->fetchAll();
    $history = $doctor && (bool) query($db, 'SELECT 1 FROM doctor_shifts WHERE doctor_id = ? LIMIT 1', [$doctorId])->fetchColumn();
    $values = [
        'full_name' => $doctor['full_name'] ?? '',
        'specialization_id' => $doctor['specialization_id'] ?? '',
        'phone' => $doctor['phone'] ?? '',
        'hired_on' => $doctor['hired_on'] ?? date('Y-m-d'),
        'dismissed_on' => $doctor['dismissed_on'] ?? '',
        'salary_percent' => isset($doctor) ? number_format($doctor['salary_rate_bp'] / 100, 2, '.', '') : '30',
    ];
    if ($action === 'delete' && $history) {
        $values['dismissed_on'] = $doctor['dismissed_on'] ?? max(date('Y-m-d'), $doctor['hired_on']);
    }
} elseif ($entity === 'shift') {
    $back .= '?section=shifts&doctor=' . $doctorId;
    if ($action !== 'add') {
        $record = require_row($db, 'SELECT * FROM doctor_shifts WHERE id = ? AND doctor_id = ?', [$id, $doctorId]);
    }
    $values = [
        'work_date' => $record['work_date'] ?? date('Y-m-d'),
        'start_time' => minutes_to_time((int) ($record['start_min'] ?? 540)),
        'end_time' => minutes_to_time((int) ($record['end_min'] ?? 1080)),
    ];
} else {
    $back .= '?section=procedures&doctor=' . $doctorId;
    if ($action !== 'add') {
        $record = require_row($db, 'SELECT p.*, sh.work_date, s.name AS service, pt.full_name AS patient
            FROM performed_procedures p
            JOIN appointments a ON a.id = p.appointment_id
            JOIN doctor_shifts sh ON sh.id = a.shift_id
            JOIN services s ON s.id = a.service_id
            JOIN patients pt ON pt.id = a.patient_id
            WHERE p.appointment_id = ? AND sh.doctor_id = ?', [$id, $doctorId]);
    }
    if ($action === 'add') {
        $bookings = query($db, 'SELECT a.id, sh.work_date, a.start_min, s.name AS service, pt.full_name AS patient,
            s.price_kopeck FROM appointments a
            JOIN doctor_shifts sh ON sh.id = a.shift_id
            JOIN services s ON s.id = a.service_id
            JOIN patients pt ON pt.id = a.patient_id
            LEFT JOIN performed_procedures p ON p.appointment_id = a.id
            WHERE sh.doctor_id = ? AND a.status = ? AND p.appointment_id IS NULL ORDER BY sh.work_date, a.start_min',
            [$doctorId, 'booked'])->fetchAll();
        $shifts = query($db, 'SELECT * FROM doctor_shifts WHERE doctor_id = ? ORDER BY work_date DESC', [$doctorId])->fetchAll();
        $services = query($db, 'SELECT * FROM services WHERE is_active = ? ORDER BY name', [1])->fetchAll();
        $patients = query($db, 'SELECT * FROM patients ORDER BY full_name')->fetchAll();
        if (!$bookings) {
            $mode = 'manual';
        }
    }
    $values = [
        'appointment_id' => '',
        'shift_id' => '',
        'service_id' => '',
        'patient_id' => '',
        'time' => $record ? substr($record['performed_at'], 11, 5) : '',
        'price' => $record ? number_format($record['price_kopeck'] / 100, 2, '.', '') : '',
    ];
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach (array_keys($values) as $key) {
        $values[$key] = read_text($_POST, $key);
    }
    try {
        if (!hash_equals($_SESSION['token'], read_text($_POST, 'token'))) {
            throw new InvalidArgumentException('Обновите страницу и повторите операцию.');
        }
        $db->beginTransaction();
        if ($action === 'delete') {
            if ($entity === 'doctor') {
                if ($history) {
                    if (!valid_date($values['dismissed_on']) || $values['dismissed_on'] < $doctor['hired_on']) {
                        throw new InvalidArgumentException('Укажите корректную дату увольнения.');
                    }
                    query($db, 'UPDATE doctors SET dismissed_on = ? WHERE id = ?', [$values['dismissed_on'], $doctorId]);
                } else {
                    query($db, 'DELETE FROM doctors WHERE id = ?', [$doctorId]);
                }
            } elseif ($entity === 'shift') {
                query($db, 'DELETE FROM doctor_shifts WHERE id = ? AND doctor_id = ?', [$id, $doctorId]);
            } else {
                query($db, 'DELETE FROM performed_procedures WHERE appointment_id = ?', [$id]);
            }
        } elseif ($entity === 'doctor') {
            if (!preg_match('/^\S+\s+\S/u', $values['full_name'])) {
                throw new InvalidArgumentException('Укажите фамилию и имя врача.');
            }
            if (strlen($values['phone']) < 7 || strlen($values['phone']) > 20) {
                throw new InvalidArgumentException('Укажите телефон длиной от 7 до 20 символов.');
            }
            if (!valid_date($values['hired_on'])
                || ($values['dismissed_on'] !== '' && (!valid_date($values['dismissed_on']) || $values['dismissed_on'] < $values['hired_on']))) {
                throw new InvalidArgumentException('Проверьте даты приёма на работу и увольнения.');
            }
            $rate = decimal_to_integer($values['salary_percent'], 10000);
            $params = [$values['specialization_id'], $values['full_name'], $values['phone'], $values['hired_on'],
                $values['dismissed_on'] === '' ? null : $values['dismissed_on'], $rate];
            if ($action === 'add') {
                query($db, 'INSERT INTO doctors (specialization_id, full_name, phone, hired_on, dismissed_on, salary_rate_bp)
                    VALUES (?, ?, ?, ?, ?, ?)', $params);
            } else {
                $params[] = $doctorId;
                query($db, 'UPDATE doctors SET specialization_id = ?, full_name = ?, phone = ?, hired_on = ?,
                    dismissed_on = ?, salary_rate_bp = ? WHERE id = ?', $params);
            }
        } elseif ($entity === 'shift') {
            if (!valid_date($values['work_date'])) {
                throw new InvalidArgumentException('Укажите корректную дату смены.');
            }
            $start = time_to_minutes($values['start_time']);
            $end = time_to_minutes($values['end_time'], true);
            if ($end <= $start) {
                throw new InvalidArgumentException('Окончание смены должно быть позже начала.');
            }
            if ($action === 'add') {
                query($db, 'INSERT INTO doctor_shifts (doctor_id, work_date, start_min, end_min) VALUES (?, ?, ?, ?)',
                    [$doctorId, $values['work_date'], $start, $end]);
            } else {
                query($db, 'UPDATE doctor_shifts SET work_date = ?, start_min = ?, end_min = ? WHERE id = ? AND doctor_id = ?',
                    [$values['work_date'], $start, $end, $id, $doctorId]);
            }
        } else {
            $price = decimal_to_integer($values['price'], 1000000000);
            if ($action === 'edit') {
                $time = minutes_to_time(time_to_minutes($values['time']));
                query($db, 'UPDATE performed_procedures SET performed_at = ?, price_kopeck = ? WHERE appointment_id = ?',
                    [$record['work_date'] . ' ' . $time . ':00', $price, $id]);
            } else {
                if ($mode === 'booking') {
                    $booking = query($db, 'SELECT a.*, sh.work_date FROM appointments a
                        JOIN doctor_shifts sh ON sh.id = a.shift_id
                        LEFT JOIN performed_procedures p ON p.appointment_id = a.id
                        WHERE a.id = ? AND sh.doctor_id = ? AND a.status = ? AND p.appointment_id IS NULL',
                        [$values['appointment_id'], $doctorId, 'booked'])->fetch();
                    if (!$booking) {
                        throw new InvalidArgumentException('Выберите свободную запись на приём этого врача.');
                    }
                    $appointmentId = $booking['id'];
                    $workDate = $booking['work_date'];
                    $start = $values['time'] === '' ? (int) $booking['start_min'] : time_to_minutes($values['time']);
                } else {
                    $shift = query($db, 'SELECT * FROM doctor_shifts WHERE id = ? AND doctor_id = ?',
                        [$values['shift_id'], $doctorId])->fetch();
                    $service = query($db, 'SELECT * FROM services WHERE id = ? AND is_active = ?', [$values['service_id'], 1])->fetch();
                    if (!$shift || !$service) {
                        throw new InvalidArgumentException('Выберите смену данного врача и действующую услугу.');
                    }
                    $start = time_to_minutes($values['time']);
                    $workDate = $shift['work_date'];
                    query($db, 'INSERT INTO appointments (shift_id, patient_id, service_id, start_min, duration_min)
                        VALUES (?, ?, ?, ?, ?)', [$shift['id'], $values['patient_id'], $service['id'], $start, $service['duration_min']]);
                    $appointmentId = $db->lastInsertId();
                }
                $rate = query($db, 'SELECT salary_rate_bp FROM doctors WHERE id = ?', [$doctorId])->fetchColumn();
                query($db, 'INSERT INTO performed_procedures (appointment_id, performed_at, price_kopeck, salary_rate_bp)
                    VALUES (?, ?, ?, ?)', [$appointmentId, $workDate . ' ' . minutes_to_time($start) . ':00', $price, $rate]);
            }
        }
        $db->commit();
        redirect($back);
    } catch (InvalidArgumentException $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $error = $exception->getMessage();
    } catch (PDOException $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $error = database_error($exception);
    }
}

$titles = ['add' => 'Добавление', 'edit' => 'Редактирование', 'delete' => 'Удаление'];
$objects = ['doctor' => 'врача', 'shift' => 'смены', 'procedure' => 'оказанной услуги'];
$pageTitle = $titles[$action] . ' ' . $objects[$entity];
require __DIR__ . '/../templates/header.php';
?>
<?php if ($doctor && $entity !== 'doctor'): ?>
    <p class="muted"><?= e($doctor['full_name']) ?></p>
<?php endif; ?>
<?php if ($error !== ''): ?>
    <p class="message message-error"><?= e($error) ?></p>
<?php endif; ?>

<?php if ($entity === 'procedure' && $action === 'add'): ?>
    <p class="actions">
        <?php if ($bookings): ?>
            <a href="form.php?entity=procedure&amp;action=add&amp;doctor=<?= e($doctorId) ?>&amp;mode=booking">По существующей записи</a>
        <?php endif; ?>
        <a href="form.php?entity=procedure&amp;action=add&amp;doctor=<?= e($doctorId) ?>&amp;mode=manual">Без предварительной записи</a>
    </p>
<?php endif; ?>

<form method="post">
    <input type="hidden" name="token" value="<?= e($_SESSION['token']) ?>">
    <?php if ($action === 'delete'): ?>
        <?php if ($entity === 'doctor' && $history): ?>
            <p>У врача <?= e($doctor['full_name']) ?> есть история работы. Укажите дату увольнения. Данные врача и его услуг будут сохранены.</p>
            <div class="field">
                <label for="dismissed_on">Дата увольнения</label>
                <input type="date" id="dismissed_on" name="dismissed_on" required value="<?= e($values['dismissed_on']) ?>">
            </div>
        <?php elseif ($entity === 'doctor'): ?>
            <p>Удалить врача <?= e($doctor['full_name']) ?>?</p>
        <?php elseif ($entity === 'shift'): ?>
            <p>Удалить смену на <?= e($record['work_date']) ?>?</p>
        <?php else: ?>
            <p>Удалить оказанную услугу «<?= e($record['service']) ?>» от <?= e($record['performed_at']) ?>?</p>
            <p>Исходная запись на приём сохранится.</p>
        <?php endif; ?>
        <button class="delete-button" type="submit">Подтвердить удаление</button>
    <?php elseif ($entity === 'doctor'): ?>
        <div class="field">
            <label for="full_name">Фамилия, имя, отчество</label>
            <input type="text" id="full_name" name="full_name" required value="<?= e($values['full_name']) ?>">
        </div>
        <div class="field">
            <label for="specialization_id">Специализация</label>
            <select id="specialization_id" name="specialization_id" required>
                <option value="">Выберите специализацию</option>
                <?php foreach ($specializations as $item): ?>
                    <option value="<?= e($item['id']) ?>" <?= (string) $item['id'] === (string) $values['specialization_id'] ? 'selected' : '' ?>><?= e($item['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="phone">Телефон</label>
            <input type="tel" id="phone" name="phone" minlength="7" maxlength="20" required value="<?= e($values['phone']) ?>">
        </div>
        <div class="field">
            <label for="hired_on">Дата приёма на работу</label>
            <input type="date" id="hired_on" name="hired_on" required value="<?= e($values['hired_on']) ?>">
        </div>
        <div class="field">
            <label for="dismissed_on">Дата увольнения</label>
            <input type="date" id="dismissed_on" name="dismissed_on" value="<?= e($values['dismissed_on']) ?>">
        </div>
        <div class="field">
            <label for="salary_percent">Процент от оказанных услуг</label>
            <input type="number" id="salary_percent" name="salary_percent" required min="0" max="100" step="0.01" value="<?= e($values['salary_percent']) ?>">
        </div>
        <button type="submit">Сохранить</button>
    <?php elseif ($entity === 'shift'): ?>
        <div class="field">
            <label for="work_date">Дата</label>
            <input type="date" id="work_date" name="work_date" required value="<?= e($values['work_date']) ?>">
        </div>
        <div class="field">
            <label for="start_time">Начало работы (ЧЧ:ММ)</label>
            <input type="text" id="start_time" name="start_time" required maxlength="5" value="<?= e($values['start_time']) ?>">
        </div>
        <div class="field">
            <label for="end_time">Окончание работы (ЧЧ:ММ)</label>
            <input type="text" id="end_time" name="end_time" required maxlength="5" value="<?= e($values['end_time']) ?>">
        </div>
        <button type="submit">Сохранить</button>
    <?php else: ?>
        <?php if ($action === 'edit'): ?>
            <p>Услуга: <?= e($record['service']) ?><br>Пациент: <?= e($record['patient']) ?><br>Дата: <?= e($record['work_date']) ?></p>
        <?php elseif ($mode === 'booking'): ?>
            <div class="field">
                <label for="appointment_id">Запись на приём</label>
                <select id="appointment_id" name="appointment_id" required>
                    <option value="">Выберите запись</option>
                    <?php foreach ($bookings as $item): ?>
                        <option value="<?= e($item['id']) ?>" <?= (string) $item['id'] === (string) $values['appointment_id'] ? 'selected' : '' ?>>
                            <?= e($item['work_date'] . ' ' . minutes_to_time((int) $item['start_min']) . ' — ' . $item['patient'] . ', ' . $item['service'] . ' (' . number_format($item['price_kopeck'] / 100, 2, ',', ' ') . ' руб.)') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        <?php else: ?>
            <?php if (!$shifts): ?>
                <p>Сначала <a href="form.php?entity=shift&amp;action=add&amp;doctor=<?= e($doctorId) ?>">добавьте смену</a> в график врача.</p>
            <?php endif; ?>
            <div class="field">
                <label for="shift_id">Дата и смена</label>
                <select id="shift_id" name="shift_id" required>
                    <option value="">Выберите смену</option>
                    <?php foreach ($shifts as $item): ?>
                        <option value="<?= e($item['id']) ?>" <?= (string) $item['id'] === (string) $values['shift_id'] ? 'selected' : '' ?>>
                            <?= e($item['work_date'] . ' (' . minutes_to_time((int) $item['start_min']) . '–' . minutes_to_time((int) $item['end_min']) . ')') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="patient_id">Пациент</label>
                <select id="patient_id" name="patient_id" required>
                    <option value="">Выберите пациента</option>
                    <?php foreach ($patients as $item): ?>
                        <option value="<?= e($item['id']) ?>" <?= (string) $item['id'] === (string) $values['patient_id'] ? 'selected' : '' ?>><?= e($item['full_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="service_id">Услуга</label>
                <select id="service_id" name="service_id" required>
                    <option value="">Выберите услугу</option>
                    <?php foreach ($services as $item): ?>
                        <option value="<?= e($item['id']) ?>" <?= (string) $item['id'] === (string) $values['service_id'] ? 'selected' : '' ?>><?= e($item['name'] . ' (' . number_format($item['price_kopeck'] / 100, 2, ',', ' ') . ' руб.)') ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        <?php endif; ?>
        <div class="field">
            <label for="time">Время (ЧЧ:ММ)</label>
            <input type="text" id="time" name="time" maxlength="5" <?= $action === 'add' && $mode === 'booking' ? '' : 'required' ?> value="<?= e($values['time']) ?>">
            <?php if ($action === 'add' && $mode === 'booking'): ?><span class="hint">Если оставить пустым, будет использовано время записи.</span><?php endif; ?>
        </div>
        <div class="field">
            <label for="price">Стоимость, руб.</label>
            <input type="number" id="price" name="price" required min="0" max="10000000" step="0.01" value="<?= e($values['price']) ?>">
        </div>
        <button type="submit">Сохранить</button>
    <?php endif; ?>
    <a class="cancel" href="<?= e($back) ?>">Отмена</a>
</form>

<?php require __DIR__ . '/../templates/footer.php'; ?>
