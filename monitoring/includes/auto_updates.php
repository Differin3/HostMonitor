<?php
declare(strict_types=1);

/**
 * Планировщик автообновлений пакетов.
 *
 * Вызывается из фонового воркера (scripts/job_worker.php) раз в ~30 секунд.
 * В заданное локальное время (настройка auto_updates_time, часовой пояс
 * панели) ставит онлайн-нодам команду auto-update-packages. Агент сам
 * проверяет обновления (apt update), ставит доступные пакеты и присылает
 * историю установки — панель не хранит промежуточное состояние между
 * шагами и переживает перезапуск воркера.
 */

if (!function_exists('auto_updates_should_run')) {
    /**
     * Пора ли запускать ежедневное автообновление.
     *
     * @param DateTimeImmutable $now     текущее локальное время панели
     * @param string            $time    ЧЧ:ММ
     * @param string            $lastRun 'Y-m-d H:i:s' или ''
     */
    function auto_updates_should_run(DateTimeImmutable $now, string $time, string $lastRun): bool
    {
        $time = trim($time);
        if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $time, $m)) {
            $time = '04:00';
            $m = [0, '04', '00'];
        }
        $scheduled = $now->setTime((int)$m[1], (int)$m[2], 0);
        if ($now < $scheduled) {
            return false;
        }
        $lastRun = trim($lastRun);
        if ($lastRun !== '') {
            $lastDate = substr($lastRun, 0, 10);
            if ($lastDate === $now->format('Y-m-d')) {
                return false;
            }
        }
        return true;
    }
}

if (!function_exists('auto_updates_tick')) {
    /**
     * @return array{queued?:int,security_only?:bool,last_run?:string,skipped?:string}
     */
    function auto_updates_tick(PDO $pdo): array
    {
        static $lastTick = 0;
        $nowTs = time();
        if ($nowTs - $lastTick < 30) {
            return ['skipped' => 'throttle'];
        }
        $lastTick = $nowTs;

        // Воркер живёт долго: перечитываем настройки из БД, иначе изменения
        // из UI (включение/время/security-only) не будут видны до рестарта.
        try {
            settings_load_map(true);
        } catch (Throwable $e) {
            // ignore
        }

        $enabled = in_array(strtolower(trim(setting_get('auto_updates_enabled', '1'))), ['1', 'true', 'yes', 'on'], true);
        if (!$enabled) {
            return ['skipped' => 'disabled'];
        }

        $tzName = trim(setting_get('timezone', 'Europe/Moscow'));
        try {
            $tz = new DateTimeZone($tzName !== '' ? $tzName : 'Europe/Moscow');
        } catch (Throwable $e) {
            $tz = new DateTimeZone('Europe/Moscow');
        }
        $now = new DateTimeImmutable('now', $tz);
        $timeStr = setting_get('auto_updates_time', '04:00');
        $lastRun = setting_get('auto_updates_last_run', '');
        if (!auto_updates_should_run($now, $timeStr, $lastRun)) {
            return ['skipped' => 'not-due'];
        }

        $lastRunValue = $now->format('Y-m-d H:i:s');
        // Помечаем запуск ДО постановки команд: даже если воркер упадёт
        // посередине, повторного залпа в тот же день не будет.
        try {
            settings_upsert($pdo, ['auto_updates_last_run' => $lastRunValue]);
        } catch (Throwable $e) {
            error_log('[auto-updates] failed to save last_run: ' . $e->getMessage());
        }

        $securityOnly = in_array(strtolower(trim(setting_get('auto_updates_security_only', '0'))), ['1', 'true', 'yes', 'on'], true);
        $command = $securityOnly ? 'auto-update-packages security' : 'auto-update-packages';

        $queued = 0;
        try {
            // Windows-ноды (node_update_status.last_error_kind = unsupported)
            // не умеют apt — не шлём им команду и не засоряем историю ошибок.
            try {
                $stmt = $pdo->query(
                    "SELECT n.id, n.name, n.last_command, n.command_status, n.command_timestamp
                       FROM nodes n
                       LEFT JOIN node_update_status s ON s.node_id = n.id
                      WHERE n.status = 'online'
                        AND (s.last_error_kind IS NULL OR s.last_error_kind <> 'unsupported')"
                );
                $nodes = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            } catch (Throwable $e) {
                // Таблицы статуса ещё нет (до первого открытия «Обновлений»).
                $stmt = $pdo->query(
                    "SELECT id, name, last_command, command_status, command_timestamp
                       FROM nodes WHERE status = 'online'"
                );
                $nodes = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            }
            $upd = $pdo->prepare(
                "UPDATE nodes
                    SET last_command = ?, command_status = 'pending', command_timestamp = NOW()
                  WHERE id = ?"
            );
            foreach ($nodes as $node) {
                $cmd = (string)($node['last_command'] ?? '');
                $st = (string)($node['command_status'] ?? '');
                $age = $node['command_timestamp'] ? (time() - strtotime((string)$node['command_timestamp'])) : 999999;
                // Не перебиваем идущую установку/обновление агента.
                if (in_array($st, ['pending', 'running'], true) && $cmd !== '' && $age < 3600) {
                    error_log("[auto-updates] skip node {$node['name']}: busy {$cmd}/{$st}");
                    continue;
                }
                $upd->execute([$command, (int)$node['id']]);
                $queued++;
            }
        } catch (Throwable $e) {
            error_log('[auto-updates] queue failed: ' . $e->getMessage());
        }

        if ($queued > 0) {
            error_log("[auto-updates] queued {$command} for {$queued} node(s), last_run={$lastRunValue}");
        }
        return ['queued' => $queued, 'security_only' => $securityOnly, 'last_run' => $lastRunValue];
    }
}
