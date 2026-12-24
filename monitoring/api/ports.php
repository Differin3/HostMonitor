<?php
// API для получения портов
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../includes/database.php';
require_once __DIR__ . '/../includes/helpers.php';

header('Content-Type: application/json; charset=utf-8');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$pdo = getDbConnection();
$auth = require_api_auth($pdo);
$nodeInfo = $auth['node'];

function ensure_network_interfaces_table(PDO $pdo): void
{
    if (function_exists('schema_marker_fresh') && schema_marker_fresh('network_interfaces')) {
        return;
    }
    if (function_exists('schema_short_lock')) {
        schema_short_lock($pdo);
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS network_interfaces (
        id INT AUTO_INCREMENT PRIMARY KEY,
        node_id INT NOT NULL,
        name VARCHAR(100) NOT NULL,
        mac VARCHAR(32) DEFAULT NULL,
        ip VARCHAR(45),
        ipv6 VARCHAR(45) DEFAULT NULL,
        netmask VARCHAR(45),
        ipv6_netmask VARCHAR(45) DEFAULT NULL,
        gateway VARCHAR(45) DEFAULT NULL,
        gateway6 VARCHAR(45) DEFAULT NULL,
        status VARCHAR(20),
        speed INT DEFAULT 0,
        rx_bytes BIGINT DEFAULT 0,
        tx_bytes BIGINT DEFAULT 0,
        vpn_type VARCHAR(32) DEFAULT NULL,
        vpn_peers TEXT DEFAULT NULL,
        timestamp TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_node_id (node_id),
        INDEX idx_timestamp (timestamp)
    )");
    foreach ([
        'ALTER TABLE network_interfaces ADD COLUMN gateway VARCHAR(45) DEFAULT NULL AFTER netmask',
        'ALTER TABLE network_interfaces ADD COLUMN ipv6 VARCHAR(45) DEFAULT NULL AFTER ip',
        'ALTER TABLE network_interfaces ADD COLUMN ipv6_netmask VARCHAR(45) DEFAULT NULL AFTER netmask',
        'ALTER TABLE network_interfaces ADD COLUMN gateway6 VARCHAR(45) DEFAULT NULL AFTER gateway',
        'ALTER TABLE network_interfaces ADD COLUMN vpn_type VARCHAR(32) DEFAULT NULL AFTER tx_bytes',
        'ALTER TABLE network_interfaces ADD COLUMN vpn_peers TEXT DEFAULT NULL AFTER vpn_type',
    ] as $sql) {
        try {
            $pdo->exec($sql);
        } catch (Exception $e) {
            // column already exists
        }
    }
    if (function_exists('schema_marker_touch')) {
        schema_marker_touch('network_interfaces');
    }
}

function ensure_network_interfaces_mac_column(PDO $pdo): void
{
    if (function_exists('schema_marker_fresh') && schema_marker_fresh('network_interfaces_mac')) {
        return;
    }
    if (function_exists('schema_short_lock')) {
        schema_short_lock($pdo);
    }
    try {
        $pdo->exec('ALTER TABLE network_interfaces ADD COLUMN mac VARCHAR(32) DEFAULT NULL AFTER name');
    } catch (Exception $e) {
        // колонка уже есть
    }
    if (function_exists('schema_marker_touch')) {
        schema_marker_touch('network_interfaces_mac');
    }
}

function ensure_network_interfaces_vpn_columns(PDO $pdo): void
{
    if (function_exists('schema_marker_fresh') && schema_marker_fresh('network_interfaces_vpn')) {
        return;
    }
    if (function_exists('schema_short_lock')) {
        schema_short_lock($pdo);
    }
    foreach ([
        'ALTER TABLE network_interfaces ADD COLUMN vpn_type VARCHAR(32) DEFAULT NULL AFTER tx_bytes',
        'ALTER TABLE network_interfaces ADD COLUMN vpn_peers TEXT DEFAULT NULL AFTER vpn_type',
    ] as $sql) {
        try {
            $pdo->exec($sql);
        } catch (Exception $e) {
            // Колонка уже есть.
        }
    }
    if (function_exists('schema_marker_touch')) {
        schema_marker_touch('network_interfaces_vpn');
    }
}

function ensure_network_neighbors_table(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS network_neighbors (
        id INT AUTO_INCREMENT PRIMARY KEY,
        node_id INT NOT NULL,
        ip VARCHAR(45) NOT NULL,
        mac VARCHAR(32) DEFAULT NULL,
        iface VARCHAR(100) DEFAULT NULL,
        family TINYINT DEFAULT 4,
        timestamp TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_nn_node (node_id),
        INDEX idx_nn_ip (ip)
    )");
}

try {
    if ($method === 'GET') {
        $action = $_GET['action'] ?? null;
        
        // Обработка запроса интерфейсов
        if ($action === 'interfaces') {
            $nodeId = $_GET['node_id'] ?? null;

            try {
                ensure_network_interfaces_table($pdo);
                ensure_network_interfaces_mac_column($pdo);
                ensure_network_interfaces_vpn_columns($pdo);
            } catch (Exception $e) {
                app_log_warning("Error creating network_interfaces table: " . $e->getMessage());
            }
            
            $sql = "SELECT ni.*, COALESCE(n.name, CONCAT('Node ', ni.node_id)) as node_name 
                    FROM network_interfaces ni 
                    LEFT JOIN nodes n ON ni.node_id = n.id 
                    WHERE 1=1";
            $params = [];
            
            if ($nodeId) {
                $sql .= " AND ni.node_id = ?";
                $params[] = $nodeId;
            }
            
            $sql .= " ORDER BY ni.timestamp DESC, ni.name ASC";
            
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $interfaces = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            echo json_encode(['interfaces' => $interfaces]);
            exit;
        }

        // Соседи (ARP/LLDP) для вкладки «Сеть»
        if ($action === 'neighbors') {
            $nodeId = $_GET['node_id'] ?? null;

            try {
                ensure_network_neighbors_table($pdo);
            } catch (Exception $e) {
                app_log_warning("Error creating network_neighbors table: " . $e->getMessage());
            }

            $sql = "SELECT ni.*, COALESCE(n.name, CONCAT('Node ', ni.node_id)) as node_name
                    FROM network_neighbors ni
                    LEFT JOIN nodes n ON ni.node_id = n.id
                    WHERE 1=1";
            $params = [];
            if ($nodeId) {
                $sql .= " AND ni.node_id = ?";
                $params[] = $nodeId;
            }
            $sql .= " ORDER BY ni.node_id ASC, ni.ip ASC";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $neighbors = $stmt->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode(['neighbors' => $neighbors]);
            exit;
        }
        
        // Обычный запрос портов
        $nodeId = $_GET['node_id'] ?? null;
        
        $sql = "SELECT p.*, COALESCE(n.name, CONCAT('Node ', p.node_id)) as node_name 
                FROM ports p 
                LEFT JOIN nodes n ON p.node_id = n.id 
                WHERE 1=1";
        $params = [];
        
        if ($nodeId) {
            $sql .= " AND p.node_id = ?";
            $params[] = $nodeId;
        }
        
        $sql .= " ORDER BY p.port ASC";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $ports = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // Форматируем для совместимости с фронтендом
        $formattedPorts = array_map(function($port) {
            return [
                'id' => $port['id'],
                'node_id' => $port['node_id'],
                'port' => $port['port'],
                'type' => $port['type'],
                'process' => $port['process_name'],
                'process_name' => $port['process_name'],
                'pid' => $port['pid'],
                'status' => $port['status'],
                'node_name' => $port['node_name']
            ];
        }, $ports);
        
        echo json_encode(['ports' => $formattedPorts]);
    } elseif ($method === 'POST') {
        // Если есть action в GET, это управление firewall
        if (isset($_GET['node_id']) && isset($_GET['action'])) {
            $nodeId = $_GET['node_id'];
            
            $data = json_decode(file_get_contents('php://input'), true);
            if (!$data) {
                http_response_code(400);
                echo json_encode(['error' => 'Invalid JSON']);
                exit;
            }
            
            $port = $data['port'] ?? null;
            $proto = $data['proto'] ?? 'tcp';
            $action = $data['action'] ?? $_GET['action'];
            
            if (!$port || !$action) {
                http_response_code(400);
                echo json_encode(['error' => 'port and action are required']);
                exit;
            }
            
            if (!in_array($action, ['allow', 'deny'])) {
                http_response_code(400);
                echo json_encode(['error' => 'Invalid action. Use allow or deny']);
                exit;
            }
            
            $port = (int)$port;
            $proto = strtolower((string)$proto);
            if ($port < 1 || $port > 65535) {
                http_response_code(400);
                echo json_encode(['error' => 'Invalid port. Must be 1-65535']);
                exit;
            }
            if (!in_array($proto, ['tcp', 'udp'], true)) {
                http_response_code(400);
                echo json_encode(['error' => 'Invalid protocol. Use tcp or udp']);
                exit;
            }
            
            // Получаем информацию о ноде
            $nodeStmt = $pdo->prepare("SELECT * FROM nodes WHERE id = ?");
            $nodeStmt->execute([$nodeId]);
            $node = $nodeStmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$node) {
                http_response_code(404);
                echo json_encode(['error' => 'Node not found']);
                exit;
            }
            
            // Сохраняем команду в БД для выполнения агентом
            $command = "firewall {$action} {$port}/{$proto}";
            $stmt = $pdo->prepare("UPDATE nodes SET last_command = ?, command_status = 'pending', command_timestamp = NOW() WHERE id = ?");
            $stmt->execute([$command, $nodeId]);
            
            echo json_encode([
                'success' => true,
                'message' => "Firewall rule '{$action}' queued for port {$port}/{$proto}",
                'node_id' => $nodeId,
                'port' => $port,
                'proto' => $proto,
                'action' => $action
            ]);
            exit;
        }
        
        // Обработка интерфейсов от агента
        if (isset($_GET['action']) && $_GET['action'] === 'interfaces') {
            global $nodeInfo;
            $raw = file_get_contents('php://input');
            $data = $raw !== '' ? json_decode($raw, true) : null;
            
            if ($data === null && $raw !== '') {
                http_response_code(400);
                echo json_encode(['error' => 'Invalid JSON']);
                exit;
            }
            
            $nodeId = $nodeInfo ? $nodeInfo['id'] : ($data['node_id'] ?? null);
            if (!$nodeId) {
                http_response_code(400);
                echo json_encode(['error' => 'node_id is required']);
                exit;
            }
            
            try {
                ensure_network_interfaces_table($pdo);
                ensure_network_interfaces_mac_column($pdo);
                ensure_network_interfaces_vpn_columns($pdo);
            } catch (Exception $e) {
                app_log_warning("Error creating network_interfaces table: " . $e->getMessage());
            }

            $interfaces = $data['interfaces'] ?? [];
            $neighbors = $data['neighbors'] ?? [];
            $deleteStmt = $pdo->prepare("DELETE FROM network_interfaces WHERE node_id = ?");
            $deleteStmt->execute([$nodeId]);

            if (count($interfaces) > 0) {
                $stmt = $pdo->prepare("INSERT INTO network_interfaces (node_id, name, mac, ip, ipv6, netmask, ipv6_netmask, gateway, gateway6, status, speed, rx_bytes, tx_bytes, vpn_type, vpn_peers) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                foreach ($interfaces as $iface) {
                    $vpnType = isset($iface['vpn_type']) && $iface['vpn_type'] !== '' ? (string)$iface['vpn_type'] : null;
                    $vpnPeers = isset($iface['vpn_peers']) && is_array($iface['vpn_peers'])
                        ? json_encode($iface['vpn_peers'], JSON_UNESCAPED_UNICODE)
                        : null;
                    $stmt->execute([
                        $nodeId,
                        $iface['name'] ?? 'unknown',
                        $iface['mac'] ?? null,
                        $iface['ip'] ?? null,
                        $iface['ipv6'] ?? null,
                        $iface['netmask'] ?? null,
                        $iface['ipv6_netmask'] ?? null,
                        $iface['gateway'] ?? null,
                        $iface['gateway6'] ?? null,
                        $iface['status'] ?? 'unknown',
                        $iface['speed'] ?? 0,
                        $iface['rx_bytes'] ?? 0,
                        $iface['tx_bytes'] ?? 0,
                        $vpnType !== null ? mb_substr($vpnType, 0, 32) : null,
                        $vpnPeers,
                    ]);
                }
            }

            try {
                ensure_network_neighbors_table($pdo);
                $pdo->prepare("DELETE FROM network_neighbors WHERE node_id = ?")->execute([$nodeId]);
                if (count($neighbors) > 0) {
                    $nstmt = $pdo->prepare("INSERT INTO network_neighbors (node_id, ip, mac, iface, family) VALUES (?, ?, ?, ?, ?)");
                    foreach ($neighbors as $row) {
                        $ip = trim((string)($row['ip'] ?? ''));
                        if ($ip === '') {
                            continue;
                        }
                        $nstmt->execute([
                            $nodeId,
                            mb_substr($ip, 0, 45),
                            mb_substr((string)($row['mac'] ?? ''), 0, 32) ?: null,
                            mb_substr((string)($row['iface'] ?? ''), 0, 100) ?: null,
                            (int)($row['family'] ?? (strpos($ip, ':') !== false ? 6 : 4)),
                        ]);
                    }
                }
            } catch (Exception $e) {
                app_log_warning('network_neighbors: ' . $e->getMessage());
            }
            
            echo json_encode(['success' => true, 'count' => count($interfaces), 'neighbors' => count($neighbors)]);
            exit;
        }
        
        // Прием данных о портах от агента
        global $nodeInfo;
        $raw = file_get_contents('php://input');
        $data = $raw !== '' ? json_decode($raw, true) : null;
        
        if ($data === null && $raw !== '') {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid JSON']);
            exit;
        }
        
        // Если запрос от агента, используем node_id из токена
        $nodeId = $nodeInfo ? $nodeInfo['id'] : ($data['node_id'] ?? null);
        
        if (!$nodeId) {
            http_response_code(400);
            echo json_encode(['error' => 'node_id is required']);
            exit;
        }
        
        // Поддержка формата от агента (массив портов)
        $ports = null;
        if (is_array($data) && isset($data[0]) && isset($data[0]['port'])) {
            $ports = $data;
        } elseif (isset($data['ports']) && is_array($data['ports'])) {
            $ports = $data['ports'];
        }
        
        // Если агент прислал пустой массив портов — очищаем и выходим без ошибки
        if (is_array($data) && isset($data[0]) === false && $ports === null) {
            $deleteStmt = $pdo->prepare("DELETE FROM ports WHERE node_id = ?");
            $deleteStmt->execute([$nodeId]);
            
            echo json_encode(['message' => 'No ports reported', 'count' => 0]);
            exit;
        }
        
        if ($ports && count($ports) > 0) {
            // Удаляем старые порты для этой ноды
            $deleteStmt = $pdo->prepare("DELETE FROM ports WHERE node_id = ?");
            $deleteStmt->execute([$nodeId]);
            
            // Вставляем новые порты
            $stmt = $pdo->prepare("INSERT INTO ports (node_id, port, type, status, process_name, pid) VALUES (?, ?, ?, ?, ?, ?)");
            foreach ($ports as $port) {
                $stmt->execute([
                    $nodeId,
                    $port['port'] ?? 0,
                    $port['type'] ?? 'tcp',
                    $port['status'] ?? 'open',
                    $port['process_name'] ?? null,
                    $port['pid'] ?? null
                ]);
            }
            
            echo json_encode(['message' => 'Ports updated', 'count' => count($ports)]);
            exit;
        }
        
        // Старый формат (один порт)
        http_response_code(400);
        echo json_encode(['error' => 'Invalid data format']);
    } else {
        json_error('Method not allowed', 405);
    }
} catch (Throwable $e) {
    json_exception($e, false);
}
