<?php
// API для системы обновлений
require_once __DIR__ . '/../includes/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/jobs.php';
require_once __DIR__ . '/../includes/updates_status.php';

header('Content-Type: application/json; charset=utf-8');

$userId = null;

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = $_GET['action'] ?? null;
$pdo = getDbConnection();

/** Колонка очереди пакетной установки (один pending на ноду). */
function updates_ensure_queued_column(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    try {
        $pdo->exec("ALTER TABLE node_updates ADD COLUMN install_queued TINYINT(1) NOT NULL DEFAULT 0");
    } catch (Throwable $e) {
        // уже есть
    }
    $done = true;
}

updates_ensure_queued_column($pdo);

/**
 * Статус последней проверки по ноде (время, причина сбоя, сколько нашлось).
 *
 * Раньше сбой `apt-get update` на ноде неотличим от «обновлений нет»: агент
 * присылал пустой отчёт, панель стирала список и показывала 0. Теперь причина
 * хранится здесь и выводится предупреждением на странице.
 */
function updates_ensure_status_table(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    try {
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS node_update_status (
                node_id INT NOT NULL PRIMARY KEY,
                last_check DATETIME NULL,
                last_error VARCHAR(500) NULL,
                last_error_kind VARCHAR(16) NULL,
                updates_count INT NOT NULL DEFAULT 0
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    } catch (Throwable $e) {
        // Нет прав на DDL — таблица должна прийти миграцией.
    }
    // Колонка появилась позже: добавляем к уже существующей таблице.
    try {
        $pdo->exec("ALTER TABLE node_update_status ADD COLUMN last_error_kind VARCHAR(16) NULL");
    } catch (Throwable $e) {
        // уже есть
    }
    $done = true;
}

/**
 * @param string|null $kind 'ok'|'unsupported'|'error'; null — вычислить по тексту
 */
function updates_save_status(PDO $pdo, int $nodeId, ?string $error, int $count, ?string $kind = null): void
{
    updates_ensure_status_table($pdo);
    $text = trim((string)$error);
    $resolvedKind = $text === '' ? null : ($kind ?? updates_classify_check_error($text));
    try {
        $pdo->prepare(
            "INSERT INTO node_update_status (node_id, last_check, last_error, last_error_kind, updates_count)
             VALUES (?, NOW(), ?, ?, ?)
             ON DUPLICATE KEY UPDATE last_check = VALUES(last_check),
                 last_error = VALUES(last_error), last_error_kind = VALUES(last_error_kind),
                 updates_count = VALUES(updates_count)"
        )->execute([$nodeId, $text !== '' ? $text : null, $resolvedKind, $count]);
    } catch (Throwable $e) {
        app_log_error("[updates] status save failed (node={$nodeId}): " . $e->getMessage());
    }
}

updates_ensure_status_table($pdo);

/**
 * Последний снимок установленных пакетов ноды (JSON, чтобы не держать
 * тысячи строк в реляционной таблице — список нужен только для просмотра).
 */
function updates_ensure_package_table(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    try {
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS node_package_snapshots (
                node_id INT NOT NULL PRIMARY KEY,
                node_name VARCHAR(255) NULL,
                collected_at DATETIME NULL,
                packages_count INT NOT NULL DEFAULT 0,
                manager VARCHAR(32) NULL,
                os_name VARCHAR(128) NULL,
                os_version VARCHAR(255) NULL,
                packages_json LONGTEXT NULL,
                last_error VARCHAR(500) NULL,
                FOREIGN KEY (node_id) REFERENCES nodes(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    } catch (Throwable $e) {
        // Нет прав на DDL — таблица должна прийти миграцией.
    }
    $done = true;
}

updates_ensure_package_table($pdo);

function updates_package_payload(PDO $pdo, int $nodeId): array
{
    $nodeName = null;
    try {
        $ns = $pdo->prepare("SELECT name FROM nodes WHERE id = ?");
        $ns->execute([$nodeId]);
        $nodeName = $ns->fetchColumn();
        if ($nodeName === false || $nodeName === null) {
            $nodeName = null;
        }
    } catch (Throwable $e) {
        $nodeName = null;
    }
    if ($nodeName === null) {
        return ['success' => false, 'error' => 'Node not found', 'packages' => []];
    }
    $row = null;
    try {
        $st = $pdo->prepare("SELECT * FROM node_package_snapshots WHERE node_id = ?");
        $st->execute([$nodeId]);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) {
        $row = null;
    }
    $packages = [];
    if ($row && !empty($row['packages_json'])) {
        $decoded = json_decode((string)$row['packages_json'], true);
        if (is_array($decoded)) {
            $packages = $decoded;
        }
    }
    return [
        'success' => true,
        'node_id' => $nodeId,
        'node_name' => (string)$nodeName,
        'collected_at' => $row['collected_at'] ?? null,
        'count' => $row ? (int)($row['packages_count'] ?? count($packages)) : count($packages),
        'manager' => $row['manager'] ?? '',
        'os_name' => $row['os_name'] ?? '',
        'os_version' => $row['os_version'] ?? '',
        'error' => $row['last_error'] ?? '',
        'packages' => $packages,
    ];
}

/** SQL-фрагмент статуса установки пакета */
function updates_install_status_sql(): string
{
    return "CASE 
        WHEN EXISTS (
            SELECT 1 FROM update_history uh 
            WHERE uh.node_id = nu.node_id 
            AND uh.package = nu.package 
            AND uh.success = 1 
            AND uh.timestamp > DATE_SUB(NOW(), INTERVAL 10 MINUTE)
        ) THEN 'completed'
        WHEN COALESCE(nu.install_queued, 0) = 1
            AND n.last_command IN ('install-updates', 'install-update-batch')
            AND n.command_status = 'running'
            AND n.command_timestamp > DATE_SUB(NOW(), INTERVAL 60 MINUTE) THEN 'installing'
        WHEN COALESCE(nu.install_queued, 0) = 1
            AND n.last_command IN ('install-updates', 'install-update-batch')
            AND n.command_status = 'pending'
            AND n.command_timestamp > DATE_SUB(NOW(), INTERVAL 60 MINUTE) THEN 'pending'
        WHEN COALESCE(nu.install_queued, 0) = 1
            AND n.command_timestamp > DATE_SUB(NOW(), INTERVAL 60 MINUTE) THEN 'pending'
        WHEN n.last_command IS NOT NULL 
            AND n.last_command LIKE CONCAT('install-update ', nu.package, '%')
            AND n.command_status = 'pending' 
            AND n.command_timestamp > DATE_SUB(NOW(), INTERVAL 60 MINUTE) THEN 'pending'
        WHEN n.last_command IS NOT NULL 
            AND n.last_command LIKE CONCAT('install-update ', nu.package, '%')
            AND n.command_status IN ('completed', 'running', 'installing')
            AND n.command_timestamp > DATE_SUB(NOW(), INTERVAL 60 MINUTE) THEN 'installing'
        ELSE 'available'
    END as install_status";
}

/** Список обновлений из БД без постановки команд агентам */
function updates_list_payload(PDO $pdo, $nodeId = null): array
{
    if ($nodeId) {
        $updatesStmt = $pdo->prepare("SELECT nu.*, n.id as node_id, COALESCE(n.name, nu.node_name) as node_name,
            n.command_status, n.last_command, n.command_timestamp,
            " . updates_install_status_sql() . "
            FROM node_updates nu 
            JOIN nodes n ON nu.node_id = n.id 
            WHERE nu.node_id = ?
            ORDER BY nu.priority DESC, nu.package ASC");
        $updatesStmt->execute([$nodeId]);
    } else {
        $updatesStmt = $pdo->query("SELECT nu.*, n.id as node_id, COALESCE(n.name, nu.node_name) as node_name,
            n.command_status, n.last_command, n.command_timestamp,
            " . updates_install_status_sql() . "
            FROM node_updates nu 
            JOIN nodes n ON nu.node_id = n.id 
            ORDER BY nu.priority DESC, nu.package ASC");
    }
    $allUpdates = $updatesStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $formattedUpdates = [];
    $securityUpdates = 0;
    foreach ($allUpdates as $update) {
        $priority = $update['priority'] ?? 'normal';
        if ($priority === 'security') {
            $securityUpdates++;
        }
        $formattedUpdates[] = [
            'package' => $update['package'],
            'current_version' => $update['current_version'] ?? '-',
            'new_version' => $update['new_version'] ?? '-',
            'priority' => $priority,
            'node_id' => $update['node_id'],
            'node_name' => $update['node_name'],
            'install_status' => $update['install_status'] ?? 'available',
            'install_queued' => (int)($update['install_queued'] ?? 0),
        ];
    }

    $lastCheckStmt = $pdo->query("SELECT MAX(last_check) as last_check FROM node_updates");
    $lastCheckRow = $lastCheckStmt->fetch(PDO::FETCH_ASSOC);

    // Статус проверки по нодам: UI показывает причину сбоя вместо «0 пакетов».
    $nodeStatus = [];
    try {
        $statusStmt = $pdo->query(
            "SELECT s.node_id, COALESCE(n.name, CONCAT('нода ', s.node_id)) AS node_name,
                    s.last_check, s.last_error, s.last_error_kind, s.updates_count
               FROM node_update_status s
               LEFT JOIN nodes n ON n.id = s.node_id"
        );
        foreach ($statusStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $nodeStatus[(string)$row['node_id']] = [
                'node_id' => (int)$row['node_id'],
                'node_name' => (string)$row['node_name'],
                'last_check' => $row['last_check'],
                'last_error' => $row['last_error'],
                'last_error_kind' => $row['last_error_kind'] !== null
                    ? (string)$row['last_error_kind']
                    : updates_classify_check_error((string)($row['last_error'] ?? '')),
                'updates_count' => (int)$row['updates_count'],
            ];
        }
    } catch (Throwable $e) {
        // Статуса ещё нет (старая база) — страница живёт без предупреждений.
    }

    return [
        'success' => true,
        'updates' => $formattedUpdates,
        'total_updates' => count($formattedUpdates),
        'security_updates' => $securityUpdates,
        'last_check' => $lastCheckRow['last_check'] ?? date('Y-m-d H:i:s'),
        'node_status' => $nodeStatus,
    ];
}

/**
 * Список пакетов, помеченных к установке для конкретной ноды.
 *
 * Агент забирает его отдельным запросом (transport.py), поэтому ответ
 * должен зависеть ТОЛЬКО от install_queued. Раньше список брался из
 * command-слотов ноды — но агент успевает забрать и выполнить команду
 * раньше, чем спросить пакеты, и проверка всегда давала «нечего
 * ставить».
 *
 * Чистоту списка обеспечивает постановка в очередь: она гасит
 * install_queued у всей ноды и заново выставляет ровно запрошенное.
 */
function updates_pending_install(PDO $pdo, ?array $nodeInfo): void
{
    if (!$nodeInfo) {
        http_response_code(401);
        echo json_encode(['error' => 'Unauthorized']);
        return;
    }
    $nodeId = (int)$nodeInfo['id'];
    $stmt = $pdo->prepare(
        "SELECT package, current_version, new_version, priority
         FROM node_updates
         WHERE node_id = ? AND COALESCE(install_queued, 0) = 1
         ORDER BY FIELD(priority, 'security', 'important', 'normal'), package ASC"
    );
    try {
        $stmt->execute([$nodeId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        $rows = [];
    }
    echo json_encode([
        'success' => true,
        'node_id' => $nodeId,
        'packages' => array_column($rows, 'package'),
        'updates' => $rows,
    ], JSON_UNESCAPED_UNICODE);
}

// Для GET запросов (история, проверка) проверяем сессию пользователя
// Для POST запросов от агента (report, result, pending-install) проверяем токен
$nodeInfo = null;
if ($method === 'GET' && ($action === 'pending-install')) {
    $auth = require_api_auth($pdo);
    $nodeInfo = $auth['node'] ?? null;
    if (!$nodeInfo) {
        http_response_code(401);
        echo json_encode(['error' => 'Unauthorized']);
        exit;
    }
} elseif ($method === 'GET') {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    if (!isset($_SESSION['user_id'])) {
        http_response_code(401);
        echo json_encode(['error' => 'Unauthorized']);
        exit;
    }
    session_write_close();
} elseif ($method === 'POST' && ($action === 'report' || $action === 'result' || $action === 'pending-install' || $action === 'packages-report')) {
    // Для action=report и action=result проверяем токен агента
    $auth = require_api_auth($pdo);
    $nodeInfo = $auth['node'];
    
    if (!$nodeInfo) {
        http_response_code(401);
        echo json_encode(['error' => 'Unauthorized']);
        exit;
    }
  } elseif ($method === 'POST') {
      // Для других POST запросов (check, install) проверяем сессию пользователя
      if (session_status() === PHP_SESSION_NONE) {
          session_start();
      }
      if (!isset($_SESSION['user_id'])) {
          http_response_code(401);
          echo json_encode(['error' => 'Unauthorized']);
          exit;
      }
      $userId = (int)$_SESSION['user_id'];
      session_write_close();
  }

try {
    if ($method === 'GET') {
        if ($action === 'history') {
            $limit = (int)($_GET['limit'] ?? 100);
            $nodeId = $_GET['node_id'] ?? null;
            $status = $_GET['status'] ?? null; // 'success' или 'failed'
            
            $sql = "SELECT * FROM update_history WHERE 1=1";
            $params = [];
            
            if ($nodeId) {
                $sql .= " AND node_id = ?";
                $params[] = $nodeId;
            }
            
            if ($status === 'success') {
                $sql .= " AND success = 1";
            } elseif ($status === 'failed') {
                $sql .= " AND success = 0";
            }
            
            $sql .= " ORDER BY timestamp DESC LIMIT ?";
            $params[] = $limit;
            
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $history = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            // Получаем статистику
            $statsSql = "SELECT 
                COUNT(*) as total,
                SUM(CASE WHEN success = 1 THEN 1 ELSE 0 END) as successful,
                SUM(CASE WHEN success = 0 THEN 1 ELSE 0 END) as failed
                FROM update_history";
            $statsParams = [];
            
            if ($nodeId) {
                $statsSql .= " WHERE node_id = ?";
                $statsParams[] = $nodeId;
            }
            
            $statsStmt = $pdo->prepare($statsSql);
            $statsStmt->execute($statsParams);
            $stats = $statsStmt->fetch(PDO::FETCH_ASSOC);
            
            echo json_encode([
                'history' => $history,
                'stats' => $stats
            ]);
        } elseif ($action === 'packages') {
            $nodeId = (int)($_GET['node_id'] ?? 0);
            if ($nodeId <= 0) {
                echo json_encode(['success' => false, 'error' => 'node_id required', 'packages' => []]);
                exit;
            }
            echo json_encode(updates_package_payload($pdo, $nodeId), JSON_UNESCAPED_UNICODE);
        } elseif ($action === 'list') {
            $nodeId = $_GET['node_id'] ?? null;
            echo json_encode(updates_list_payload($pdo, $nodeId), JSON_UNESCAPED_UNICODE);
        } elseif ($action === 'pending-install') {
            // Агент спрашивает GET-ом (agent/transport.py). Раньше этот
            // action жил только в POST-ветке, поэтому GET от агента
            // получал «Invalid action», а установка молча не делала
            // ничего: пакетов в ответе не было.
            updates_pending_install($pdo, $nodeInfo);
            exit;
        } else {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid action']);
        }
    } elseif ($method === 'POST') {
        // Только чтение списка (без постановки check-updates) — для UI-poll
        if ($action === 'list') {
            $nodeId = $_GET['node_id'] ?? null;
            echo json_encode(updates_list_payload($pdo, $nodeId), JSON_UNESCAPED_UNICODE);
            exit;
        }

        if ($action === 'packages-refresh') {
            $data = json_decode(file_get_contents('php://input'), true) ?: [];
            $nodeId = (int)($data['node_id'] ?? $_GET['node_id'] ?? 0);
            if ($nodeId <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'node_id required']);
                exit;
            }
            $stmt = $pdo->prepare("SELECT id, name, status, last_command, command_status, command_timestamp FROM nodes WHERE id = ?");
            $stmt->execute([$nodeId]);
            $node = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$node) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Node not found']);
                exit;
            }
            if ((string)($node['status'] ?? '') !== 'online') {
                http_response_code(409);
                echo json_encode(['success' => false, 'error' => 'Нода офлайн — запросить список пакетов нельзя']);
                exit;
            }
            $cmd = (string)($node['last_command'] ?? '');
            $st = (string)($node['command_status'] ?? '');
            $age = $node['command_timestamp'] ? (time() - strtotime($node['command_timestamp'])) : 999999;
            if (in_array($st, ['pending', 'running'], true) && $cmd !== '' && $cmd !== 'list-packages' && $age < 300) {
                http_response_code(409);
                echo json_encode(['success' => false, 'error' => "Нода занята командой: {$cmd}"]);
                exit;
            }
            $pdo->prepare("UPDATE nodes SET last_command = 'list-packages', command_status = 'pending', command_timestamp = NOW() WHERE id = ?")
                ->execute([$nodeId]);
            echo json_encode(['success' => true, 'message' => 'Запрос списка пакетов отправлен']);
            exit;
        }

        if ($action === 'packages-report') {
            $data = json_decode(file_get_contents('php://input'), true);
            if (!$data) {
                http_response_code(400);
                echo json_encode(['error' => 'Invalid JSON']);
                exit;
            }
            $nodeId = (int)$nodeInfo['id'];
            $nodeName = (string)($data['node_name'] ?? $nodeInfo['name']);
            $packages = $data['packages'] ?? [];
            if (!is_array($packages)) {
                $packages = [];
            }
            $clean = [];
            foreach ($packages as $pkg) {
                if (!is_array($pkg)) {
                    continue;
                }
                $name = trim((string)($pkg['name'] ?? $pkg['package'] ?? ''));
                if ($name === '') {
                    continue;
                }
                $clean[] = [
                    'name' => mb_substr($name, 0, 255),
                    'version' => mb_substr(trim((string)($pkg['version'] ?? '')), 0, 120),
                    'arch' => mb_substr(trim((string)($pkg['arch'] ?? '')), 0, 64),
                    'source' => mb_substr(trim((string)($pkg['source'] ?? '')), 0, 32),
                    'publisher' => mb_substr(trim((string)($pkg['publisher'] ?? '')), 0, 255),
                ];
                if (count($clean) >= 10000) {
                    break;
                }
            }
            $error = trim((string)($data['error'] ?? ''));
            if (mb_strlen($error) > 500) {
                $error = mb_substr($error, 0, 500);
            }
            $manager = mb_substr(trim((string)($data['manager'] ?? '')), 0, 32);
            $osInfo = is_array($data['os_info'] ?? null) ? $data['os_info'] : [];
            $osName = mb_substr(trim((string)($osInfo['os_name'] ?? '')), 0, 128);
            $osVersion = mb_substr(trim((string)($osInfo['os_version'] ?? '')), 0, 255);
            $json = json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($json === false) {
                $json = '[]';
            }
            $pdo->prepare(
                "INSERT INTO node_package_snapshots
                    (node_id, node_name, collected_at, packages_count, manager, os_name, os_version, packages_json, last_error)
                 VALUES (?, ?, NOW(), ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                    node_name = VALUES(node_name),
                    collected_at = VALUES(collected_at),
                    packages_count = VALUES(packages_count),
                    manager = VALUES(manager),
                    os_name = VALUES(os_name),
                    os_version = VALUES(os_version),
                    packages_json = VALUES(packages_json),
                    last_error = VALUES(last_error)"
            )->execute([
                $nodeId, $nodeName, count($clean), $manager, $osName, $osVersion, $json,
                $error !== '' ? $error : null,
            ]);
            echo json_encode(['success' => true, 'count' => count($clean), 'error' => $error]);
            exit;
        }

        // Обработка отчетов от агентов
        if ($action === 'report') {
            
            $data = json_decode(file_get_contents('php://input'), true);
            if (!$data) {
                http_response_code(400);
                echo json_encode(['error' => 'Invalid JSON']);
                exit;
            }
            
            $updates = $data['updates'] ?? [];
            $osInfo = $data['os_info'] ?? [];
            $nodeName = $data['node_name'] ?? $nodeInfo['name'];
            $nodeId = $nodeInfo['id'];
            // Причина сбоя проверки на ноде (apt-get update упал и т.п.).
            // Пустой список при такой ошибке НЕ означает «обновлений нет».
            $checkError = trim((string)($data['check_error'] ?? ''));
            if (mb_strlen($checkError) > 500) {
                $checkError = mb_substr($checkError, 0, 500);
            }
            
            // Пустой отчёт = на ноде нет апдейтов: чистим список, но не трогаем install_queued.
            // Исключение — проверка упала: тогда список трогать нельзя, он остаётся
            // последним достоверным, а причина уходит в статус и предупреждение в UI.
            if (empty($updates)) {
                if ($checkError !== '') {
                    updates_save_status($pdo, (int)$nodeId, $checkError, 0);
                    app_log(
                        "[updates] check failed, list kept (node={$nodeName}): {$checkError}",
                        'warning'
                    );
                    echo json_encode([
                        'success' => true,
                        'count' => 0,
                        'check_error' => $checkError,
                        'message' => "Check failed for node {$nodeName}, previous list kept"
                    ]);
                    exit;
                }
                try {
                    $clear = $pdo->prepare(
                        "DELETE FROM node_updates WHERE node_id = ? AND COALESCE(install_queued, 0) = 0"
                    );
                    $clear->execute([$nodeId]);
                    app_log("[updates] cleared {$clear->rowCount()} non-queued updates (node={$nodeName}, empty report)", 'debug');
                } catch (Throwable $e) {
                    app_log_error("[updates] empty-report clear failed (node={$nodeName}): " . $e->getMessage());
                }
                updates_save_status($pdo, (int)$nodeId, null, 0);
                echo json_encode([
                    'success' => true,
                    'count' => 0,
                    'message' => "No updates to save for node {$nodeName}"
                ]);
                exit;
            }
            
            // Начинаем транзакцию
            $pdo->beginTransaction();
            
            try {
                // Удаляем только не в очереди установки — иначе report во время apt сбрасывает install_queued.
                // При сбое проверки (check_error) старый список не трогаем: новые
                // строки апсертятся поверх, остальные остаются как были.
                if ($checkError === '') {
                    $deleteStmt = $pdo->prepare(
                        "DELETE FROM node_updates WHERE node_id = ? AND COALESCE(install_queued, 0) = 0"
                    );
                    $deleteStmt->execute([$nodeId]);
                    $deleted = $deleteStmt->rowCount();
                    app_log("[updates] stored {$deleted}→" . count($updates) . " updates (node={$nodeName})", 'debug');
                } else {
                    app_log(
                        "[updates] partial report on failed check, upsert without delete (node={$nodeName}): {$checkError}",
                        'warning'
                    );
                }
                
                // Upsert: версии обновляем, install_queued сохраняем
                $insertStmt = $pdo->prepare("INSERT INTO node_updates 
                    (node_id, node_name, package, current_version, new_version, priority, os_name, os_version, kernel_version, install_queued) 
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0)
                    ON DUPLICATE KEY UPDATE
                        node_name = VALUES(node_name),
                        current_version = VALUES(current_version),
                        new_version = VALUES(new_version),
                        priority = VALUES(priority),
                        os_name = VALUES(os_name),
                        os_version = VALUES(os_version),
                        kernel_version = VALUES(kernel_version),
                        last_check = CURRENT_TIMESTAMP");
                
                $saved = 0;
                $errors = [];
                foreach ($updates as $update) {
                    try {
                        $package = $update['package'] ?? '';
                        if (empty($package)) {
                            app_log("[updates] empty package name in update data (node={$nodeName})", 'warning');
                            continue;
                        }
                        
                        $result = $insertStmt->execute([
                            $nodeId,
                            $nodeName,
                            $package,
                            $update['current_version'] ?? '',
                            $update['new_version'] ?? '',
                            $update['priority'] ?? 'normal',
                            $osInfo['os_name'] ?? '',
                            $osInfo['os_version'] ?? '',
                            $osInfo['kernel_version'] ?? ''
                        ]);
                        
                        if ($result) {
                            $saved++;
                        } else {
                            $errors[] = "Failed to insert package {$package}";
                        }
                    } catch (PDOException $e) {
                        $errors[] = "Failed to save package {$package}";
                        app_log_error("[updates] error saving update (node={$nodeId}, package={$package}): " . $e->getMessage());
                    } catch (Exception $e) {
                        $errors[] = "Failed to save package {$package}";
                        app_log_error("[updates] error saving update (node={$nodeId}, package={$package}): " . $e->getMessage());
                    }
                }
                
                // Коммитим транзакцию
                $pdo->commit();
                
                // Статус проверки: даже при частичном отчёте причина сбоя
                // нужна UI, иначе он снова покажет «всё обновлено».
                updates_save_status($pdo, (int)$nodeId, $checkError, $saved);
                
                app_log("[updates] saved {$saved} updates (node={$nodeName}), errors=" . count($errors), 'info');
                if (!empty($errors)) {
                    app_log("[updates] errors (node={$nodeName}): " . implode(", ", $errors), 'warning');
                }
            } catch (Exception $e) {
                // Откатываем транзакцию при ошибке
                $pdo->rollBack();
                app_log_error("[updates] transaction failed (node={$nodeName}): " . $e->getMessage());
                app_log_debug("[updates] " . $e->getTraceAsString());
                http_response_code(500);
                echo json_encode([
                    'success' => false,
                    'error' => 'Internal server error',
                    'count' => 0
                ]);
                exit;
            }
            
            echo json_encode([
                'success' => true,
                'count' => $saved,
                'message' => "Saved {$saved} updates for node {$nodeName}",
                'check_error' => $checkError,
                'errors' => $errors
            ]);
            exit;
        } elseif ($action === 'result') {
            // Авторизация уже проверена выше для action=result
            
            $data = json_decode(file_get_contents('php://input'), true);
            if (!$data) {
                http_response_code(400);
                echo json_encode(['error' => 'Invalid JSON']);
                exit;
            }
            
            $package = $data['package'] ?? '';
            $success = $data['success'] ?? false;
            $version = $data['version'] ?? '';
            $message = $data['message'] ?? ($success ? 'Update installed successfully' : 'Update installation failed');
            $nodeName = $data['node_name'] ?? $nodeInfo['name'];
            $nodeId = $nodeInfo['id'];
            
            app_log("[updates] install result (node={$nodeName}, package={$package}, version={$version}, success=" . ($success ? 'yes' : 'no') . "): {$message}");
            
            // Сохраняем результат в историю
            try {
                $historyStmt = $pdo->prepare("INSERT INTO update_history (node_id, node_name, package, version, success, message) VALUES (?, ?, ?, ?, ?, ?)");
                $historyStmt->execute([
                    $nodeId,
                    $nodeName,
                    $package,
                    $version,
                    $success ? 1 : 0,
                    $message
                ]);
            } catch (Exception $e) {
                app_log_error("[updates] error saving history (node={$nodeName}, package={$package}): " . $e->getMessage());
            }
            
            // Если установка успешна, удаляем обновление из списка доступных
            if ($success) {
                try {
                    $deleteStmt = $pdo->prepare("DELETE FROM node_updates WHERE node_id = ? AND package = ?");
                    $deleteStmt->execute([$nodeId, $package]);
                    $deleted = $deleteStmt->rowCount();
                    app_log("[updates] removed {$deleted} node_updates entry (node={$nodeName}, package={$package})", 'debug');
                } catch (Exception $e) {
                    app_log_error("[updates] error deleting update entry (node={$nodeName}, package={$package}): " . $e->getMessage());
                }
            } else {
                // Снимаем флаг очереди, чтобы пакет снова был «доступен»
                try {
                    $pdo->prepare("UPDATE node_updates SET install_queued = 0 WHERE node_id = ? AND package = ?")
                        ->execute([$nodeId, $package]);
                } catch (Throwable $e) {
                    // ignore
                }
            }
            
            echo json_encode(['success' => true]);
            exit;
        }
        
        // Обработка запросов от пользователя
        if ($action === 'check') {
            $nodeId = $_GET['node_id'] ?? null;

            // Строки удалённых нод иначе висят годами: JOIN с nodes их скрывает,
            // но в базе они остаются и «всплывают» при совпадении id.
            try {
                $orphans = $pdo->exec(
                    "DELETE nu FROM node_updates nu
                       LEFT JOIN nodes n ON n.id = nu.node_id
                      WHERE n.id IS NULL"
                );
                if ($orphans) {
                    app_log("[updates] removed {$orphans} orphaned rows (node deleted)", 'info');
                }
            } catch (Throwable $e) {
                app_log_error('[updates] orphan cleanup failed: ' . $e->getMessage());
            }
            
            // Отправляем команду проверки обновлений
            if ($nodeId) {
                $stmt = $pdo->prepare("SELECT id, name FROM nodes WHERE id = ? AND status = 'online'");
                $stmt->execute([$nodeId]);
                $nodes = $stmt->fetchAll(PDO::FETCH_ASSOC);
            } else {
                $stmt = $pdo->query("SELECT id, name FROM nodes WHERE status = 'online'");
                $nodes = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }
            
            foreach ($nodes as $node) {
                $checkStmt = $pdo->prepare("SELECT last_command, command_status, command_timestamp FROM nodes WHERE id = ?");
                $checkStmt->execute([$node['id']]);
                $currentNode = $checkStmt->fetch(PDO::FETCH_ASSOC);
                $cmd = (string)($currentNode['last_command'] ?? '');
                $st = (string)($currentNode['command_status'] ?? '');
                $commandAge = $currentNode['command_timestamp']
                    ? (time() - strtotime($currentNode['command_timestamp']))
                    : 999999;

                // Не мешаем install / любой running-команде
                if (in_array($st, ['pending', 'running'], true) && $cmd !== '') {
                    $isInstall = in_array($cmd, ['install-updates', 'install-update-batch'], true)
                        || str_starts_with($cmd, 'install-update ');
                    $ttl = $isInstall || $st === 'running' ? 3600 : 300;
                    if ($commandAge < $ttl) {
                        app_log("[updates] skip check-updates: node={$node['name']} busy {$cmd}/{$st} age={$commandAge}s", 'debug');
                        continue;
                    }
                    app_log("[updates] clearing stale command: node={$node['name']} {$cmd}/{$st} age={$commandAge}s", 'warning');
                    $pdo->prepare("UPDATE nodes SET last_command = NULL, command_status = NULL, command_timestamp = NULL WHERE id = ?")
                        ->execute([$node['id']]);
                }
                
                $pdo->prepare("UPDATE nodes SET last_command = 'check-updates', command_status = 'pending', command_timestamp = NOW() WHERE id = ?")
                    ->execute([$node['id']]);
                app_log("[updates] queued check-updates: node={$node['name']} (id={$node['id']})", 'debug');
            }
            
            echo json_encode(updates_list_payload($pdo, $nodeId), JSON_UNESCAPED_UNICODE);
            exit;
        } elseif ($action === 'install') {
            $data = json_decode(file_get_contents('php://input'), true);
            $updates = $data['updates'] ?? [];
            
            if (empty($updates)) {
                http_response_code(400);
                echo json_encode(['error' => 'No updates specified']);
                exit;
            }

            // Группируем по ноде: одна pending-команда на ноду, список пакетов в БД
            $byNode = [];
            $errors = [];
            foreach ($updates as $update) {
                if (!is_array($update)) {
                    continue;
                }
                $nodeId = (int)($update['node_id'] ?? 0);
                $package = trim((string)($update['package'] ?? ''));
                if ($nodeId <= 0 || $package === '') {
                    $errors[] = 'Не указаны node_id/package';
                    continue;
                }
                if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9+._:-]*$/', $package)) {
                    $errors[] = "Некорректное имя пакета: {$package}";
                    continue;
                }
                $byNode[$nodeId][] = [
                    'package' => $package,
                    'new_version' => (string)($update['new_version'] ?? ''),
                ];
            }

            $queued = 0;
            $nodesQueued = 0;
            $nodeNames = [];
            $queuedNodes = [];
            // node_id => список пакетов, реально помеченных в install_queued
            $queuedPackages = [];

            foreach ($byNode as $nodeId => $pkgs) {
                $nodeStmt = $pdo->prepare("SELECT id, name, status, last_command, command_status FROM nodes WHERE id = ?");
                $nodeStmt->execute([$nodeId]);
                $node = $nodeStmt->fetch(PDO::FETCH_ASSOC);
                if (!$node) {
                    $errors[] = "Нода #{$nodeId} не найдена";
                    continue;
                }
                if (($node['status'] ?? '') !== 'online') {
                    $errors[] = "Нода {$node['name']} офлайн";
                    continue;
                }

                $pendingCmd = trim((string)($node['last_command'] ?? ''));
                $pendingStatus = (string)($node['command_status'] ?? '');
                if (in_array($pendingStatus, ['pending', 'running'], true) && $pendingCmd !== '') {
                    $allowReplace = $pendingStatus === 'pending'
                        && (
                            in_array($pendingCmd, ['check-updates', 'install-updates', 'install-update-batch'], true)
                            || str_starts_with($pendingCmd, 'install-update ')
                        );
                    if ($allowReplace) {
                        $pdo->prepare("UPDATE nodes SET last_command = NULL, command_status = NULL, command_timestamp = NULL WHERE id = ?")
                            ->execute([$nodeId]);
                        // Не сбрасываем install_queued целиком — ниже выставим нужные пакеты
                    } else {
                        $errors[] = "Нода {$node['name']} занята командой: {$pendingCmd} ({$pendingStatus})";
                        continue;
                    }
                }

                  // rowCount() у UPDATE считает ИЗМЕНЁННЫЕ строки, а не
                  // найденные: повторная пометка уже готового
                  // install_queued=1 (1 -> 1) даёт 0, и пакет ошибочно
                  // считался «не найденным в списке обновлений». Поэтому
                  // существование пакета проверяем отдельным SELECT, а
                  // помечаем одним UPDATE по списку.
                  $wanted = [];
                  foreach ($pkgs as $p) {
                      $wanted[$p['package']] = $p['package'];
                  }
                  $markedPkgs = [];
                  if ($wanted !== []) {
                      $ph = implode(',', array_fill(0, count($wanted), '?'));
                      $existStmt = $pdo->prepare(
                          "SELECT package FROM node_updates
                           WHERE node_id = ? AND package IN ($ph)"
                      );
                      $existStmt->execute(array_merge([$nodeId], array_values($wanted)));
                      $existing = $existStmt->fetchAll(PDO::FETCH_COLUMN);
                      foreach ($existing as $foundPkg) {
                          $markedPkgs[] = (string)$foundPkg;
                      }
                      foreach ($wanted as $pkg) {
                          if (!in_array($pkg, $existing, true)) {
                              $errors[] = "Пакет {$pkg} не найден в списке обновлений ноды {$node['name']}";
                          }
                      }
                  }
                  $marked = count($markedPkgs);
                  if ($marked > 0) {
                      $ph = implode(',', array_fill(0, $marked, '?'));
                      $pdo->prepare(
                          "UPDATE node_updates SET install_queued = 1
                           WHERE node_id = ? AND package IN ($ph)"
                      )->execute(array_merge([$nodeId], $markedPkgs));
                  }
                  if ($marked === 0) {
                      continue;
                  }
                  // install_queued — это «стоит в ТЕКУЩЕЙ очереди», а не
                  // «когда-то было помечено». Старые хвосты (установка
                  // упала, нода офлайн) годами висели с флагом 1, и
                  // агент на pending-install забирал их вместе с новыми.
                  // Перед постановкой гасим все прошлые флаги ноды: в
                  // очереди остаётся ровно то, что запросили сейчас.
                  $pdo->prepare(
                      "UPDATE node_updates SET install_queued = 0 WHERE node_id = ?"
                  )->execute([$nodeId]);
                  $pdo->prepare(
                      "UPDATE node_updates SET install_queued = 1
                       WHERE node_id = ? AND package IN ($ph)"
                  )->execute(array_merge([$nodeId], $markedPkgs));
                  // Именно эти пакеты считаем в прогрессе: записи с
                  // install_queued=1 от прошлых попыток сюда не входят.
                  $queuedPackages[$nodeId] = $markedPkgs;

                  // Список пакетов в команде — именно помеченные, а не все
                  // запрошенные: агент берёт его из pending-install, но если
                  // в разборе что-то изменится, в команде не должно быть
                  // пакетов, которых в node_updates нет.
                  $payload = json_encode([
                      'packages' => array_values($markedPkgs),
                      'count' => $marked,
                  ], JSON_UNESCAPED_UNICODE);

                  $pdo->prepare(
                      "UPDATE nodes SET last_command = 'install-updates', command_status = 'pending',
                       command_timestamp = NOW(), command_result = ? WHERE id = ?"
                  )->execute([$payload, $nodeId]);

                  $queued += $marked;
                  $nodesQueued++;
                  $nodeNames[] = (string)$node['name'];
                  $queuedNodes[] = $nodeId;
          }

            $msg = $nodesQueued > 0
                  ? "В очередь: {$queued} пакет(ов) на {$nodesQueued} нод(ах): " . implode(', ', $nodeNames)
                  : 'Не удалось поставить обновления в очередь';
            if ($errors) {
                $msg .= '. Ошибок: ' . count($errors);
            }

            // Кладём наблюдение в очередь воркера: прогресс установки
            // тогда виден в колокольчике на любой странице и переживает
            // переход, а не живёт в таймерах вкладки. ids узлов нужны
            // воркеру, чтобы считать реальные статусы из nodes/node_updates.
            $jobId = 0;
            if ($queuedNodes !== [] && jobs_kind_allowed('pkg.install')) {
                try {
                    $jobId = jobs_enqueue(
                        $pdo,
                        'pkg.install',
                        [
                            'nodes' => $queuedNodes,
                            // Явный список пакетов: считать прогресс по всем
                            // строкам install_queued нельзя — там остаются
                            // хвосты от прошлых неудачных попыток.
                            'packages' => $queuedPackages,
                        ],
                        'Установка пакетов',
                        $userId ?? null
                    );
                } catch (Throwable $e) {
                    app_log_error('[updates] pkg.install enqueue failed: ' . $e->getMessage());
                }
            }

            echo json_encode([
                  'success' => $queued > 0,
                  'queued' => $queued,
                  'nodes' => $nodesQueued,
                  'errors' => $errors,
                  'job_id' => $jobId,
                  'message' => $msg,
              ], JSON_UNESCAPED_UNICODE);
              exit;
        } elseif ($action === 'pending-install') {
            // Агент забирает список пакетов для batch-установки
            if (!$nodeInfo) {
                http_response_code(401);
                echo json_encode(['error' => 'Unauthorized']);
                exit;
            }
            updates_pending_install($pdo, $nodeInfo);
            exit;
        } else {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid action']);
        }
    } else {
        http_response_code(405);
        echo json_encode(['error' => 'Method not allowed']);
    }
} catch (Exception $e) {
    http_response_code(500);
    app_log_error("[updates] error in updates API: " . $e->getMessage());
    echo json_encode(['error' => 'Internal server error']);
}

