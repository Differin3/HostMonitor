<?php
/**
 * Тесты классификации сбоя проверки обновлений.
 *
 * Регрессия, ради которой тест появился: на Home Assistant агент работает не
 * от root, `apt-get update` не может открыть лок, и панель показывала это
 * жёлтой тревогой «проверка обновлений не удалась» — хотя это не сбой панели,
 * а «нодой нельзя управлять». Такие случаи должны попадать в 'unsupported',
 * а битый репозиторий, сеть и прочее — оставаться 'error'.
 *
 * Запуск:  php tests/test_updates_status.php
 * Выход:   0 — все проверки прошли, 1 — есть падения.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/monitoring/includes/updates_status.php';

$passed = 0;
$failed = 0;

function check(bool $ok, string $name, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "  ok   {$name}\n";
        return;
    }
    $failed++;
    echo "  FAIL {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
}

function eq(mixed $actual, mixed $expected, string $name): void
{
    check($actual === $expected, $name, 'получено ' . var_export($actual, true) . ', ожидалось ' . var_export($expected, true));
}

echo "классификация:\n";

eq(updates_classify_check_error(''), 'ok', 'пустая строка — ok');

eq(
    updates_classify_check_error(
        "E: Не удалось открыть файл блокировки /var/lib/apt/lists/lock - open (13: Отказано в доступе)"
    ),
    'unsupported',
    'лок apt, отказ в доступе (ru) — unsupported'
);

eq(
    updates_classify_check_error(
        'E: Could not open lock file /var/lib/apt/lists/lock - open (13: Permission denied)'
    ),
    'unsupported',
    'лок apt, Permission denied (en) — unsupported'
);

eq(
    updates_classify_check_error('E: Could not open lock file /var/lib/dpkg/lock-frontend - open (13: Permission denied)'),
    'unsupported',
    'лок dpkg — unsupported'
);

eq(
    updates_classify_check_error('apt/apt-get не найден на ноде'),
    'unsupported',
    'apt отсутствует — unsupported'
);

eq(
    updates_classify_check_error("FileNotFoundError: [Errno 2] No such file or directory: 'apt-get'"),
    'unsupported',
    'нет бинаря apt (en) — unsupported'
);

eq(
    updates_classify_check_error('sudo: a password is required'),
    'unsupported',
    'sudo без NOPASSWD (агент не root) — unsupported'
);

eq(
    updates_classify_check_error(
        'sudo: monitoring is not allowed to execute /usr/bin/apt-get as root'
    ),
    'unsupported',
    'sudo не разрешён для apt-get — unsupported'
);

eq(
    updates_classify_check_error(
        "E: The repository 'https://pkg.cloudflareclient.com bullseye Release' does not have a Release file."
    ),
    'error',
    'мёртвый репозиторий — это ошибка, а не «не поддерживается»'
);

eq(
    updates_classify_check_error("E: The repository 'https://dlm.mariadb.com/x bullseye Release' no longer has a Release file."),
    'error',
    'репозиторий без Release (вторая формулировка apt) — error'
);

eq(
    updates_classify_check_error('apt-get update: Temporary failure resolving deb.debian.org'),
    'error',
    'сеть — error'
);

eq(
    updates_classify_check_error('apt list --upgradable: таймаут 60 с'),
    'error',
    'таймаут — error'
);

echo "\nитого: {$passed} прошло, {$failed} упало\n";
exit($failed === 0 ? 0 : 1);
