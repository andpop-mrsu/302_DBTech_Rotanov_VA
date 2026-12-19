<?php

declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

$section = read_text($_GET, 'section');
$doctorId = read_id($_GET, 'doctor');
$doctor = null;
if ($section === 'shifts' || $section === 'procedures') {
    $doctor = require_row($db, 'SELECT * FROM doctors WHERE id = ?', [$doctorId]);
}

if ($section === 'shifts') {
    $pageTitle = 'График работы';
    $rows = query($db, 'SELECT * FROM doctor_shifts WHERE doctor_id = ? ORDER BY work_date', [$doctorId])->fetchAll();
} elseif ($section === 'procedures') {
    $pageTitle = 'Оказанные услуги';
    $rows = query($db, 'SELECT p.*, s.name AS service, pt.full_name AS patient
        FROM performed_procedures p
        JOIN appointments a ON a.id = p.appointment_id
        JOIN doctor_shifts sh ON sh.id = a.shift_id
        JOIN services s ON s.id = a.service_id
        JOIN patients pt ON pt.id = a.patient_id
        WHERE sh.doctor_id = ? ORDER BY p.performed_at, p.appointment_id', [$doctorId])->fetchAll();
} else {
    $section = 'doctors';
    $pageTitle = 'Врачи клиники';
    $rows = query($db, 'SELECT d.*, sp.name AS specialization FROM doctors d
        JOIN specializations sp ON sp.id = d.specialization_id')->fetchAll();
    usort($rows, function (array $a, array $b): int {
        return strcmp(name_sort_key($a['full_name']), name_sort_key($b['full_name']));
    });
}
require __DIR__ . '/../templates/header.php';
?>
<?php if ($doctor): ?>
    <p class="muted"><?= e($doctor['full_name']) ?></p>
    <p><a href="index.php">← К списку врачей</a></p>
<?php endif; ?>

<?php if ($section === 'doctors'): ?>
    <div class="table-wrap">
        <table>
            <thead>
            <tr><th>ФИО</th><th>Специализация</th><th>Телефон</th><th>Статус</th><th>Действия</th></tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $row): ?>
                <tr>
                    <td><?= e($row['full_name']) ?></td>
                    <td><?= e($row['specialization']) ?></td>
                    <td><?= e($row['phone']) ?></td>
                    <td><?= $row['dismissed_on'] ? 'Уволен(а) ' . e($row['dismissed_on']) : 'Работает' ?></td>
                    <td class="actions">
                        <a href="form.php?entity=doctor&amp;action=edit&amp;doctor=<?= e($row['id']) ?>">Редактировать</a>
                        <a class="danger" href="form.php?entity=doctor&amp;action=delete&amp;doctor=<?= e($row['id']) ?>">Удалить</a>
                        <a href="index.php?section=shifts&amp;doctor=<?= e($row['id']) ?>">График</a>
                        <a href="index.php?section=procedures&amp;doctor=<?= e($row['id']) ?>">Оказанные услуги</a>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$rows): ?><tr><td colspan="5">Нет записей.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <p><a class="button" href="form.php?entity=doctor&amp;action=add">Добавить</a></p>
<?php elseif ($section === 'shifts'): ?>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Дата</th><th>Начало</th><th>Окончание</th><th>Действия</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $row): ?>
                <tr>
                    <td><?= e($row['work_date']) ?></td>
                    <td><?= e(minutes_to_time((int) $row['start_min'])) ?></td>
                    <td><?= e(minutes_to_time((int) $row['end_min'])) ?></td>
                    <td class="actions">
                        <a href="form.php?entity=shift&amp;action=edit&amp;doctor=<?= e($doctorId) ?>&amp;id=<?= e($row['id']) ?>">Редактировать</a>
                        <a class="danger" href="form.php?entity=shift&amp;action=delete&amp;doctor=<?= e($doctorId) ?>&amp;id=<?= e($row['id']) ?>">Удалить</a>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$rows): ?><tr><td colspan="4">График пуст.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <p><a class="button" href="form.php?entity=shift&amp;action=add&amp;doctor=<?= e($doctorId) ?>">Добавить</a></p>
<?php else: ?>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Дата и время</th><th>Услуга</th><th>Пациент</th><th>Стоимость, руб.</th><th>Действия</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $row): ?>
                <tr>
                    <td><?= e($row['performed_at']) ?></td>
                    <td><?= e($row['service']) ?></td>
                    <td><?= e($row['patient']) ?></td>
                    <td><?= e(number_format($row['price_kopeck'] / 100, 2, ',', ' ')) ?></td>
                    <td class="actions">
                        <a href="form.php?entity=procedure&amp;action=edit&amp;doctor=<?= e($doctorId) ?>&amp;id=<?= e($row['appointment_id']) ?>">Редактировать</a>
                        <a class="danger" href="form.php?entity=procedure&amp;action=delete&amp;doctor=<?= e($doctorId) ?>&amp;id=<?= e($row['appointment_id']) ?>">Удалить</a>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$rows): ?><tr><td colspan="5">Нет оказанных услуг.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <p><a class="button" href="form.php?entity=procedure&amp;action=add&amp;doctor=<?= e($doctorId) ?>">Добавить</a></p>
<?php endif; ?>
<?php require __DIR__ . '/../templates/footer.php'; ?>
