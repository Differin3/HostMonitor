<?php
require_once __DIR__ . '/includes/layout.php';

render_layout_start(
    'Карта сети',
    'network-map',
    '<button class="primary" type="button" id="netmap-refresh"><i data-lucide="refresh-cw"></i> Обновить</button>'
);
?>
<link rel="stylesheet" href="<?= htmlspecialchars(monitoring_asset('/frontend/css/network_map.css')) ?>">
<link rel="stylesheet" href="<?= htmlspecialchars(monitoring_asset('/frontend/css/network_map_extra.css')) ?>">

<div class="netmap" id="netmap">
    <aside class="netmap-tools">
        <button class="netmap-tool active" type="button" data-tool="select" title="Выбор"><i data-lucide="mouse-pointer-2"></i></button>
        <button class="netmap-tool" type="button" data-tool="pan" title="Перемещение холста"><i data-lucide="move"></i></button>
        <button class="netmap-tool" type="button" id="netmap-zoom-in" title="Приблизить"><i data-lucide="zoom-in"></i></button>
        <button class="netmap-tool" type="button" id="netmap-zoom-out" title="Отдалить"><i data-lucide="zoom-out"></i></button>
        <button class="netmap-tool" type="button" id="netmap-fit" title="Вписать"><i data-lucide="maximize"></i></button>
        <button class="netmap-tool" type="button" id="netmap-reset" title="Сбросить позиции"><i data-lucide="rotate-ccw"></i></button>
        <button class="netmap-tool" type="button" id="netmap-pause" title="Пауза анимации трафика"><i data-lucide="pause"></i></button>
    </aside>

    <div class="netmap-toolbar" id="netmap-toolbar" role="toolbar" aria-label="Фильтры и действия карты">
        <div class="netmap-search">
            <i data-lucide="search"></i>
            <input type="search" id="netmap-search" placeholder="Поиск: имя, IP, модель…" autocomplete="off">
        </div>
        <select id="netmap-filter-status" title="Статус">
            <option value="">Все статусы</option>
            <option value="online">Онлайн</option>
            <option value="offline">Офлайн</option>
            <option value="problem">Только с проблемами</option>
        </select>
        <select id="netmap-filter-type" title="Тип узла">
            <option value="">Все типы</option>
            <option value="server">Агенты</option>
            <option value="router">Роутеры / шлюзы</option>
            <option value="core">Ядро</option>
            <option value="switch">Коммутаторы</option>
            <option value="ap">Точки доступа</option>
            <option value="device">UPnP-устройства</option>
            <option value="printer">Принтеры</option>
            <option value="media">Медиа</option>
            <option value="client">Клиенты</option>
            <option value="vpn">VPN-туннели</option>
        </select>
        <button type="button" class="netmap-tb-btn" id="netmap-toolbar-toggle" title="Дополнительные фильтры и экспорт" aria-expanded="false">
            <i data-lucide="sliders-horizontal"></i>
        </button>
        <select class="netmap-tb-more" id="netmap-filter-vendor" title="Вендор">
            <option value="">Все вендоры</option>
        </select>
        <select class="netmap-tb-more" id="netmap-color-mode" title="Раскраска">
            <option value="type">Цвет: тип</option>
            <option value="status">Цвет: статус</option>
            <option value="vendor">Цвет: вендор</option>
            <option value="load">Цвет: нагрузка</option>
        </select>
        <select class="netmap-tb-more" id="netmap-group-mode" title="Группировка">
            <option value="none">Без групп</option>
            <option value="subnet">Группы: подсети</option>
            <option value="vendor">Группы: вендоры</option>
            <option value="type">Группы: типы</option>
            <option value="owner">Группы: владелец</option>
            <option value="provider">Группы: провайдеры</option>
            <option value="country">Группы: страны</option>
        </select>
        <label class="netmap-check netmap-tb-more" title="Показать DHCP-клиентов из таблиц UPnP-шлюзов">
            <input type="checkbox" id="netmap-show-clients"> DHCP
        </label>
        <label class="netmap-check netmap-tb-more" title="Показать соседей из ARP-таблиц агентов (не мониторятся)">
            <input type="checkbox" id="netmap-show-arp"> ARP
        </label>
        <label class="netmap-check netmap-tb-more" title="Показать VPN-туннели (WireGuard / AmneziaWG / tun)">
            <input type="checkbox" id="netmap-show-vpn"> VPN
        </label>
        <label class="netmap-check netmap-tb-more" title="Показывать подписи всех связей">
            <input type="checkbox" id="netmap-show-labels"> Подписи
        </label>
        <span class="netmap-toolbar-sep netmap-tb-more" aria-hidden="true"></span>
        <button type="button" class="netmap-tb-btn netmap-tb-more" id="netmap-snapshot" title="Сохранить снимок топологии">
            <i data-lucide="camera"></i>
        </button>
        <button type="button" class="netmap-tb-btn netmap-tb-more" id="netmap-snapshots-open" title="Снимки топологии">
            <i data-lucide="history"></i>
        </button>
        <button type="button" class="netmap-tb-btn netmap-tb-more" id="netmap-export-png" title="Экспорт PNG">
            <i data-lucide="image-down"></i>
        </button>
        <button type="button" class="netmap-tb-btn netmap-tb-more" id="netmap-export-svg" title="Экспорт SVG">
            <i data-lucide="file-code"></i>
        </button>
        <button type="button" class="netmap-tb-btn netmap-tb-more" id="netmap-export-json" title="Экспорт JSON">
            <i data-lucide="braces"></i>
        </button>
        <button type="button" class="netmap-tb-btn" id="netmap-noc" title="NOC-режим">
            <i data-lucide="monitor-dot"></i>
        </button>
        <button type="button" class="netmap-tb-btn" id="netmap-fullscreen" title="Полный экран">
            <i data-lucide="expand"></i>
        </button>
    </div>

    <div class="netmap-stage" id="netmap-stage">
        <svg class="netmap-links" id="netmap-links"></svg>
        <div class="netmap-nodes" id="netmap-nodes"></div>
        <div class="netmap-loading" id="netmap-loading" aria-live="polite" aria-busy="true">
            <div class="netmap-loading-spinner" aria-hidden="true"></div>
            <p>Загрузка карты узлов…</p>
        </div>
        <div class="netmap-empty hidden" id="netmap-empty">
            <i data-lucide="share-2"></i>
            <h3>Нет узлов</h3>
            <p>Добавьте ноды, чтобы построить карту сети</p>
        </div>
        <div class="netmap-legend" id="netmap-legend"></div>
        <div class="netmap-minimap" id="netmap-minimap" title="Мини-карта: клик — переместить вид">
            <div class="netmap-minimap-view" id="netmap-minimap-view"></div>
        </div>
        <div class="netmap-route-hint hidden" id="netmap-route-hint">
            Выберите второй узел для маршрута <button type="button" id="netmap-route-cancel">Отмена</button>
        </div>
    </div>

    <aside class="netmap-panel" data-collapsible="netmap-inspector">
        <div class="netmap-panel-head hm-panel-head">
            <h2>Инспектор</h2>
        </div>
        <div class="netmap-stats" id="netmap-stats"></div>
        <div class="netmap-block netmap-block-main" data-collapsible="netmap-selected">
            <div class="hm-panel-head"><h3>Устройство</h3></div>
            <div class="netmap-selected" id="netmap-selected">
                <p class="muted">Выберите узел на карте</p>
            </div>
        </div>
        <div class="netmap-block hidden" id="netmap-link-block" data-collapsible="netmap-link">
            <div class="hm-panel-head"><h3>Связь</h3></div>
            <div class="netmap-selected" id="netmap-link"></div>
        </div>
        <div class="netmap-block" data-collapsible="netmap-neighbors">
            <div class="hm-panel-head"><h3>Связи</h3></div>
            <div class="netmap-neighbors" id="netmap-neighbors"></div>
        </div>
        <div class="netmap-block" data-collapsible="netmap-alerts">
            <div class="hm-panel-head"><h3>Проблемы</h3></div>
            <div class="netmap-alerts" id="netmap-alerts"></div>
        </div>
        <div class="netmap-block netmap-block-changes hidden" id="netmap-changes-block" data-collapsible="netmap-changes">
            <div class="hm-panel-head"><h3>Изменения</h3></div>
            <div class="netmap-alerts" id="netmap-changes"></div>
        </div>
    </aside>

    <div class="modal hidden" id="netmap-snapshots-modal">
        <div class="modal-dialog" style="max-width: 620px;">
            <div class="modal-header">
                <h2>Снимки топологии</h2>
                <button class="modal-close" type="button" id="netmap-snapshots-close"><i data-lucide="x"></i></button>
            </div>
            <div class="netmap-snapshots-body" id="netmap-snapshots-list"></div>
        </div>
    </div>
</div>
<?php
render_layout_end(['/frontend/js/net-gear.js', '/frontend/js/network_map.js']);
