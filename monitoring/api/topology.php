<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../includes/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/node_cleanup.php';

header('Content-Type: application/json; charset=utf-8');

$pdo = getDbConnection();
require_api_auth($pdo);

function topo_ip(string $ip): ?string
{
    $ip = trim($ip);
    if ($ip === '' || $ip === 'N/A' || $ip === '—' || $ip === '-') {
        return null;
    }
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ?: null;
}

function topo_private(string $ip): bool
{
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        return false;
    }
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
}

function topo_mask_long(?string $mask): int
{
    if (!$mask || $mask === 'N/A') {
        return ip2long('255.255.255.0') ?: 0;
    }
    $long = ip2long($mask);
    return $long === false ? (ip2long('255.255.255.0') ?: 0) : $long;
}

function topo_same_subnet(string $a, string $b, ?string $mask = null): bool
{
    $ia = ip2long($a);
    $ib = ip2long($b);
    if ($ia === false || $ib === false) {
        return false;
    }
    $m = topo_mask_long($mask);
    return ($ia & $m) === ($ib & $m);
}

function topo_cidr(string $ip, ?string $mask = null): string
{
    $m = topo_mask_long($mask);
    $net = ip2long($ip);
    if ($net === false) {
        return $ip;
    }
    $network = long2ip($net & $m);
    $bits = substr_count(decbin((int)$m & 0xFFFFFFFF), '1');
    if ($bits < 8) {
        $bits = 24;
    }
    return $network . '/' . $bits;
}

function topo_vendor(string $haystack): string
{
    $s = strtolower($haystack);
    if (preg_match('/cisco|linksys|meraki/', $s)) {
        return 'cisco';
    }
    if (preg_match('/huawei|honor/', $s)) {
        return 'huawei';
    }
    if (preg_match('/mikrotik|routerboard|routeros/', $s)) {
        return 'mikrotik';
    }
    if (preg_match('/keenetic/', $s)) {
        return 'keenetic';
    }
    return 'generic';
}

function topo_kind_upnp(array $d): string
{
    $s = strtolower(($d['device_type'] ?? '') . ' ' . ($d['model_name'] ?? '') . ' ' . ($d['friendly_name'] ?? '') . ' ' . ($d['model_description'] ?? '') . ' ' . ($d['ssdp_server'] ?? ''));
    $name = strtolower(trim((string)($d['friendly_name'] ?? '')));

    // Устройства, найденные агентом через LLDP/SNMP (сетевые железяки)
    $discovered = ($d['ssdp_st'] ?? '') === 'lldp'
        || stripos((string)($d['ssdp_server'] ?? ''), 'snmp') !== false
        || stripos((string)($d['ssdp_server'] ?? ''), 'lldp') !== false
        || stripos((string)($d['ssdp_server'] ?? ''), 'cdp') !== false;
    if ($discovered) {
        if (preg_match('/core|backbone/', $name) || preg_match('/\bccr\b|asr9k|\bne40\b|\bne8000\b|core.?router/', $s)) {
            return 'core';
        }
        if (preg_match('/catalyst|\bswitch\b|ws-c|c(?:2960|3560|3750|3850|9200|9300|9500)|nexus|crs\d|s57|s67|dgs-|procurve|aruba|edgeswitch|sg\d{3}/', $s)) {
            return 'switch';
        }
        if (preg_match('/bras|peer|gate|border|edge|^r\d+|^sw[-_]?\d+|router|cisco ios|7200|isr\d/', $name . ' ' . $s)) {
            return 'router';
        }
        return 'router';
    }

    if (preg_match('/ccr|asr9k|\bne40\b|\bne8000\b|core.?router/', $s)) {
        return 'core';
    }
    if ((int)($d['is_igd'] ?? 0) === 1 || preg_match('/gateway|igd|router/', $s)) {
        return 'router';
    }
    if (preg_match('/catalyst|switch|crs\d|s57|s67|c9200/', $s)) {
        return 'switch';
    }
    if (preg_match('/access.?point|\bap\b|hap /', $s)) {
        return 'ap';
    }
    return 'device';
}

/** uuid:xxx::urn:... → uuid:xxx */
function topo_norm_udn(string $udn): string
{
    $udn = strtolower(trim($udn));
    if ($udn === '') {
        return '';
    }
    if (strpos($udn, '::') !== false) {
        $udn = explode('::', $udn, 2)[0];
    }
    return $udn;
}

function topo_upnp_merge(array $a, array $b): array
{
    $la = !empty($a['last_seen']) ? (int)strtotime((string)$a['last_seen']) : 0;
    $lb = !empty($b['last_seen']) ? (int)strtotime((string)$b['last_seen']) : 0;
    // База — более свежая запись
    $base = $lb > $la ? $b : $a;
    $other = $lb > $la ? $a : $b;

    foreach (['friendly_name', 'manufacturer', 'model_name', 'model_number', 'device_type',
              'host', 'wan_ip', 'wan_link', 'connection_status', 'software', 'hardware_version'] as $k) {
        if (($base[$k] ?? '') === '' && ($other[$k] ?? '') !== '') {
            $base[$k] = $other[$k];
        }
    }
    $base['is_igd'] = max((int)($base['is_igd'] ?? 0), (int)($other['is_igd'] ?? 0));
    $base['bytes_sent'] = max((int)($base['bytes_sent'] ?? 0), (int)($other['bytes_sent'] ?? 0));
    $base['bytes_received'] = max((int)($base['bytes_received'] ?? 0), (int)($other['bytes_received'] ?? 0));
    $base['mapping_count'] = max((int)($base['mapping_count'] ?? 0), (int)($other['mapping_count'] ?? 0));
    if (topo_ports_up($other['ports'] ?? null) > topo_ports_up($base['ports'] ?? null)) {
        $base['ports'] = $other['ports'];
    }
    // last_seen всегда самый свежий
    if ($lb > $la) {
        $base['last_seen'] = $b['last_seen'];
    } elseif ($la > 0) {
        $base['last_seen'] = $a['last_seen'];
    }
    return $base;
}

/**
 * Одно физическое UPnP-устройство часто приходит с разных нод / ST / USN.
 * Схлопываем по нормализованному UDN, затем по IP хоста.
 * При слиянии берём свежий last_seen (иначе карта показывает offline).
 */
