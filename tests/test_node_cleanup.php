<?php
/**
 * Проверки очистки зависимых записей ноды и UPnP-устройств.
 * Запуск: php tests/test_node_cleanup.php
 * Выход: 0 — все проверки прошли, 1 — есть падения.
 */
require_once __DIR__ . '/../monitoring/includes/node_cleanup.php';

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$pdo->exec('CREATE TABLE nodes (id INTEGER PRIMARY KEY)');
$pdo->exec('CREATE TABLE upnp_devices (id INTEGER PRIMARY KEY, node_id INTEGER NULL, udn TEXT)');
$pdo->exec('CREATE TABLE upnp_services (id INTEGER PRIMARY KEY, device_id INTEGER)');
$pdo->exec('CREATE TABLE upnp_port_mappings (id INTEGER PRIMARY KEY, device_id INTEGER)');
$pdo->exec('CREATE TABLE network_interfaces (id INTEGER PRIMARY KEY, node_id INTEGER)');
$pdo->exec('CREATE TABLE network_neighbors (id INTEGER PRIMARY KEY, node_id INTEGER)');
$pdo->exec('CREATE TABLE node_updates (id INTEGER PRIMARY KEY, node_id INTEGER)');

$pdo->exec('INSERT INTO nodes (id) VALUES (1),(2),(3)');
$pdo->exec('INSERT INTO upnp_devices (id, node_id, udn) VALUES
    (1, 1, "uuid:a"), (2, 1, "uuid:b"), (3, 2, "uuid:c"),
    (4, 0, "uuid:panel"), (5, 99, "uuid:orphan")');
$pdo->exec('INSERT INTO upnp_services (device_id) VALUES (1),(2),(3),(4),(5)');
$pdo->exec('INSERT INTO upnp_port_mappings (device_id) VALUES (1),(2),(3),(4),(5)');
$pdo->exec('INSERT INTO network_interfaces (node_id) VALUES (1),(2)');
$pdo->exec('INSERT INTO network_neighbors (node_id) VALUES (1),(2)');
$pdo->exec('INSERT INTO node_updates (node_id) VALUES (1),(2)');

$passed = 0;
$failed = 0;
$check = static function (bool $ok, string $name) use (&$passed, &$failed): void {
    if ($ok) {
        $passed++;
        echo "  ok   {$name}\n";
    } else {
        $failed++;
        echo "  FAIL {$name}\n";
    }
};
$count = static fn(string $sql): int => (int)$pdo->query($sql)->fetchColumn();

node_purge_dependents($pdo, 1);

$check($count('SELECT COUNT(*) FROM upnp_devices WHERE node_id = 1') === 0, 'удаление ноды чистит её UPnP-устройства');
$check($count('SELECT COUNT(*) FROM upnp_services WHERE device_id IN (1,2)') === 0, 'сервисы устройств ноды удалены');
$check($count('SELECT COUNT(*) FROM upnp_port_mappings WHERE device_id IN (1,2)') === 0, 'port mapping устройств ноды удалены');
$check($count('SELECT COUNT(*) FROM network_interfaces WHERE node_id = 1') === 0, 'интерфейсы ноды удалены');
$check($count('SELECT COUNT(*) FROM network_neighbors WHERE node_id = 1') === 0, 'соседи ноды удалены');
$check($count('SELECT COUNT(*) FROM node_updates WHERE node_id = 1') === 0, 'записи обновлений ноды удалены');
$check($count('SELECT COUNT(*) FROM upnp_devices WHERE node_id = 2') === 1, 'чужие UPnP-устройства не тронуты');
$check($count('SELECT COUNT(*) FROM network_interfaces WHERE node_id = 2') === 1, 'чужие интерфейсы не тронуты');
$check($count('SELECT COUNT(*) FROM upnp_devices WHERE node_id = 0') === 1, 'устройства панели не тронуты');

$cleaned = upnp_cleanup_orphans($pdo);
$check($cleaned === 1, 'сиротское устройство удалено');
$check($count('SELECT COUNT(*) FROM upnp_devices WHERE id = 5') === 0, 'сиротского устройства нет');
$check($count('SELECT COUNT(*) FROM upnp_services WHERE device_id = 5') === 0, 'сервисы сироты удалены');
$check($count('SELECT COUNT(*) FROM upnp_port_mappings WHERE device_id = 5') === 0, 'mapping сироты удалены');
$check($count('SELECT COUNT(*) FROM upnp_devices WHERE id = 4') === 1, 'устройство панели осталось');

$deleted = upnp_delete_devices($pdo, [3]);
$check($deleted === 1, 'ручное удаление устройства работает');
$check($count('SELECT COUNT(*) FROM upnp_devices WHERE id = 3') === 0, 'устройство удалено');
$check($count('SELECT COUNT(*) FROM upnp_services WHERE device_id = 3') === 0, 'сервисы удалённого устройства удалены');
$check($count('SELECT COUNT(*) FROM upnp_port_mappings WHERE device_id = 3') === 0, 'mapping удалённого устройства удалены');

echo "Итог: passed={$passed} failed={$failed}\n";
exit($failed === 0 ? 0 : 1);
