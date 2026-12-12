<?php
/**
 * Классификация причины сбоя проверки обновлений на ноде.
 *
 * Не каждый сбой — авария: на Home Assistant агент работает не от root и
 * падает на локе apt, на системах без apt его просто нет. Такие ноды нельзя
 * обновлять через панель, и в UI это должна быть спокойная пометка, а не
 * жёлтая тревога «проверка не удалась». Битый репозиторий, сеть и прочие
 * настоящие ошибки остаются тревогой.
 *
 * Классификация по тексту — компромисс: агент присылает уже готовую строку
 * apt, а разбирать её на стороне агента пришлось бы с той же эвристикой.
 */
declare(strict_types=1);

if (!function_exists('updates_classify_check_error')) {
    /**
     * @return string 'ok' | 'unsupported' | 'error'
     */
    function updates_classify_check_error(string $error): string
    {
        $err = trim($error);
        if ($err === '') {
            return 'ok';
        }
        $lower = mb_strtolower($err);

        // apt отсутствует (FreeBSD/TrueNAS, минимальные образы).
        if (str_contains($lower, 'не найден')
            || str_contains($lower, 'not found')
            || str_contains($lower, 'no such file')) {
            return 'unsupported';
        }
        // Нет прав на apt: лок-файлы, EACCES, «are you root», sudo без NOPASSWD.
        foreach ([
            'отказано в доступе',
            'permission denied',
            'eacces',
            'are you root',
            'файл блокировки',
            'could not open lock file',
            'unable to lock',
            '/var/lib/apt/lists/lock',
            '/var/lib/dpkg/lock',
            'a password is required',
            'is not allowed to execute',
            'sudo:',
        ] as $needle) {
            if (str_contains($lower, $needle)) {
                return 'unsupported';
            }
        }
        return 'error';
    }
}