function topo_dedupe_upnp(array $rows): array
{
    $byKey = [];
    foreach ($rows as $d) {
        if (!is_array($d)) {
            continue;
        }
        $udn = topo_norm_udn((string)($d['udn'] ?? ''));
        $host = topo_ip((string)($d['host'] ?? '')) ?: strtolower(trim((string)($d['host'] ?? '')));
        $key = $udn !== '' ? 'u:' . $udn : ($host !== '' ? 'h:' . $host : 'i:' . (int)($d['id'] ?? 0));
        if (!isset($byKey[$key])) {
            $byKey[$key] = $d;
        } else {
            $byKey[$key] = topo_upnp_merge($byKey[$key], $d);
        }
    }

    $byHost = [];
    foreach ($byKey as $d) {
        $host = topo_ip((string)($d['host'] ?? '')) ?: '';
        if ($host === '') {
            $byHost['id:' . (int)($d['id'] ?? 0)] = $d;
            continue;
        }
        if (!isset($byHost[$host])) {
            $byHost[$host] = $d;
        } else {
            $byHost[$host] = topo_upnp_merge($byHost[$host], $d);
        }
    }
    return array_values($byHost);
}

function topo_ip6(string $ip): ?string
{
    $ip = strtolower(trim(explode('%', $ip, 2)[0]));
    if ($ip === '' || $ip === 'n/a' || $ip === '::' || $ip === '::1' || strpos($ip, 'fe80:') === 0) {
        return null;
    }
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ?: null;
}

function topo_any_ip(string $ip): ?string
{
    return topo_ip($ip) ?: topo_ip6($ip);
}

function topo_skip_iface(string $name): bool
{
    return (bool)preg_match('/^(lo(\d+)?$|docker|veth|br-|virbr|cni|flannel|calico|kube)/i', $name);
}

function topo_ports_up($json): int
{
    if (is_array($json)) {
        $ports = $json;
    } else {
        $ports = json_decode((string)$json, true);
    }
    if (!is_array($ports)) {
        return 0;
    }
    $n = 0;
    foreach ($ports as $p) {
        if (!is_array($p)) {
            continue;
        }
        $up = $p['up'] ?? null;
        if ($up === true || $up === 1 || $up === '1' || $up === 'true') {
            $n++;
            continue;
        }
        $oper = strtolower((string)($p['oper'] ?? $p['status'] ?? $p['ifOperStatus'] ?? ''));
        if ($oper === 'up' || $oper === '1') {
            $n++;
        }
    }
    return $n;
}

function topo_fmt_bps(int $bps): string
{
    if ($bps >= 1048576) {
        return round($bps / 1048576, 1) . ' МБ/с';
    }
    if ($bps >= 1024) {
        return round($bps / 1024, 1) . ' КБ/с';
    }
    return $bps . ' Б/с';
}

function topo_node_busy(array $n): bool
{
    $kind = $n['kind'] ?? '';
    if ($kind === 'wan' || $kind === 'subnet' || ($n['id'] ?? '') === 'wan') {
        return false;
    }
    if (($n['status'] ?? '') !== 'online') {
        return false;
    }
    return ((float)($n['network_in'] ?? 0) + (float)($n['network_out'] ?? 0)) >= 8192;
}

function topo_node_online(array $n): bool
{
    $kind = $n['kind'] ?? '';
    if ($kind === 'wan' || $kind === 'subnet' || ($n['id'] ?? '') === 'wan') {
        return true;
    }
    // DHCP/ARP-соседи не имеют heartbeat: для линии важно лишь, что запись
    // существует; «online» у клиента — отдельное, более строгое состояние.
    if ($kind === 'client') {
        return true;
    }
    return ($n['status'] ?? '') === 'online';
}

function topo_best_parent(array $ids, array $graph): ?string
{
    $ids = array_values(array_unique(array_filter($ids)));
    if (!$ids) {
        return null;
    }
    $rank = ['core' => 4, 'router' => 3, 'switch' => 2, 'ap' => 1];
    $ids = array_values(array_filter($ids, static function ($id) use ($graph, $rank) {
        return isset($rank[$graph[$id]['kind'] ?? '']);
    }));
    if (!$ids) {
        return null;
    }
    usort($ids, static function ($a, $b) use ($graph, $rank) {
        return ($rank[$graph[$b]['kind'] ?? ''] ?? 0) <=> ($rank[$graph[$a]['kind'] ?? ''] ?? 0);
    });
    return $ids[0];
}

function topo_unique_switch(array $graph, array $hostNode, string $parentId): ?string
{
    $parent = $graph[$parentId] ?? null;
    if (!$parent || !in_array($parent['kind'] ?? '', ['router', 'core'], true)) {
        return null;
    }
    $probeIps = [];
    foreach ($hostNode['lan_ips'] ?? [] as $lan) {
        if (!empty($lan['ip']) && (int)($lan['family'] ?? 4) !== 6) {
            $probeIps[] = $lan;
        }
    }
    $host = topo_ip((string)($hostNode['host'] ?? ''));
    if ($host) {
        $probeIps[] = ['ip' => $host, 'mask' => '255.255.255.0'];
    }
    $found = [];
    foreach ($graph as $dev) {
        if (($dev['kind'] ?? '') !== 'switch' || empty($dev['host'])) {
            continue;
        }
        foreach ($probeIps as $lan) {
            if (topo_same_subnet((string)$lan['ip'], (string)$dev['host'], $lan['mask'] ?? null)) {
                $found[$dev['id']] = true;
                break;
            }
        }
    }
    if (count($found) === 1) {
        return array_key_first($found);
    }
    return null;
}

function topo_vpn_label(string $type): string
{
    switch (strtolower(trim($type))) {
        case 'wireguard':
            return 'WireGuard';
        case 'amneziawg':
            return 'AmneziaWG';
        case 'openvpn':
            return 'OpenVPN';
        case 'tun':
            return 'tun/tap';
        case 'ppp':
            return 'PPP';
        case 'ipsec':
            return 'IPsec';
        case 'gre':
            return 'GRE';
        default:
            return $type !== '' ? strtoupper($type) : 'VPN';
    }
}

function topo_endpoint_host(string $endpoint): string
{
    $endpoint = trim($endpoint);
    if ($endpoint === '') {
        return '';
    }
    if ($endpoint[0] === '[') {
        $close = strpos($endpoint, ']');
        $host = $close !== false ? substr($endpoint, 1, $close - 1) : $endpoint;
    } else {
        $parts = explode(':', $endpoint);
        $host = $parts[0] ?? '';
    }
    $host = strtolower(trim($host));
    if ($host === '') {
        return '';
    }
    return topo_ip($host) ?: topo_ip6($host) ?: (preg_match('/^[a-z0-9._-]+$/i', $host) ? $host : '');
}

function topo_layout_load(PDO $pdo): array
{
    try {
        $stmt = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = 'netmap_layout'");
        $stmt->execute();
        $raw = (string)($stmt->fetchColumn() ?: '');
        $decoded = $raw !== '' ? json_decode($raw, true) : null;
        return is_array($decoded) ? $decoded : [];
    } catch (Throwable $e) {
        return [];
    }
}

function topo_layout_save(PDO $pdo, array $positions): int
{
    $stmt = $pdo->prepare(
        "INSERT INTO settings (setting_key, setting_value) VALUES ('netmap_layout', ?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
    );
    $stmt->execute([json_encode($positions, JSON_UNESCAPED_UNICODE)]);
    return count($positions);
}

