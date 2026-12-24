<?php
/**
 * Очистка зависимых записей ноды.
 *
 * Часть таблиц (upnp_devices/upnp_services/upnp_port_mappings, network_neighbors)
 * в старых установках была создана без внешних ключей, поэтому при удалении ноды
 * её UPnP-устройства и связи оставались в базе и продолжали рисоваться на карте.
 * Здесь чистим их явно, независимо от наличия FK.
 */

if (!function_exists('upnp_delete_devices')) {
    function upnp_delete_devices(PDO $pdo, array $deviceIds): int
    {
        $ids = [];
        foreach ($deviceIds as $id) {
            $id = (int)$id;
            if ($id > 0) {
                $ids[$id] = true;
            }
        }
        if (!$ids) {
            return 0;
        }
        $ids = array_keys($ids);
        $in = implode(',', array_fill(0, count($ids), '?'));

        foreach (['upnp_services', 'upnp_port_mappings'] as $table) {
            try {
                $pdo->prepare("DELETE FROM `{$table}` WHERE device_id IN ($in)")->execute($ids);
            } catch (Throwable $e) {
                // Таблицы может не быть на старой установке.
            }
        }

        try {
            $stmt = $pdo->prepare("DELETE FROM upnp_devices WHERE id IN ($in)");
            $stmt->execute($ids);
            return $stmt->rowCount();
        } catch (Throwable $e) {
            return 0;
        }
    }
}

if (!function_exists('upnp_cleanup_orphans')) {
    /**
     * Удаляет UPnP-устройства, привязанные к уже удалённым нодам (node_id > 0).
     * Устройства, найденные самой панелью (node_id = 0/NULL), не трогаем.
     */
    function upnp_cleanup_orphans(PDO $pdo): int
    {
        try {
            $ids = $pdo->query(
                "SELECT d.id
                 FROM upnp_devices d
                 LEFT JOIN nodes n ON n.id = d.node_id
                 WHERE d.node_id IS NOT NULL AND d.node_id <> 0 AND n.id IS NULL"
            )->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable $e) {
            return 0;
        }
        return upnp_delete_devices($pdo, is_array($ids) ? $ids : []);
    }
}

if (!function_exists('node_purge_dependents')) {
    function node_purge_dependents(PDO $pdo, int $nodeId): void
    {
        if ($nodeId <= 0) {
            return;
        }

        try {
            $stmt = $pdo->prepare("SELECT id FROM upnp_devices WHERE node_id = ?");
            $stmt->execute([$nodeId]);
            $deviceIds = $stmt->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable $e) {
            $deviceIds = [];
        }
        if ($deviceIds) {
            upnp_delete_devices($pdo, $deviceIds);
        }
        // На случай если устройство уже без id/осиротело — добиваем остаток по node_id.
        try {
            $pdo->prepare("DELETE FROM upnp_devices WHERE node_id = ?")->execute([$nodeId]);
        } catch (Throwable $e) {
        }

        foreach (['network_interfaces', 'network_neighbors', 'node_updates'] as $table) {
            try {
                $pdo->prepare("DELETE FROM `{$table}` WHERE node_id = ?")->execute([$nodeId]);
            } catch (Throwable $e) {
                // Таблицы может не быть.
            }
        }
    }
}
