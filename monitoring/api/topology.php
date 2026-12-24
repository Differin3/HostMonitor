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

try {
    // Убираем UPnP-устройства, оставшиеся от удалённых нод, чтобы карта не рисовала
    // их связи с несуществующими узлами.
    upnp_cleanup_orphans($pdo);
    if (function_exists('nodes_refresh_presence_status')) {
        nodes_refresh_presence_status($pdo);
    }
    $nodes = [];
    try {
        $nodes = $pdo->query("SELECT id, name, host, status, last_seen FROM nodes ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Exception $e) {
        $nodes = [];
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
        $stmt = $pdo->query("SELECT nn.node_id, nn.ip FROM network_neighbors nn INNER JOIN nodes n ON n.id = nn.node_id");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $neighByNode[(int)$row['node_id']][] = (string)$row['ip'];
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
        foreach (($extra['hosts'] ?? []) as $h) {
            if (!is_array($h)) {
                continue;
            }
            $hip = topo_any_ip((string)($h['ip'] ?? ''));
            if ($hip) {
                $dhcpIps[] = $hip;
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
            'subnet' => $host ? topo_cidr((string)$host) : '',
            'manufacturer' => $d['manufacturer'] ?? '',
            'model_name' => $d['model_name'] ?? '',
            'is_igd' => (int)($d['is_igd'] ?? 0),
            'discovered_by' => (int)($d['node_id'] ?? 0),
            'ports_up' => topo_ports_up($d['ports'] ?? null),
            'bytes_sent' => (int)($d['bytes_sent'] ?? 0),
            'bytes_received' => (int)($d['bytes_received'] ?? 0),
            'wan_link' => $d['wan_link'] ?? '',
            'connection_status' => $d['connection_status'] ?? '',
            'dhcp_ips' => $dhcpIps,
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
        $addLink($uplink, $dev['id'], $label, $kind);
    }

    // Связи между устройствами по данным CDP (CISCO-CDP-MIB)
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
            if ($lp !== '' && isset($portMap[strtolower($lp)])) {
                $pp = $portMap[strtolower($lp)];
                $traffic = (int)($pp['rx_bps'] ?? 0) + (int)($pp['tx_bps'] ?? 0);
            }
            $label = ($lp !== '' ? $lp : 'CDP') . ($rp !== '' ? ' ↔ ' . $rp : '');
            if ($traffic > 0) {
                $label .= ' · ' . topo_fmt_bps($traffic);
            }
            $addLink($nid, $pid, $label, 'lan', ['busy' => $traffic > 0, 'traffic' => $traffic]);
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
                        $addLink($rid, $sid, 'LAN ' . $d, 'lan');
                        continue 3;
                    }
                }
            }
        }
    }

    foreach ($graph as $dev) {
        if (!in_array($dev['kind'] ?? '', ['device', 'switch', 'ap'], true) && empty($dev['is_igd'])) {
            continue;
        }
        if (($dev['kind'] ?? '') === 'router' || ($dev['kind'] ?? '') === 'core' || !empty($dev['is_igd'])) {
            continue;
        }
        if (isset($parentOf[$dev['id']])) {
            continue;
        }
        $host = $dev['host'] ?? '';
        $attached = false;
        if ($host) {
            foreach ($igd as $router) {
                if (!empty($router['host']) && topo_same_subnet((string)$host, (string)$router['host'])) {
                    $addLink($router['id'], $dev['id'], $dev['subnet'] ?: 'LAN', 'lan');
                    $attached = true;
                    break;
                }
            }
        }
        if (!$attached && !empty($dev['discovered_by'])) {
            $ownerId = 'node-' . (int)$dev['discovered_by'];
            if (isset($graph[$ownerId])) {
                $addLink($ownerId, $dev['id'], 'SSDP', 'lan');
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
        foreach ($node['neighbors'] ?? [] as $nip) {
            $ip = topo_any_ip((string)$nip);
            if ($ip && !empty($ipIndex[$ip])) {
                $candidates = array_merge($candidates, $ipIndex[$ip]);
            }
        }
        $candidates = array_values(array_filter($candidates, static fn($id) => $id !== $node['id']));
        $parent = topo_best_parent($candidates, $graph);
        $label = 'lan';
        $kind = 'lan';
        if ($parent && (($node['gateway'] ?? '') !== '' || ($node['gateway6'] ?? '') !== '')) {
            $g4 = $node['gateway'] ?? '';
            $g6 = $node['gateway6'] ?? '';
            $label = 'gw ' . ($g4 ?: $g6);
        }
        if (!$parent) {
            foreach ($node['lan_ips'] ?? [] as $lan) {
                $ip = topo_any_ip((string)($lan['ip'] ?? ''));
                if ($ip && !empty($dhcpIndex[$ip])) {
                    $parent = $dhcpIndex[$ip];
                    $label = 'DHCP ' . $ip;
                    break;
                }
            }
        }
        if ($parent) {
            $switchId = topo_unique_switch($graph, $node, $parent);
            if ($switchId) {
                $parent = $switchId;
                $label = ($node['subnet'] ?: 'access') . ' · L2';
            }
            $addLink($parent, $node['id'], $label, $kind);
            continue;
        }
        $host = topo_ip((string)($node['host'] ?? ''));
        if ($host && !topo_private($host)) {
            $addLink('wan', $node['id'], $host, 'wan');
        }
    }

    foreach ($graph as $node) {
        if ($node['id'] === 'wan' || isset($parentOf[$node['id']])) {
            continue;
        }
        if (($node['kind'] ?? '') === 'server') {
            $host = topo_ip((string)($node['host'] ?? ''));
            if ($host && !topo_private($host)) {
                $addLink('wan', $node['id'], $host, 'wan');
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
    }
    unset($link);

    echo json_encode([
        'nodes' => array_values($graph),
        'links' => $links,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    json_exception($e);
}