function topo_history(PDO $pdo, int $nodeId, string $range): array
{
    $ranges = ['15m' => 900, '1h' => 3600, '6h' => 21600, '24h' => 86400];
    if (!isset($ranges[$range])) {
        $range = '1h';
    }
    $since = date('Y-m-d H:i:s', time() - $ranges[$range]);
    $out = ['node_id' => $nodeId, 'range' => $range, 'series' => [], 'iface' => []];

    try {
        $stmt = $pdo->prepare(
            "SELECT timestamp, cpu_percent, memory_percent, disk_percent, network_in, network_out
             FROM metrics WHERE node_id = ? AND timestamp >= ?
             ORDER BY timestamp ASC"
        );
        $stmt->execute([$nodeId, $since]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $step = max(1, (int)ceil(count($rows) / 80));
        foreach ($rows as $i => $r) {
            if ($i % $step !== 0 && $i !== count($rows) - 1) {
                continue;
            }
            $out['series'][] = [
                't' => (int)strtotime((string)$r['timestamp']),
                'cpu' => (float)($r['cpu_percent'] ?? 0),
                'mem' => (float)($r['memory_percent'] ?? 0),
                'disk' => (float)($r['disk_percent'] ?? 0),
                'nin' => (float)($r['network_in'] ?? 0),
                'nout' => (float)($r['network_out'] ?? 0),
            ];
        }
    } catch (Throwable $e) {
        // История не должна ломать карту.
    }

    try {
        $stmt = $pdo->prepare(
            "SELECT timestamp, SUM(rx_sec) AS rx, SUM(tx_sec) AS tx
             FROM network_interface_metrics
             WHERE node_id = ? AND timestamp >= ?
             GROUP BY timestamp ORDER BY timestamp ASC"
        );
        $stmt->execute([$nodeId, $since]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $step = max(1, (int)ceil(count($rows) / 80));
        foreach ($rows as $i => $r) {
            if ($i % $step !== 0 && $i !== count($rows) - 1) {
                continue;
            }
            $out['iface'][] = [
                't' => (int)strtotime((string)$r['timestamp']),
                'rx' => (float)($r['rx'] ?? 0),
                'tx' => (float)($r['tx'] ?? 0),
            ];
        }
    } catch (Throwable $e) {
        // Per-interface метрики опциональны.
    }

    return $out;
}

$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$requestAction = $_GET['action'] ?? null;

if ($requestAction === 'history') {
    $nodeId = (int)($_GET['node_id'] ?? 0);
    if ($nodeId <= 0) {
        json_error('node_id required');
    }
    $range = (string)($_GET['range'] ?? '1h');
    echo json_encode(topo_history($pdo, $nodeId, $range), JSON_UNESCAPED_UNICODE);
    exit;
}

if ($requestAction === 'layout') {
    if ($requestMethod === 'POST') {
        if (($auth['auth'] ?? '') !== 'session') {
            json_error('Only panel users can save layout', 403);
        }
        $data = json_decode((string)file_get_contents('php://input'), true) ?: [];
        $raw = $data['positions'] ?? [];
        $clean = [];
        if (is_array($raw)) {
            foreach ($raw as $id => $pos) {
                if (count($clean) >= 500 || !is_array($pos)) {
                    continue;
                }
                $x = $pos['x'] ?? null;
                $y = $pos['y'] ?? null;
                if (!is_numeric($x) || !is_numeric($y)) {
                    continue;
                }
                $x = (float)$x;
                $y = (float)$y;
                if (!is_finite($x) || !is_finite($y)) {
                    continue;
                }
                $key = substr((string)$id, 0, 60);
                if ($key === '') {
                    continue;
                }
                $clean[$key] = ['x' => round($x, 1), 'y' => round($y, 1)];
            }
        }
        $saved = topo_layout_save($pdo, $clean);
        echo json_encode(['success' => true, 'saved' => $saved]);
        exit;
    }
    echo json_encode(['layout' => topo_layout_load($pdo)], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    // Убираем UPnP-устройства, оставшиеся от удалённых нод, чтобы карта не рисовала
    // их связи с несуществующими узлами.
    upnp_cleanup_orphans($pdo);
    if (function_exists('nodes_refresh_presence_status')) {
        nodes_refresh_presence_status($pdo);
    }
    $nodes = [];
    try {
        $nodes = $pdo->query("SELECT id, name, host, status, last_seen, provider_name, country FROM nodes ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Exception $e) {
        try {
            // Старые установки без provider_name/country.
            $nodes = $pdo->query("SELECT id, name, host, status, last_seen FROM nodes ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Exception $e2) {
            $nodes = [];
        }
    }
    $hbTimeout = function_exists('node_heartbeat_timeout_sec') ? node_heartbeat_timeout_sec() : 180;
    foreach ($nodes as &$nRow) {
        $nRow['status'] = function_exists('node_presence_from_last_seen')
            ? node_presence_from_last_seen(
                isset($nRow['last_seen']) ? (string)$nRow['last_seen'] : null,
                $hbTimeout
            )
            : ((($nRow['status'] ?? '') === 'online') ? 'online' : 'offline');
    }
    unset($nRow);

    $metrics = [];
    try {
        $stmt = $pdo->query("SELECT m.node_id, m.cpu_percent, m.memory_percent, m.disk_percent, m.network_in, m.network_out
            FROM metrics m
            INNER JOIN (
                SELECT node_id, MAX(timestamp) AS ts FROM metrics GROUP BY node_id
            ) t ON t.node_id = m.node_id AND t.ts = m.timestamp");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $metrics[(int)$row['node_id']] = $row;
        }
    } catch (Exception $e) {
        // metrics optional
    }

    $ifacesByNode = [];
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS network_interfaces (
            id INT AUTO_INCREMENT PRIMARY KEY,
            node_id INT NOT NULL,
            name VARCHAR(100) NOT NULL,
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
            timestamp TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (node_id) REFERENCES nodes(id) ON DELETE CASCADE
        )");
        foreach ([
            'ALTER TABLE network_interfaces ADD COLUMN gateway VARCHAR(45) DEFAULT NULL AFTER netmask',
            'ALTER TABLE network_interfaces ADD COLUMN ipv6 VARCHAR(45) DEFAULT NULL AFTER ip',
            'ALTER TABLE network_interfaces ADD COLUMN ipv6_netmask VARCHAR(45) DEFAULT NULL AFTER netmask',
            'ALTER TABLE network_interfaces ADD COLUMN gateway6 VARCHAR(45) DEFAULT NULL AFTER gateway',
        ] as $sql) {
            try {
                $pdo->exec($sql);
            } catch (Exception $e) {
                // exists
            }
        }
        $stmt = $pdo->query("SELECT ni.* FROM network_interfaces ni INNER JOIN nodes n ON n.id = ni.node_id");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $ifacesByNode[(int)$row['node_id']][] = $row;
        }
    } catch (Exception $e) {
        $ifacesByNode = [];
    }

    $neighByNode = [];
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS network_neighbors (
            id INT AUTO_INCREMENT PRIMARY KEY,
            node_id INT NOT NULL,
            ip VARCHAR(45) NOT NULL,
            mac VARCHAR(32) DEFAULT NULL,
            iface VARCHAR(100) DEFAULT NULL,
            family TINYINT DEFAULT 4,
            timestamp TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (node_id) REFERENCES nodes(id) ON DELETE CASCADE
        )");
        $stmt = $pdo->query("SELECT nn.node_id, nn.ip, nn.mac, nn.iface, nn.timestamp
            FROM network_neighbors nn INNER JOIN nodes n ON n.id = nn.node_id");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $neighByNode[(int)$row['node_id']][] = [
                'ip' => (string)$row['ip'],
                'mac' => (string)($row['mac'] ?? ''),
                'iface' => (string)($row['iface'] ?? ''),
                'timestamp' => (string)($row['timestamp'] ?? ''),
            ];
        }
    } catch (Exception $e) {
        $neighByNode = [];
    }

    $upnp = [];
    try {
        // Только устройства панели (node_id 0/NULL) или устройства существующих нод.
        $upnp = topo_dedupe_upnp($pdo->query(
            "SELECT d.* FROM upnp_devices d
             LEFT JOIN nodes n ON n.id = d.node_id
             WHERE d.node_id IS NULL OR d.node_id = 0 OR n.id IS NOT NULL"
        )->fetchAll(PDO::FETCH_ASSOC) ?: []);
    } catch (Exception $e) {
        $upnp = [];
    }

    $mapCounts = [];
    try {
        foreach ($pdo->query("SELECT device_id, COUNT(*) AS c FROM upnp_port_mappings GROUP BY device_id") as $row) {
            $mapCounts[(int)$row['device_id']] = (int)$row['c'];
        }
    } catch (Throwable $e) {
        $mapCounts = [];
    }

    $includeClients = !empty($_GET['clients']);
    $graph = [];
    $links = [];
    $parentOf = [];
    $seenLink = [];

    $addNode = function (array $n) use (&$graph): void {
        $graph[$n['id']] = $n;
    };
    $addLink = function (string $from, string $to, string $label, string $kind = 'lan', array $meta = []) use (&$links, &$seenLink, &$parentOf): void {
        if ($from === $to) {
            return;
        }
        $key = $from < $to ? "$from|$to" : "$to|$from";
        // VPN-туннель может идти между теми же узлами, что и LAN-связь —
        // это отдельная линия, не даём дедупликации её потерять.
        if ($kind === 'vpn') {
            $key .= '|vpn';
        }
        if (isset($seenLink[$key])) {
            return;
        }
        $seenLink[$key] = true;
        if (!isset($parentOf[$to])) {
            $parentOf[$to] = $from;
        }
        $links[] = array_merge([
            'from' => $from,
            'to' => $to,
            'label' => $label,
            'kind' => $kind,
        ], $meta);
    };

    $addNode([
        'id' => 'wan',
        'kind' => 'wan',
        'vendor' => 'generic',
        'name' => 'WAN',
        'host' => '',
        'status' => 'online',
        'subnet' => '',
        'detail' => 'Интернет / ISP',
    ]);

    foreach ($nodes as $n) {
        $id = 'node-' . (int)$n['id'];
        $host = topo_ip((string)($n['host'] ?? '')) ?: (string)($n['host'] ?? '');
        $met = $metrics[(int)$n['id']] ?? [];
        $lanIps = [];
        $gateway = null;
        $gateway6 = null;
        $ipv6 = null;
        $mask = '255.255.255.0';
        $ifacesUp = 0;
        $rxBytes = 0;
        $txBytes = 0;
        foreach ($ifacesByNode[(int)$n['id']] ?? [] as $iface) {
            if (!empty($iface['vpn_type'])) {
                // VPN-интерфейс не считается LAN-адресом: для него строим
                // отдельные узлы/связи туннелей ниже.
                $st = strtolower((string)($iface['status'] ?? ''));
                if ($st === 'up' || $st === '1') {
                    $ifacesUp++;
                }
                $rxBytes += (int)($iface['rx_bytes'] ?? 0);
                $txBytes += (int)($iface['tx_bytes'] ?? 0);
                continue;
            }
            if (topo_skip_iface((string)$iface['name'])) {
                continue;
            }
            $ip = topo_ip((string)($iface['ip'] ?? ''));
            if ($ip) {
                $lanIps[] = ['ip' => $ip, 'mask' => $iface['netmask'] ?? $mask, 'name' => $iface['name'], 'family' => 4];
            }
            $ip6 = topo_ip6((string)($iface['ipv6'] ?? ''));
            if ($ip6) {
                $lanIps[] = ['ip' => $ip6, 'mask' => $iface['ipv6_netmask'] ?? '', 'name' => $iface['name'], 'family' => 6];
                if (!$ipv6) {
                    $ipv6 = $ip6;
                }
            }
            $gw = topo_ip((string)($iface['gateway'] ?? ''));
            if ($gw) {
                $gateway = $gw;
                $mask = $iface['netmask'] ?? $mask;
            }
            $gw6 = topo_ip6((string)($iface['gateway6'] ?? ''));
            if ($gw6) {
                $gateway6 = $gw6;
            }
            $st = strtolower((string)($iface['status'] ?? ''));
            if ($st === 'up' || $st === '1') {
                $ifacesUp++;
            }
            $rxBytes += (int)($iface['rx_bytes'] ?? 0);
            $txBytes += (int)($iface['tx_bytes'] ?? 0);
        }
        $addNode([
            'id' => $id,
            'kind' => 'server',
            'vendor' => 'generic',
            'name' => $n['name'] ?: $id,
            'host' => $host,
            'status' => ($n['status'] ?? '') === 'online' ? 'online' : 'offline',
            'last_seen' => $n['last_seen'] ?? null,
            'provider_name' => $n['provider_name'] ?? '',
            'country' => $n['country'] ?? '',
            'subnet' => $host && topo_private((string)$host) ? topo_cidr((string)$host, $mask) : '',
            'gateway' => $gateway,
            'gateway6' => $gateway6,
            'ipv6' => $ipv6,
            'lan_ips' => $lanIps,
            'neighbors' => $neighByNode[(int)$n['id']] ?? [],
            'cpu_usage' => $met['cpu_percent'] ?? null,
            'memory_usage' => $met['memory_percent'] ?? null,
            'disk_usage' => $met['disk_percent'] ?? null,
            'network_in' => (float)($met['network_in'] ?? 0),
            'network_out' => (float)($met['network_out'] ?? 0),
            'ifaces_up' => $ifacesUp,
            'rx_bytes' => $rxBytes,
            'tx_bytes' => $txBytes,
            'raw_id' => (int)$n['id'],
            'detail' => 'Агент HostMonitor',
        ]);
    }

    foreach ($upnp as $d) {
        $id = 'upnp-' . (int)$d['id'];
        $host = topo_ip((string)($d['host'] ?? '')) ?: (string)($d['host'] ?? '');
        $wanIp = topo_ip((string)($d['wan_ip'] ?? ''));
        $last = !empty($d['last_seen']) ? strtotime((string)$d['last_seen']) : 0;
        // UPnP-скан реже heartbeat; 10 мин согласовано с «живым» инспектором
        $online = $last > 0 && (time() - $last) < 600;
        $vendor = topo_vendor(($d['manufacturer'] ?? '') . ' ' . ($d['model_name'] ?? '') . ' ' . ($d['friendly_name'] ?? ''));
        $kind = topo_kind_upnp($d);
        $extra = $d['extra'] ?? [];
        if (is_string($extra) && $extra !== '') {
            $decoded = json_decode($extra, true);
            $extra = is_array($decoded) ? $decoded : [];
        }
        $portsArr = $d['ports'] ?? [];
        if (is_string($portsArr)) {
            $decoded = json_decode($portsArr, true);
            $portsArr = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($portsArr)) {
            $portsArr = [];
        }
        $dhcpIps = [];
        $dhcpHosts = [];
        foreach (($extra['hosts'] ?? []) as $h) {
            if (!is_array($h)) {
                continue;
            }
            $hip = topo_any_ip((string)($h['ip'] ?? ''));
            if ($hip) {
                $dhcpIps[] = $hip;
                $dhcpHosts[] = [
                    'ip' => $hip,
                    'name' => trim((string)($h['name'] ?? $h['hostname'] ?? '')),
                    'mac' => trim((string)($h['mac'] ?? '')),
                ];
            }
        }
        $addNode([
            'id' => $id,
            'kind' => $kind,
            'vendor' => $vendor,
            'name' => $d['friendly_name'] ?: ($d['model_name'] ?: 'UPnP'),
            'host' => $host,
            'wan_ip' => $wanIp,
            'status' => $online ? 'online' : 'offline',
            'last_seen' => $d['last_seen'] ?? null,
            'subnet' => $host ? topo_cidr((string)$host) : '',
            'manufacturer' => $d['manufacturer'] ?? '',
            'model_name' => $d['model_name'] ?? '',
            'device_type' => $d['device_type'] ?? '',
            'ssdp_st' => $d['ssdp_st'] ?? '',
            'is_igd' => (int)($d['is_igd'] ?? 0),
            'discovered_by' => (int)($d['node_id'] ?? 0),
            'ports_up' => topo_ports_up($d['ports'] ?? null),
            'mapping_count' => $mapCounts[(int)$d['id']] ?? 0,
            'bytes_sent' => (int)($d['bytes_sent'] ?? 0),
            'bytes_received' => (int)($d['bytes_received'] ?? 0),
            'wan_link' => $d['wan_link'] ?? '',
            'connection_status' => $d['connection_status'] ?? '',
            'dhcp_ips' => $dhcpIps,
            'dhcp_hosts' => $dhcpHosts,
            'wlan' => is_array($extra['wlan'] ?? null) ? $extra['wlan'] : [],
            'wlan_clients' => is_array($extra['wlan_clients'] ?? null) ? $extra['wlan_clients'] : [],
            'dhcp' => is_array($extra['dhcp'] ?? null) ? $extra['dhcp'] : null,
            'cdp' => is_array($extra['cdp'] ?? null) ? $extra['cdp'] : [],
            'ips' => is_array($extra['ips'] ?? null) ? $extra['ips'] : [],
            'ports' => $portsArr,
            'detail' => trim(($d['manufacturer'] ?? '') . ' ' . ($d['model_name'] ?? '')),
        ]);
    }

    $ipIndex = [];
    $dhcpIndex = [];
    foreach ($graph as $nid => $n) {
        foreach ([(string)($n['host'] ?? ''), (string)($n['wan_ip'] ?? ''), (string)($n['ipv6'] ?? '')] as $cand) {
            $ip = topo_any_ip($cand);
            if ($ip) {
                $ipIndex[$ip][] = $nid;
            }
        }
        foreach ($n['lan_ips'] ?? [] as $lan) {
            $ip = topo_any_ip((string)($lan['ip'] ?? ''));
            if ($ip) {
                $ipIndex[$ip][] = $nid;
            }
        }
        foreach ($n['dhcp_ips'] ?? [] as $hip) {
            $dhcpIndex[$hip] = $nid;
        }
    }

    // DHCP/ARP-клиенты как листья на карте (только по запросу ?clients=1).
    if ($includeClients) {
        $clientSeeds = [];
        $addSeed = static function (string $ip, array $meta) use (&$clientSeeds): void {
            if ($ip === '') {
                return;
            }
            if (!isset($clientSeeds[$ip])) {
                $clientSeeds[$ip] = $meta;
                return;
            }
            if (($meta['source'] ?? '') === 'dhcp' && ($clientSeeds[$ip]['source'] ?? '') !== 'dhcp') {
                $clientSeeds[$ip] = array_merge($clientSeeds[$ip], array_filter($meta, static fn($v) => $v !== '' && $v !== null));
            } elseif (empty($clientSeeds[$ip]['name']) && !empty($meta['name'])) {
                $clientSeeds[$ip]['name'] = $meta['name'];
            }
            if (empty($clientSeeds[$ip]['mac']) && !empty($meta['mac'])) {
                $clientSeeds[$ip]['mac'] = $meta['mac'];
            }
        };
        foreach ($graph as $n) {
            foreach (($n['dhcp_hosts'] ?? []) as $h) {
                $ip = topo_any_ip((string)($h['ip'] ?? ''));
                if (!$ip) {
                    continue;
                }
                $addSeed($ip, [
                    'name' => (string)($h['name'] ?? ''),
                    'mac' => (string)($h['mac'] ?? ''),
                    'source' => 'dhcp',
                    'owner' => (int)($n['discovered_by'] ?? 0),
                    'device_id' => (string)($n['id'] ?? ''),
                ]);
            }
            if (($n['kind'] ?? '') === 'server') {
                foreach (($n['neighbors'] ?? []) as $nb) {
                    if (!is_array($nb)) {
                        continue;
                    }
                    $ip = topo_any_ip((string)($nb['ip'] ?? ''));
                    if (!$ip) {
                        continue;
                    }
                    $mac = strtolower(trim((string)($nb['mac'] ?? '')));
                    // Пустая/мультикастовая запись — это не хост, а остаток ARP.
                    if ($mac === '' || $mac === '00:00:00:00:00:00' || $mac === 'ff:ff:ff:ff:ff:ff') {
                        continue;
                    }
                    // Шлюз и собственные адреса агента не показываем как клиентов.
                    $gw = topo_any_ip((string)($n['gateway'] ?? '')) ?: topo_any_ip((string)($n['gateway6'] ?? ''));
                    if ($gw && $ip === $gw) {
                        continue;
                    }
                    $inSubnet = false;
                    foreach (($n['lan_ips'] ?? []) as $lan) {
                        if ((int)($lan['family'] ?? 4) !== 4) {
                            continue;
                        }
                        if (topo_same_subnet($ip, (string)($lan['ip'] ?? ''), $lan['mask'] ?? null)) {
                            $inSubnet = true;
                            break;
                        }
                    }
                    if (!$inSubnet) {
                        continue;
                    }
                    $addSeed($ip, [
                        'name' => '',
                        'mac' => $mac,
                        'source' => 'arp',
                        'owner' => (int)($n['raw_id'] ?? 0),
                        'iface' => (string)($nb['iface'] ?? ''),
                        'timestamp' => (string)($nb['timestamp'] ?? ''),
                    ]);
                }
            }
        }
        foreach ($clientSeeds as $ip => $seed) {
            if (!empty($ipIndex[$ip]) || !topo_private((string)$ip)) {
                continue;
            }
            $cid = 'client-' . substr(md5((string)$ip), 0, 10);
            $source = strtolower((string)($seed['source'] ?? 'arp'));
            // DHCP-клиент онлайн, только пока UPnP-шлюз, который его отдал, онлайн.
            $online = false;
            if ($source === 'dhcp') {
                $deviceId = (string)($seed['device_id'] ?? '');
                $online = $deviceId !== '' ? (($graph[$deviceId]['status'] ?? '') === 'online') : true;
            }
            $name = trim((string)($seed['name'] ?? ''));
            $detail = $source === 'dhcp'
                ? ($online ? 'DHCP-клиент' : 'DHCP-клиент (шлюз offline)')
                : 'ARP-сосед (не мониторится)';
            $addNode([
                'id' => $cid,
                'kind' => 'client',
                'vendor' => 'generic',
                'name' => $name !== '' ? $name : (string)$ip,
                'host' => (string)$ip,
                'mac' => (string)($seed['mac'] ?? ''),
                'status' => $online ? 'online' : 'seen',
                'subnet' => topo_cidr((string)$ip),
                'discovered_by' => (int)($seed['owner'] ?? 0),
                'client_source' => $source,
                'client_iface' => (string)($seed['iface'] ?? ''),
                'last_seen' => $seed['timestamp'] ?? null,
                'detail' => $detail,
            ]);
            $ipIndex[$ip][] = $cid;
        }
    }

    // VPN-туннели: интерфейсы wg/awg/tun/... и пиры WireGuard/AmneziaWG.
    $vpnNodes = [];
    foreach ($ifacesByNode as $nodeId => $ifaceRows) {
        $ownerId = 'node-' . (int)$nodeId;
        if (!isset($graph[$ownerId])) {
            continue;
        }
        $ownerRaw = (int)$nodeId;
        foreach ($ifaceRows as $iface) {
            $vpnType = (string)($iface['vpn_type'] ?? '');
            if ($vpnType === '') {
                continue;
            }
            $ifaceName = trim((string)($iface['name'] ?? 'vpn'));
            $ifaceUp = in_array(strtolower((string)($iface['status'] ?? '')), ['up', '1', 'true'], true);
            $ifaceLabel = topo_vpn_label($vpnType);
            $peers = $iface['vpn_peers'] ?? null;
            if (is_string($peers) && $peers !== '') {
                $decoded = json_decode($peers, true);
                $peers = is_array($decoded) ? $decoded : [];
            }
            if (!is_array($peers)) {
                $peers = [];
            }

            if (!$peers) {
                $key = 'iface:' . $ownerId . ':' . $ifaceName;
                if (!isset($vpnNodes[$key])) {
                    $vid = 'vpn-' . substr(md5($key), 0, 10);
                    $vpnNodes[$key] = $vid;
                    $addNode([
                        'id' => $vid,
                        'kind' => 'vpn',
                        'vendor' => 'generic',
                        'name' => $ifaceName,
                        'host' => topo_ip((string)($iface['ip'] ?? '')) ?: '',
                        'status' => $ifaceUp ? 'online' : 'offline',
                        'subnet' => '',
                        'discovered_by' => $ownerRaw,
                        'vpn_type' => $vpnType,
                        'vpn_iface' => $ifaceName,
                        'endpoint' => '',
                        'allowed_ips' => '',
                        'detail' => $ifaceLabel . ' · ' . $ifaceName,
                        'last_seen' => null,
                        'rx_bytes' => (int)($iface['rx_bytes'] ?? 0),
                        'tx_bytes' => (int)($iface['tx_bytes'] ?? 0),
                    ]);
                }
                $addLink($ownerId, $vpnNodes[$key], $ifaceLabel, 'vpn', [
                    'source' => 'vpn',
                    'via' => $ifaceLabel,
                    'vpn_type' => $vpnType,
                    'iface' => $ifaceName,
                    'traffic' => 0,
                ]);
                continue;
            }

            foreach ($peers as $peer) {
                if (!is_array($peer)) {
                    continue;
                }
                $peerType = (string)($peer['type'] ?? $vpnType);
                $peerLabel = topo_vpn_label($peerType);
                $endpoint = trim((string)($peer['endpoint'] ?? ''));
                $endpointHost = topo_endpoint_host($endpoint);
                $allowed = trim((string)($peer['allowed_ips'] ?? ''));
                $peerName = trim((string)($peer['name'] ?? ''));
                $allowedFirstRaw = trim((string)explode(',', $allowed)[0]);
                $virtualIp = topo_ip((string)explode('/', $allowedFirstRaw)[0]) ?: '';
                $handshake = (int)($peer['latest_handshake'] ?? 0);
                $keepalive = (int)($peer['persistent_keepalive'] ?? 0);
                $rx = (int)($peer['rx_bytes'] ?? 0);
                $tx = (int)($peer['tx_bytes'] ?? 0);
                // Счётчики rx/tx накопительные и не говорят о текущей связи:
                // ориентируемся на свежесть handshake/last_ref. Для OpenVPN
                // status обновляется раз в минуту, поэтому окно короче.
                $handshakeWindow = $peerType === 'openvpn' ? 180 : 1800;
                $online = $ifaceUp && $handshake > 0 && (time() - $handshake) < $handshakeWindow;

                $target = null;
                foreach (array_filter([$endpointHost, $virtualIp]) as $matchIp) {
                    if (empty($ipIndex[$matchIp])) {
                        continue;
                    }
                    foreach ($ipIndex[$matchIp] as $cand) {
                        if ($cand !== $ownerId && !in_array($graph[$cand]['kind'] ?? '', ['vpn', 'client'], true)) {
                            $target = $cand;
                            break 2;
                        }
                    }
                }
                if (!$target) {
                    $key = 'peer:' . $endpointHost . '|' . $allowed;
                    if ($endpointHost === '' && $allowed === '') {
                        $key = 'peer:' . $ownerId . ':' . $ifaceName . ':' . md5((string)json_encode($peer));
                    }
                    if (!isset($vpnNodes[$key])) {
                        $vid = 'vpn-' . substr(md5($key), 0, 10);
                        $vpnNodes[$key] = $vid;
                        $nodeHost = ($peerType === 'openvpn' && $virtualIp !== '') ? $virtualIp : $endpointHost;
                        $name = $peerName !== ''
                            ? $peerName
                            : ($endpointHost !== '' ? $endpointHost : ($allowedFirstRaw !== '' ? $allowedFirstRaw : ('peer ' . $ifaceName)));
                        $addNode([
                            'id' => $vid,
                            'kind' => 'vpn',
                            'vendor' => 'generic',
                            'name' => $name,
                            'host' => $nodeHost,
                            'status' => $online ? 'online' : 'offline',
                            'subnet' => $virtualIp !== '' ? topo_cidr($virtualIp) : '',
                            'discovered_by' => $ownerRaw,
                            'vpn_type' => $peerType,
                            'vpn_iface' => $ifaceName,
                            'endpoint' => $endpoint,
                            'allowed_ips' => $allowed,
                            'latest_handshake' => $handshake,
                            'keepalive' => $keepalive,
                            'rx_bytes' => $rx,
                            'tx_bytes' => $tx,
                            'last_seen' => $handshake > 0 ? date('Y-m-d H:i:s', $handshake) : null,
                            'detail' => $peerLabel . ($peerName !== '' ? ' · ' . $peerName : ' peer') . ' · ' . $ifaceName,
                            'network_in' => 0,
                            'network_out' => 0,
                        ]);
                    } elseif ($online) {
                        $graph[$vpnNodes[$key]]['status'] = 'online';
                        $graph[$vpnNodes[$key]]['last_seen'] = $handshake > 0 ? date('Y-m-d H:i:s', $handshake) : ($graph[$vpnNodes[$key]]['last_seen'] ?? null);
                    }
                    $target = $vpnNodes[$key];
                }
                $addLink($ownerId, $target, $peerLabel, 'vpn', [
                    'source' => 'vpn',
                    'via' => $peerLabel,
                    'vpn_type' => $peerType,
                    'iface' => $ifaceName,
                    'endpoint' => $endpoint,
                    'allowed_ips' => $allowed,
                    'latest_handshake' => $handshake,
                    'traffic' => 0,
                ]);
            }
        }
    }

    $igd = array_filter($graph, static fn($n) => in_array($n['kind'] ?? '', ['router', 'core'], true) || !empty($n['is_igd']));

    foreach ($igd as $dev) {
        if ($dev['id'] === 'wan') {
            continue;
        }
        $wanIp = $dev['wan_ip'] ?? null;
        $uplink = 'wan';
        $label = $wanIp ? 'WAN ' . $wanIp : 'uplink';
        $kind = 'wan';
        if ($wanIp && topo_private($wanIp)) {
            foreach ($igd as $other) {
                if ($other['id'] === $dev['id'] || empty($other['host'])) {
                    continue;
                }
                if (topo_same_subnet($wanIp, (string)$other['host'])) {
                    $uplink = $other['id'];
                    $label = $wanIp . ' → ' . $other['host'];
                    $kind = 'lan';
                    break;
                }
            }
        }
        // Аплинк в интернет рисуем только при реальном WAN-адресе;
        // внутренние устройства лабы связываются между собой по CDP/LAN.
        if (!$wanIp) {
            continue;
        }
        $addLink($uplink, $dev['id'], $label, $kind, [
            'source' => $kind === 'wan' ? 'uplink' : 'wan-link',
            'via' => 'wan',
        ]);
    }

    // Связи между устройствами по данным CDP (CISCO-CDP-MIB) и LLDP (IEEE 802.1AB)
    $nameIndex = [];
    foreach ($graph as $nid => $n) {
        $nm = strtolower(trim((string)($n['name'] ?? '')));
        if ($nm === '') {
            continue;
        }
        $nameIndex[$nm] = $nid;
        if (strpos($nm, '.') !== false) {
            $nameIndex[explode('.', $nm, 2)[0]] = $nid;
        }
    }
    foreach ($graph as $nid => $n) {
        $portMap = [];
        foreach (($n['ports'] ?? []) as $p) {
            if (is_array($p) && !empty($p['name'])) {
                $portMap[strtolower((string)$p['name'])] = $p;
            }
        }
        foreach (($n['cdp'] ?? []) as $nb) {
            if (!is_array($nb)) {
                continue;
            }
            $peer = strtolower(trim((string)($nb['device_id'] ?? '')));
            if ($peer === '') {
                continue;
            }
            $peerKey = strpos($peer, '.') !== false ? explode('.', $peer, 2)[0] : $peer;
            $pid = $nameIndex[$peer] ?? $nameIndex[$peerKey] ?? null;
            if (!$pid || $pid === $nid) {
                continue;
            }
            $lp = trim((string)($nb['local_port'] ?? ''));
            $rp = trim((string)($nb['device_port'] ?? ''));
            $traffic = 0;
            $speedMbps = 0;
            if ($lp !== '' && isset($portMap[strtolower($lp)])) {
                $pp = $portMap[strtolower($lp)];
                $traffic = (int)($pp['rx_bps'] ?? 0) + (int)($pp['tx_bps'] ?? 0);
                $speedMbps = (int)($pp['speed'] ?? 0);
            }
            $label = ($lp !== '' ? $lp : 'CDP') . ($rp !== '' ? ' ↔ ' . $rp : '');
            if ($traffic > 0) {
                $label .= ' · ' . topo_fmt_bps($traffic);
            }
            $source = strtolower(trim((string)($n['ssdp_st'] ?? ''))) === 'lldp' ? 'lldp' : 'cdp';
            $addLink($nid, $pid, $label, 'lan', [
                'busy' => $traffic > 0,
                'traffic' => $traffic,
                'source' => $source,
                'via' => $source,
                'from_port' => $lp,
                'to_port' => $rp,
                'speed_mbps' => $speedMbps,
            ]);
        }
    }

    // Хост/агент ↔ роутер, если их адреса в одной подсети (напр. агент в лабовой сети)
    foreach ($graph as $sid => $sn) {
        if (($sn['kind'] ?? '') !== 'server') {
            continue;
        }
        foreach ($sn['lan_ips'] ?? [] as $lan) {
            $lip = topo_any_ip((string)($lan['ip'] ?? ''));
            if (!$lip || (int)($lan['family'] ?? 4) === 6) {
                continue;
            }
            $lmask = $lan['mask'] ?? null;
            foreach ($graph as $rid => $rn) {
                if ($rid === $sid || !in_array($rn['kind'] ?? '', ['router', 'core', 'switch'], true)) {
                    continue;
                }
                foreach (($rn['ips'] ?? []) as $dip) {
                    $d = topo_any_ip((string)($dip['ip'] ?? ''));
                    if ($d && topo_same_subnet($lip, $d, $lmask)) {
                        $addLink($rid, $sid, 'LAN ' . $d, 'lan', [
                            'source' => 'subnet',
                            'via' => 'lan',
                            'remote_ip' => $d,
                        ]);
                        continue 3;
                    }
                }
            }
        }
    }

    foreach ($graph as $dev) {
        if (!in_array($dev['kind'] ?? '', ['device', 'switch', 'ap', 'client'], true) && empty($dev['is_igd'])) {
            continue;
        }
        if (($dev['kind'] ?? '') === 'router' || ($dev['kind'] ?? '') === 'core' || !empty($dev['is_igd'])) {
            continue;
        }
        if (isset($parentOf[$dev['id']])) {
            continue;
        }
        $isClient = ($dev['kind'] ?? '') === 'client';
        $clientSource = (string)($dev['client_source'] ?? 'arp');
        $host = $dev['host'] ?? '';
        $attached = false;
        if ($host) {
            foreach ($igd as $router) {
                if (!empty($router['host']) && topo_same_subnet((string)$host, (string)$router['host'])) {
                    $label = $isClient
                        ? ($clientSource === 'dhcp' ? 'DHCP' : 'ARP')
                        : ($dev['subnet'] ?: 'LAN');
                    $addLink($router['id'], $dev['id'], $label, 'lan', [
                        'source' => $isClient ? $clientSource : 'subnet',
                        'via' => $isClient ? ($clientSource === 'dhcp' ? 'dhcp' : 'arp') : 'lan',
                    ]);
                    $attached = true;
                    break;
                }
            }
        }
        if (!$attached && !empty($dev['discovered_by'])) {
            $ownerId = 'node-' . (int)$dev['discovered_by'];
            if (isset($graph[$ownerId])) {
                $addLink($ownerId, $dev['id'], $isClient ? ($clientSource === 'dhcp' ? 'DHCP' : 'ARP') : 'SSDP', 'lan', [
                    'source' => $isClient ? $clientSource : 'upnp',
                    'via' => $isClient ? 'owner' : 'ssdp',
                ]);
            }
        }
    }

    foreach ($graph as $node) {
        if (($node['kind'] ?? '') !== 'server') {
            continue;
        }
        $candidates = [];
        foreach ([(string)($node['gateway'] ?? ''), (string)($node['gateway6'] ?? '')] as $gw) {
            $ip = topo_any_ip($gw);
            if ($ip && !empty($ipIndex[$ip])) {
                $candidates = array_merge($candidates, $ipIndex[$ip]);
            }
        }
        foreach ($node['neighbors'] ?? [] as $nb) {
            $nip = is_array($nb) ? (string)($nb['ip'] ?? '') : (string)$nb;
            $ip = topo_any_ip($nip);
            if ($ip && !empty($ipIndex[$ip])) {
                $candidates = array_merge($candidates, $ipIndex[$ip]);
            }
        }
        $candidates = array_values(array_filter($candidates, static fn($id) => $id !== $node['id']));
        $parent = topo_best_parent($candidates, $graph);
        $label = 'lan';
        $kind = 'lan';
        $source = 'gateway';
        if ($parent && (($node['gateway'] ?? '') !== '' || ($node['gateway6'] ?? '') !== '')) {
            $g4 = $node['gateway'] ?? '';
            $g6 = $node['gateway6'] ?? '';
            $label = 'gw ' . ($g4 ?: $g6);
        } elseif ($parent) {
            $source = 'neighbor';
            $label = $node['subnet'] ?: 'lan';
        }
        if (!$parent) {
            foreach ($node['lan_ips'] ?? [] as $lan) {
                $ip = topo_any_ip((string)($lan['ip'] ?? ''));
                if ($ip && !empty($dhcpIndex[$ip])) {
                    $parent = $dhcpIndex[$ip];
                    $label = 'DHCP ' . $ip;
                    $source = 'dhcp';
                    break;
                }
            }
        }
        if ($parent) {
            $switchId = topo_unique_switch($graph, $node, $parent);
            if ($switchId) {
                $parent = $switchId;
                $label = ($node['subnet'] ?: 'access') . ' · L2';
                $source = 'l2';
            }
            $addLink($parent, $node['id'], $label, $kind, ['source' => $source, 'via' => $label]);
            continue;
        }
        $host = topo_ip((string)($node['host'] ?? ''));
        if ($host && !topo_private($host)) {
            $addLink('wan', $node['id'], $host, 'wan', ['source' => 'wan', 'via' => 'wan']);
        }
    }

    foreach ($graph as $node) {
        if ($node['id'] === 'wan' || isset($parentOf[$node['id']])) {
            continue;
        }
        if (($node['kind'] ?? '') === 'server') {
            $host = topo_ip((string)($node['host'] ?? ''));
            if ($host && !topo_private($host)) {
                $addLink('wan', $node['id'], $host, 'wan', ['source' => 'wan', 'via' => 'wan']);
            }
        }
    }

    // Не отдаём на карту связи, конец которых отсутствует в графе
    // (например, после удаления ноды с её UPnP-устройствами).
    $links = array_values(array_filter($links, static function ($link) use ($graph) {
        return isset($graph[$link['from']], $graph[$link['to']]);
    }));

    foreach ($links as &$link) {
        $a = $graph[$link['from']] ?? [];
        $b = $graph[$link['to']] ?? [];
        $online = topo_node_online($a) && topo_node_online($b);
        $linkTraffic = (int)($link['traffic'] ?? 0);
        $busy = $online && ($linkTraffic > 0 || topo_node_busy($a) || topo_node_busy($b));
        $link['busy'] = $busy;
        $link['activity'] = !$online ? 'down' : ($busy ? 'busy' : 'idle');
        $link['source'] = $link['source'] ?? ($link['kind'] === 'wan' ? 'wan' : 'lan');
        $speedMbps = (int)($link['speed_mbps'] ?? 0);
        $link['speed_bps'] = $speedMbps > 0 ? $speedMbps * 1000000 : 0;
        $link['utilization'] = ($link['speed_bps'] > 0 && $linkTraffic > 0)
            ? min(100, round($linkTraffic / $link['speed_bps'] * 100, 1))
            : null;
    }
    unset($link);

    echo json_encode([
        'nodes' => array_values($graph),
        'links' => $links,
        'layout' => topo_layout_load($pdo),
        'generated_at' => time(),
        'clients' => $includeClients,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    json_exception($e);
}
