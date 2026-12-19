<?php

declare(strict_types=1);

date_default_timezone_set('Europe/Moscow');
session_start();

$db = new PDO('sqlite:' . dirname(__DIR__) . '/data/clinic.db');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec('PRAGMA foreign_keys = ON');
$db->exec('PRAGMA busy_timeout = 5000');

if (!isset($_SESSION['token'])) {
    $_SESSION['token'] = bin2hex(random_bytes(32));
}

function query(PDO $db, string $sql, array $params = []): PDOStatement
{
    $statement = $db->prepare($sql);
    $statement->execute($params);
    return $statement;
}

function e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function read_text(array $source, string $key): string
{
    $value = $source[$key] ?? '';
    return is_string($value) ? trim($value) : '';
}

function read_id(array $source, string $key): int
{
    return (int) filter_var(read_text($source, $key), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
}

function redirect(string $url): void
{
    header('Location: ' . $url, true, 303);
    exit;
}

function require_row(PDO $db, string $sql, array $params): array
{
    $row = query($db, $sql, $params)->fetch();
    if (!$row) {
        http_response_code(404);
        exit('Запись не найдена.');
    }
    return $row;
}

function valid_date(string $value): bool
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

function time_to_minutes(string $value, bool $allowMidnight = false): int
{
    if ($allowMidnight && $value === '24:00') {
        return 1440;
    }
    if (!preg_match('/^([01][0-9]|2[0-3]):([0-5][0-9])$/', $value, $parts)) {
        throw new InvalidArgumentException('Укажите время в формате ЧЧ:ММ.');
    }
    return (int) $parts[1] * 60 + (int) $parts[2];
}

function minutes_to_time(int $minutes): string
{
    return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
}

function decimal_to_integer(string $value, int $maximum): int
{
    $value = str_replace(',', '.', $value);
    if (!preg_match('/^([0-9]{1,8})(?:\.([0-9]{1,2}))?$/', $value, $parts)) {
        throw new InvalidArgumentException('Введите неотрицательное число с точностью до двух знаков.');
    }
    $number = (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
    if ($number > $maximum) {
        throw new InvalidArgumentException('Число превышает допустимое значение.');
    }
    return $number;
}

function name_sort_key(string $name): string
{
    $upper = preg_split('//u', 'АБВГДЕЁЖЗИЙКЛМНОПРСТУФХЦЧШЩЪЫЬЭЮЯ', -1, PREG_SPLIT_NO_EMPTY);
    $lower = preg_split('//u', 'абвгдеёжзийклмнопрстуфхцчшщъыьэюя', -1, PREG_SPLIT_NO_EMPTY);
    return str_replace('ё', 'е', strtolower(strtr($name, array_combine($upper, $lower))));
}

function database_error(PDOException $exception): string
{
    $messages = [
        'doctors.phone' => 'Врач с таким телефоном уже существует.',
        'doctor_shifts.doctor_id, doctor_shifts.work_date' => 'На эту дату уже есть рабочая смена.',
        'FOREIGN KEY constraint failed' => 'Запись связана с другими данными. Удаление невозможно.',
        'Employment dates exclude' => 'У врача есть записи на приём за пределами указанного периода работы.',
        'Shift is outside' => 'Дата смены должна входить в период работы врача.',
        'Shift change conflicts' => 'Изменение смены конфликтует с существующими записями на приём.',
        'Appointment overlaps' => 'В это время врач уже занят.',
        'Appointment is outside' => 'Время процедуры выходит за пределы смены или периода работы врача.',
        'Procedure requires' => 'Выберите действительную запись на приём.',
        'Select an active service' => 'Выберите действующую услугу.',
        'Set dismissed_on' => 'У врача есть история работы. Укажите дату увольнения.',
    ];
    foreach ($messages as $part => $message) {
        if (strpos($exception->getMessage(), $part) !== false) {
            return $message;
        }
    }
    return 'Не удалось сохранить данные. Проверьте введённые значения.';
}
