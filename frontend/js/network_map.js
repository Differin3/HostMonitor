if (window.__HOSTMONITOR_NETMAP_INIT) {
    // duplicate <script> include (preview has relative + absolute paths)
} else {
window.__HOSTMONITOR_NETMAP_INIT = true;

const POS_KEY = 'hostmonitor.netmap.positions';
const PREF_KEY = 'hostmonitor.netmap.prefs';
const SNAP_KEY = 'hostmonitor.netmap.snapshots';

const loadPrefs = () => {
    const defaults = { showLabels: false, colorMode: 'type', groupMode: 'none', showClients: false, showArp: false, showVpn: true };
    try {
        return { ...defaults, ...(JSON.parse(localStorage.getItem(PREF_KEY) || '{}') || {}) };
    } catch (e) {
        return defaults;
    }
};

const state = {
    nodes: [],
    links: [],
    selectedId: null,
    selectedLinkKey: null,
    tool: 'select',
    paused: false,
    zoom: 1,
    panX: 0,
    panY: 0,
    dragging: null,
    panning: null,
    pinch: null,
    booted: false,
    loading: false,
    prefs: loadPrefs(),
    filters: { q: '', status: '', type: '', vendor: '' },
    collapsedGroups: new Set(),
    serverLayout: {},
    routeFrom: null,
    routePath: null,
    alertLevels: new Map(),
    alertsList: [],
    changes: [],
    newIds: new Set(),
    newUntil: 0,
    historyCache: new Map(),
    historyPending: new Set(),
    historyRange: '1h',
    snapshots: [],
    noc: false,
    nocTimer: null,
    nocIndex: 0,
    miniBounds: null,
    prevNodes: null,
    prevLinks: null,
    live: null,
    fallbackTimer: null,
};

const els = {
    root: document.getElementById('netmap'),
    stage: document.getElementById('netmap-stage'),
    links: document.getElementById('netmap-links'),
    nodes: document.getElementById('netmap-nodes'),
    empty: document.getElementById('netmap-empty'),
    loading: document.getElementById('netmap-loading'),
    selected: document.getElementById('netmap-selected'),
    neighbors: document.getElementById('netmap-neighbors'),
    alerts: document.getElementById('netmap-alerts'),
    stats: document.getElementById('netmap-stats'),
    refresh: document.getElementById('netmap-refresh'),
    panel: document.querySelector('.netmap-panel'),
    linkBlock: document.getElementById('netmap-link-block'),
    linkDetails: document.getElementById('netmap-link'),
    changesBlock: document.getElementById('netmap-changes-block'),
    changes: document.getElementById('netmap-changes'),
    legend: document.getElementById('netmap-legend'),
    minimap: document.getElementById('netmap-minimap'),
    minimapView: document.getElementById('netmap-minimap-view'),
    routeHint: document.getElementById('netmap-route-hint'),
    search: document.getElementById('netmap-search'),
    filterStatus: document.getElementById('netmap-filter-status'),
    filterType: document.getElementById('netmap-filter-type'),
    filterVendor: document.getElementById('netmap-filter-vendor'),
    colorMode: document.getElementById('netmap-color-mode'),
    groupMode: document.getElementById('netmap-group-mode'),
    showClients: document.getElementById('netmap-show-clients'),
    showArp: document.getElementById('netmap-show-arp'),
    showVpn: document.getElementById('netmap-show-vpn'),
    showLabels: document.getElementById('netmap-show-labels'),
    snapshotBtn: document.getElementById('netmap-snapshot'),
    snapshotsOpen: document.getElementById('netmap-snapshots-open'),
    snapshotsModal: document.getElementById('netmap-snapshots-modal'),
    snapshotsList: document.getElementById('netmap-snapshots-list'),
    snapshotsClose: document.getElementById('netmap-snapshots-close'),
    exportPng: document.getElementById('netmap-export-png'),
    exportSvg: document.getElementById('netmap-export-svg'),
    exportJson: document.getElementById('netmap-export-json'),
    noc: document.getElementById('netmap-noc'),
    fullscreen: document.getElementById('netmap-fullscreen'),
    routeCancel: document.getElementById('netmap-route-cancel'),
    toolbar: document.getElementById('netmap-toolbar'),
    toolbarToggle: document.getElementById('netmap-toolbar-toggle'),
};

const isPreview = () => !!window.NETMAP_TOPOLOGY;

const savePrefs = () => {
    try {
        localStorage.setItem(PREF_KEY, JSON.stringify(state.prefs));
    } catch (e) {
        // ignore
    }
};

const escape = (value) => (typeof escapeHtml === 'function' ? escapeHtml(value) : String(value ?? ''));

const iconFor = (node) => {
    if (node.kind === 'wan' || node.id === 'wan') return 'cloud';
    if (node.kind === 'subnet') return 'share-2';
    if (node.kind === 'switch') return 'network';
    if (node.kind === 'ap') return 'wifi';
    if (node.kind === 'core') return 'git-fork';
    if (node.kind === 'router') return 'router';
    if (node.kind === 'printer') return 'printer';
    if (node.kind === 'media') return 'tv';
    if (node.kind === 'client') return 'user';
    if (node.kind === 'vpn') return 'shield';
    const key = `${node.name || ''} ${node.host || ''} ${node.manufacturer || ''} ${node.device_type || ''}`.toLowerCase();
    if (/printer/.test(key)) return 'printer';
    if (/media|renderer|\btv\b|dlna/.test(key)) return 'tv';
    if (/db|sql|postgres|mysql|mongo/.test(key)) return 'database';
    if (/redis|cache|memcache/.test(key)) return 'layers';
    if (/k8s|kube|worker/.test(key)) return 'box';
    if (/web|nginx|proxy|app/.test(key)) return 'monitor';
    if (node.kind === 'device') return 'radio';
    return 'server';
};

const vendorOf = (node) => {
    if (node.vendor && node.vendor !== 'generic') return node.vendor;
    if (window.HostMonitorGear) {
        return HostMonitorGear.detectVendor({
            manufacturer: node.manufacturer || node.provider_name,
            model_name: node.model_name || node.name,
            friendly_name: node.name,
        });
    }
    return 'generic';
};

const vendorLabelOf = (node) => {
    if (window.HostMonitorGear) return HostMonitorGear.vendorLabel({
        manufacturer: node.manufacturer || '',
        model_name: node.model_name || node.name,
        friendly_name: node.name,
    });
    return vendorOf(node);
};

const KIND_COLOR = {
    wan: '#93c5fd', core: '#c4b5fd', router: '#38bdf8', switch: '#94a3b8', ap: '#2dd4bf',
    device: '#a78bfa', printer: '#fbbf24', media: '#f472b6', server: '#e2e8f0',
    client: '#86efac', subnet: '#60a5fa', vpn: '#c084fc',
};

const VPN_LABEL = {
    wireguard: 'WireGuard', amneziawg: 'AmneziaWG', openvpn: 'OpenVPN', tun: 'tun/tap', ppp: 'PPP',
    ipsec: 'IPsec', gre: 'GRE',
};
const vpnLabelOf = (type) => VPN_LABEL[String(type || '').toLowerCase()] || (type ? String(type).toUpperCase() : 'VPN');
const PALETTE = ['#60a5fa', '#34d399', '#fbbf24', '#f472b6', '#a78bfa', '#2dd4bf', '#fb923c', '#93c5fd', '#f87171'];

const hashColor = (value) => {
    let h = 0;
    const s = String(value || '');
    for (let i = 0; i < s.length; i += 1) h = ((h << 5) - h + s.charCodeAt(i)) | 0;
    return PALETTE[Math.abs(h) % PALETTE.length];
};

const kindLabelOf = (node) => ({
    wan: 'Интернет',
    core: 'Ядро / CCR',
    router: 'Шлюз / роутер',
    switch: 'Коммутатор',
    ap: 'Точка доступа',
    device: 'UPnP-устройство',
    subnet: 'Сегмент LAN',
    server: 'Сервер / агент',
    client: 'DHCP/ARP-сосед',
    vpn: 'VPN-туннель',
}[node?.kind] || node?.kind || 'Узел');

const loadStyle = (node) => Math.max(Number(node?.cpu_usage) || 0, Number(node?.memory_usage) || 0, Number(node?.disk_usage) || 0);

const nodeColor = (node) => {
    if (!node) return '#94a3b8';
    const mode = state.prefs.colorMode;
    if (mode === 'status') {
        if (node.kind === 'wan' || node.kind === 'subnet') return '#93c5fd';
        return nodeIsOnline(node) ? '#4ade80' : '#f87171';
    }
    if (mode === 'vendor') return vendorOf(node) === 'generic' ? '#94a3b8' : hashColor(vendorOf(node));
    if (mode === 'load') {
        if (node.kind === 'client') return '#86efac';
        const v = loadStyle(node);
        if (!v) return '#64748b';
        if (v >= 85) return '#f87171';
        if (v >= 70) return '#fbbf24';
        return '#4ade80';
    }
    return KIND_COLOR[node.kind] || '#e2e8f0';
};

const nodeIsOnline = (node) => {
    if (!node) return false;
    if (node.kind === 'wan' || node.kind === 'subnet' || node.id === 'wan') return true;
    return node.status === 'online';
};

const nodeHasTraffic = (node) => {
    if (!node || !nodeIsOnline(node)) return false;
    if (node.kind === 'wan' || node.kind === 'subnet' || node.id === 'wan') return false;
    return (Number(node.network_in) || 0) + (Number(node.network_out) || 0) >= 256;
};

// Сосед из ARP не имеет heartbeat, но линия на карте должна оставаться активной.
const nodeLinkOnline = (node) => nodeIsOnline(node) || (node && node.kind === 'client');

const nodeStatusInfo = (node) => {
    if (!node) return { text: '—', cls: '' };
    if (node.kind === 'wan' || node.kind === 'subnet' || node.id === 'wan') {
        return { text: 'online', cls: 'status-online' };
    }
    if (node.kind === 'client') {
        if (node.client_source === 'dhcp') {
            return node.status === 'online'
                ? { text: 'DHCP', cls: 'status-online' }
                : { text: 'DHCP offline', cls: 'status-seen' };
        }
        return { text: 'ARP', cls: 'status-seen' };
    }
    return node.status === 'online'
        ? { text: 'online', cls: 'status-online' }
        : { text: 'offline', cls: 'status-offline' };
};

const linkIsBusy = (link, a, b) => {
    if (!nodeIsOnline(a) || !nodeIsOnline(b)) return false;
    if (link.activity === 'down') return false;
    if (link.busy === true || link.activity === 'busy') return true;
    if (link.busy === false || link.activity === 'idle') return false;
    return nodeHasTraffic(a) || nodeHasTraffic(b);
};

const formatBytes = (value) => {
    const n = Number(value) || 0;
    if (n < 1024) return `${Math.round(n)} Б`;
    if (n < 1048576) return `${(n / 1024).toFixed(1)} КБ`;
    if (n < 1073741824) return `${(n / 1048576).toFixed(1)} МБ`;
    return `${(n / 1073741824).toFixed(1)} ГБ`;
};

const formatRate = (value) => `${formatBytes(value)}/с`;

const formatUptime = (seconds) => {
    if (!seconds) return '—';
    const days = Math.floor(seconds / 86400);
    const hours = Math.floor((seconds % 86400) / 3600);
    if (days > 0) return `${days}д ${hours}ч`;
    const minutes = Math.floor((seconds % 3600) / 60);
    if (hours > 0) return `${hours}ч ${minutes}м`;
    return `${minutes}м`;
};

const formatTime = (value) => {
    if (!value) return '';
    const d = new Date(String(value).replace(' ', 'T'));
    if (Number.isNaN(d.getTime())) return String(value);
    return d.toLocaleString('ru-RU', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });
};

const linkKeyOf = (link) => {
    const a = String(link.from);
    const b = String(link.to);
    const base = a < b ? `${a}|${b}` : `${b}|${a}`;
    return `${base}|${link.kind || 'lan'}`;
};

const apiJson = async (url, options = {}) => {
    const res = await fetch(url, { credentials: 'include', ...options });
    const text = await res.text();
    let data = {};
    try {
        data = text ? JSON.parse(text) : {};
    } catch (e) {
        data = {};
    }
    if (!res.ok) throw new Error(data.error || `HTTP ${res.status}`);
    return data;
};

/* ---------- фильтры и группы ---------- */

const nodeSearchText = (node) => {
    const parts = [
        node.name, node.host, node.wan_ip, node.subnet, node.mac, node.detail,
        node.manufacturer, node.model_name, node.model_number, node.ipv6, node.provider_name, node.country,
        node.vpn_type, node.vpn_iface, node.endpoint, node.allowed_ips,
        ...(node.lan_ips || []).map((l) => l.ip),
        ...(node.ips || []).map((l) => (typeof l === 'string' ? l : l?.ip)),
    ];
    return parts.filter(Boolean).join(' ').toLowerCase();
};

const nodeAlertLevel = (node) => {
    const items = state.alertLevels.get(String(node?.id));
    if (!items || !items.length) return '';
    return items.some((it) => it.level === 'crit') ? 'crit' : 'warn';
};

const alertsOfNode = (node) => state.alertLevels.get(String(node?.id)) || [];

const groupKeyOf = (node) => {
    const mode = state.prefs.groupMode;
    if (mode === 'none') return null;
    if (mode === 'subnet') {
        const s = String(node.subnet || '').trim();
        return { key: `subnet:${s || 'none'}`, label: s || 'Без подсети' };
    }
    if (mode === 'vendor') {
        const id = vendorOf(node);
        return { key: `vendor:${id}`, label: vendorLabelOf(node) };
    }
    if (mode === 'type') {
        return { key: `type:${node.kind || 'device'}`, label: kindLabelOf(node) };
    }
    if (mode === 'owner') {
        if (node.discovered_by) {
            const owner = byId().get(`node-${node.discovered_by}`);
            return { key: `owner:${node.discovered_by}`, label: `Владелец: ${owner ? owner.name : 'нода ' + node.discovered_by}` };
        }
        return { key: 'owner:none', label: node.kind === 'server' ? 'Агенты HostMonitor' : 'Панель' };
    }
    if (mode === 'provider') {
        const p = String(node.provider_name || '').trim();
        return { key: `provider:${p || 'none'}`, label: p || 'Без провайдера' };
    }
    if (mode === 'country') {
        const c = String(node.country || '').trim();
        return { key: `country:${c || 'none'}`, label: c || 'Страна не указана' };
    }
    return null;
};

const passesFilters = (node, ignoreCollapsed = false) => {
    if (!node) return false;
    if (node.kind === 'client') {
        const source = node.client_source === 'dhcp' ? 'dhcp' : 'arp';
        if (source === 'dhcp' && !state.prefs.showClients) return false;
        if (source === 'arp' && !state.prefs.showArp) return false;
    }
    if (node.kind === 'vpn' && !state.prefs.showVpn) return false;
    const f = state.filters;
    if (f.status === 'online' && !nodeIsOnline(node)) return false;
    if (f.status === 'offline' && (nodeIsOnline(node) || node.status === 'seen')) return false;
    if (f.status === 'problem' && !nodeAlertLevel(node)) return false;
    if (f.type && node.kind !== f.type) return false;
    if (f.vendor && vendorOf(node) !== f.vendor) return false;
    if (f.q && !nodeSearchText(node).includes(f.q.toLowerCase())) return false;
    if (!ignoreCollapsed) {
        const g = groupKeyOf(node);
        if (g && state.collapsedGroups.has(g.key)) return false;
    }
    return true;
};

const visibleNodes = () => state.nodes.filter((node) => passesFilters(node, false));

const buildGroups = () => {
    const groups = new Map();
    state.nodes.forEach((node) => {
        if (!passesFilters(node, true)) return;
        const g = groupKeyOf(node);
        if (!g) return;
        let grp = groups.get(g.key);
        if (!grp) {
            grp = { key: g.key, label: g.label, members: [], color: hashColor(g.key) };
            groups.set(g.key, grp);
        }
        grp.members.push(node);
    });
    groups.forEach((grp) => {
        const xs = grp.members.map((n) => n.x).filter(Number.isFinite);
        const ys = grp.members.map((n) => n.y).filter(Number.isFinite);
        if (!xs.length || !ys.length) return;
        grp.bounds = {
            minX: Math.min(...xs) - 78,
            maxX: Math.max(...xs) + 78,
            minY: Math.min(...ys) - 66,
            maxY: Math.max(...ys) + 66,
        };
    });
    return [...groups.values()].filter((g) => g.bounds);
};

/* ---------- узлы / связи ---------- */

const byId = () => {
    const map = new Map();
    state.nodes.forEach((n) => map.set(String(n.id), n));
    return map;
};

const neighborsOf = (node) => {
    if (!node) return [];
    const id = String(node.id);
    const index = byId();
    const rows = [];
    state.links.forEach((link) => {
        let peer = null;
        if (String(link.from) === id) peer = index.get(String(link.to));
        else if (String(link.to) === id) peer = index.get(String(link.from));
        if (peer && passesFilters(peer, false)) rows.push({ peer, link });
    });
    return rows;
};

const textOfNode = (node) => escape(node?.name || '—');

const kvRow = (label, value) => {
    if (value == null || value === '' || value === 'N/A' || value === '—') return '';
    const text = String(value);
    return `<div><span>${escape(label)}</span><b title="${escape(text)}">${escape(text)}</b></div>`;
};

const meterRow = (label, pct) => {
    if (pct == null || pct === '' || Number.isNaN(Number(pct))) return '';
    const v = Math.max(0, Math.min(100, Number(pct)));
    const tone = v >= 85 ? 'hot' : v >= 70 ? 'warn' : 'ok';
    return `<div class="netmap-meter ${tone}"><span>${escape(label)}</span><div class="bar"><span class="fill" style="width:${v}%"></span></div><b>${v.toFixed(0)}%</b></div>`;
};

const historyHeadHtml = (range) => `
    <div class="netmap-history-head">
        <span>История узла</span>
        <select data-history-range>
            <option value="15m"${range === '15m' ? ' selected' : ''}>15 мин</option>
            <option value="1h"${range === '1h' ? ' selected' : ''}>1 час</option>
            <option value="6h"${range === '6h' ? ' selected' : ''}>6 часов</option>
            <option value="24h"${range === '24h' ? ' selected' : ''}>24 часа</option>
        </select>
    </div>`;

const sparkHtml = (label, points, maxOverride, formatter) => {
    if (!points || points.length < 2) return '';
    const vals = points.map((p) => Number(p[1]) || 0);
    const max = maxOverride || Math.max(...vals, 1) || 1;
    const w = 100;
    const h = 28;
    const n = points.length;
    const coords = points.map((p, i) => {
        const x = n === 1 ? 0 : (i / (n - 1)) * w;
        const y = h - Math.max(0, Math.min(1, (Number(p[1]) || 0) / max)) * h;
        return `${x.toFixed(1)},${y.toFixed(1)}`;
    });
    const poly = coords.join(' ');
    const area = `0,${h} ${poly} ${w},${h}`;
    const last = vals[vals.length - 1];
    const lastText = formatter ? formatter(last) : `${Math.round(last)}%`;
    return `<div class="netmap-spark"><span>${escape(label)}</span><svg viewBox="0 0 ${w} ${h}" preserveAspectRatio="none" aria-hidden="true"><polygon class="spark-area" points="${area}"/><polyline class="spark-line" points="${poly}"/></svg><b>${escape(lastText)}</b></div>`;
};

const historyHtml = (data) => {
    const series = Array.isArray(data?.series) ? data.series : [];
    const iface = Array.isArray(data?.iface) ? data.iface : [];
    let html = '';
    if (series.length >= 2) {
        html += sparkHtml('CPU', series.map((p) => [p.t, p.cpu]), 100);
        html += sparkHtml('RAM', series.map((p) => [p.t, p.mem]), 100);
        html += sparkHtml('Диск', series.map((p) => [p.t, p.disk]), 100);
        html += sparkHtml('NET ↓', series.map((p) => [p.t, p.nin]), null, formatRate);
        html += sparkHtml('NET ↑', series.map((p) => [p.t, p.nout]), null, formatRate);
    }
    if (iface.length >= 2) {
        html += sparkHtml('IF RX', iface.map((p) => [p.t, p.rx]), null, formatRate);
        html += sparkHtml('IF TX', iface.map((p) => [p.t, p.tx]), null, formatRate);
    }
    return html || '<p class="muted">Нет данных за выбранный период</p>';
};

const renderHistoryFor = (node) => {
    const box = document.getElementById('netmap-history');
    if (!box || !node) return;
    const range = state.historyRange || '1h';
    const head = historyHeadHtml(range);
    const rawId = Number(node.raw_id || 0);
    if (!rawId || isPreview()) {
        box.innerHTML = head + `<p class="muted">${isPreview() ? 'История недоступна в предпросмотре' : 'История доступна для агентов HostMonitor'}</p>`;
        return;
    }
    const key = `${rawId}|${range}`;
    const cached = state.historyCache.get(key);
    if (cached) {
        box.innerHTML = head + historyHtml(cached);
        return;
    }
    box.innerHTML = head + '<p class="muted">Загрузка истории…</p>';
    if (state.historyPending.has(key)) return;
    state.historyPending.add(key);
    apiJson(`${API_BASE}/topology.php?action=history&node_id=${rawId}&range=${encodeURIComponent(range)}`)
        .then((data) => {
            state.historyPending.delete(key);
            state.historyCache.set(key, data || {});
            const current = state.nodes.find((n) => String(n.id) === String(state.selectedId));
            if (current && Number(current.raw_id || 0) === rawId) renderHistoryFor(current);
        })
        .catch(() => {
            state.historyPending.delete(key);
            const current = document.getElementById('netmap-history');
            if (current) current.innerHTML = head + '<p class="muted">Не удалось загрузить историю</p>';
        });
};

const renderSelected = (node) => {
    if (!els.selected) return;
    if (!node) {
        els.selected.innerHTML = '<p class="muted">Выберите узел на карте</p>';
        return;
    }
    const statusInfo = nodeStatusInfo(node);
    const kindLabel = kindLabelOf(node);
    const model = [node.manufacturer, node.model_name].filter(Boolean).join(' ');
    const lan = (node.lan_ips || []).map((row) => row.ip).filter(Boolean).join(', ');
    const wlan = (node.wlan || []).map((r) => `${r.ssid || 'SSID'}${r.channel ? ' ch' + r.channel : ''}${r.clients != null ? ' · ' + r.clients + ' STA' : ''}`).join(' / ');
    const dhcp = node.dhcp && (node.dhcp.range_min || node.dhcp.routers)
        ? `${node.dhcp.range_min || '—'}–${node.dhcp.range_max || '—'} gw ${node.dhcp.routers || '—'}`
        : '';
    const routeInfo = state.routePath && (String(state.routePath.from) === String(node.id) || String(state.routePath.to) === String(node.id))
        ? `<div class="netmap-actions"><button type="button" class="netmap-action" data-clear-route><i data-lucide="x"></i>Сбросить маршрут</button></div>`
        : '';
    const actions = [];
    if (node.kind === 'server') actions.push(`<a class="netmap-action" href="nodes.php"><i data-lucide="server"></i>Нода</a>`);
    if (node.kind === 'server' && node.raw_id && !isPreview()) actions.push(`<button type="button" class="netmap-action" data-ping="${escape(node.raw_id)}"><i data-lucide="activity"></i>Пинг</button>`);
    if (String(node.id).startsWith('upnp-')) actions.push(`<a class="netmap-action" href="upnp.php"><i data-lucide="router"></i>UPnP</a>`);
    if (node.host) actions.push(`<button type="button" class="netmap-action" data-copy-ip="${escape(node.host)}"><i data-lucide="copy"></i>IP</button>`);
    if (!state.routeFrom || String(state.routeFrom) !== String(node.id)) {
        actions.push(`<button type="button" class="netmap-action" data-route="${escape(node.id)}"><i data-lucide="route"></i>Маршрут</button>`);
    }
    if (String(node.id).startsWith('upnp-') && !isPreview()) {
        actions.push(`<button type="button" class="netmap-action danger" data-del-device="${escape(String(node.id).replace(/^upnp-/, ''))}"><i data-lucide="trash-2"></i>Удалить</button>`);
    }
    els.selected.innerHTML = `
        <div class="netmap-sel-head">
            <h3 title="${escape(node.name)}">${escape(node.name)}</h3>
            <span class="status ${statusInfo.cls}">${escape(statusInfo.text)}</span>
        </div>
        <p class="muted">${escape(node.detail || model || kindLabel)}</p>
        <div class="netmap-kv">
            ${kvRow('Роль', kindLabel)}
            ${kvRow('Провайдер', node.provider_name)}
            ${kvRow('Страна', node.country)}
            ${kvRow('Host', node.host)}
            ${kvRow('MAC', node.mac)}
            ${kvRow('WAN', node.wan_ip)}
            ${kvRow('Шлюз', node.gateway)}
            ${kvRow('Шлюз v6', node.gateway6)}
            ${kvRow('Сеть', node.subnet)}
            ${kvRow('LAN', lan)}
            ${kvRow('IPv6', node.ipv6)}
            ${kvRow('WAN link', node.wan_link || node.connection_status)}
            ${kvRow('Порты up', node.ports_up)}
            ${kvRow('Интерфейсы up', node.ifaces_up)}
            ${kvRow('VPN', node.vpn_type ? vpnLabelOf(node.vpn_type) : '')}
            ${kvRow('VPN iface', node.vpn_iface)}
            ${kvRow('Endpoint', node.endpoint)}
            ${kvRow('Allowed IPs', node.allowed_ips)}
            ${kvRow('Handshake', node.vpn_type && node.last_seen ? formatTime(node.last_seen) : '')}
            ${node.vpn_type && (Number(node.rx_bytes) || Number(node.tx_bytes)) ? kvRow('VPN трафик', `${formatBytes(node.rx_bytes)} RX · ${formatBytes(node.tx_bytes)} TX`) : ''}
            ${kvRow('Port mapping', node.mapping_count)}
            ${kvRow('IGD', node.is_igd ? 'да' : '')}
            ${kvRow('Wi‑Fi', wlan)}
            ${kvRow('Wi‑Fi клиенты', Array.isArray(node.wlan_clients) && node.wlan_clients.length ? node.wlan_clients.length : '')}
            ${kvRow('DHCP', dhcp)}
            ${kvRow('DHCP клиенты', Array.isArray(node.dhcp_hosts) && node.dhcp_hosts.length ? node.dhcp_hosts.length : '')}
            ${kvRow('Клиент', node.client_source === 'dhcp' ? 'DHCP' : (node.client_source === 'arp' ? 'ARP' : ''))}
            ${kvRow('Интерфейс', node.client_iface)}
            ${kvRow('Последний раз', formatTime(node.last_seen))}
            ${(Number(node.network_in) || Number(node.network_out))
                ? kvRow('Трафик', `${formatBytes(node.network_in)}/с ↓ · ${formatBytes(node.network_out)}/с ↑`)
                : ''}
            ${(Number(node.bytes_received) || Number(node.bytes_sent))
                ? kvRow('Счётчики', `${formatBytes(node.bytes_received)} RX · ${formatBytes(node.bytes_sent)} TX`)
                : ''}
        </div>
        ${meterRow('CPU', node.cpu_usage)}
        ${meterRow('RAM', node.memory_usage)}
        ${meterRow('Диск', node.disk_usage)}
        ${actions.length ? `<div class="netmap-actions">${actions.join('')}</div>` : ''}
        ${routeInfo}
        <div class="netmap-history" id="netmap-history"></div>
    `;
    renderHistoryFor(node);
};

const SOURCE_LABEL = {
    cdp: 'CDP', lldp: 'LLDP', upnp: 'UPnP/SSDP', subnet: 'Подсеть', gateway: 'Шлюз',
    neighbor: 'Сосед (ARP)', dhcp: 'DHCP', arp: 'ARP', l2: 'L2-коммутатор',
    wan: 'WAN', uplink: 'Аплинк', 'wan-link': 'WAN-линк', lan: 'LAN', vpn: 'VPN-туннель',
};

const renderLinkDetails = (link) => {
    if (!els.linkBlock || !els.linkDetails) return;
    if (!link) {
        els.linkBlock.classList.add('hidden');
        return;
    }
    els.linkBlock.classList.remove('hidden');
    const index = byId();
    const a = index.get(String(link.from));
    const b = index.get(String(link.to));
    const traffic = Number(link.traffic) || 0;
    const util = link.utilization != null ? `${link.utilization}%` : '';
    const speed = link.speed_mbps ? `${link.speed_mbps} Мбит/с` : (link.speed_bps ? `${(link.speed_bps / 1000000).toFixed(0)} Мбит/с` : '');
    const ports = [link.from_port, link.to_port].filter(Boolean).join(' ↔ ');
    els.linkDetails.innerHTML = `
        <div class="netmap-link-card">
            <div class="netmap-sel-head">
                <h3 title="${escape(link.label || kindLabelOf(a))}">${escape(a?.name || link.from)} ↔ ${escape(b?.name || link.to)}</h3>
                <span class="status ${link.activity === 'down' ? 'status-offline' : 'status-online'}">${escape(link.activity || (link.busy ? 'busy' : 'idle'))}</span>
            </div>
            <div class="netmap-link-meta">
                <div><span>Метка</span><b>${escape(link.label || '—')}</b></div>
                <div><span>Источник</span><b>${escape(SOURCE_LABEL[link.source] || link.source || link.kind || '—')}</b></div>
                <div><span>Через</span><b>${escape(link.via || '—')}</b></div>
                <div><span>Порты</span><b>${escape(ports || '—')}</b></div>
                <div><span>Скорость</span><b>${escape(speed || '—')}</b></div>
                <div><span>Трафик</span><b>${traffic ? escape(formatRate(traffic)) : '—'}</b></div>
                <div><span>Загрузка</span><b>${escape(util || '—')}</b></div>
                <div><span>Тип</span><b>${escape(link.kind || 'lan')}</b></div>
            </div>
            <div class="netmap-actions">
                ${a ? `<button type="button" class="netmap-action" data-select-node="${escape(a.id)}">${escape(a.name)}</button>` : ''}
                ${b ? `<button type="button" class="netmap-action" data-select-node="${escape(b.id)}">${escape(b.name)}</button>` : ''}
                ${a ? `<button type="button" class="netmap-action" data-route-link="${escape(a.id)}"><i data-lucide="route"></i>Маршрут</button>` : ''}
                <button type="button" class="netmap-action" data-close-link><i data-lucide="x"></i>Закрыть</button>
            </div>
        </div>
    `;
    if (typeof lucide !== 'undefined') lucide.createIcons();
};

const renderNeighbors = (node) => {
    if (!els.neighbors) return;
    const rows = neighborsOf(node);
    if (!rows.length) {
        els.neighbors.innerHTML = '<p class="muted">Нет связей</p>';
        return;
    }
    els.neighbors.innerHTML = rows.map(({ peer, link }) => {
        const online = nodeIsOnline(peer);
        const busy = linkIsBusy(link, node, peer);
        return `
            <button type="button" class="netmap-nbor" data-select-node="${escape(peer.id)}">
                <span class="dot ${online ? (busy ? 'busy' : 'on') : 'off'}"></span>
                <span class="txt">
                    <b>${escape(peer.name)}</b>
                    <small>${escape(link.label || kindLabelOf(peer))}</small>
                </span>
            </button>
        `;
    }).join('');
};

const collectAlerts = (nodes) => {
    const levels = new Map();
    const list = [];
    (nodes || []).forEach((node) => {
        if (node.id === 'wan' || node.kind === 'subnet' || node.kind === 'client' || node.kind === 'vpn') return;
        const items = [];
        if (!nodeIsOnline(node)) {
            items.push({ level: 'crit', text: 'Не в сети' });
        } else {
            if ((Number(node.cpu_usage) || 0) > 85) items.push({ level: 'warn', text: `CPU ${Number(node.cpu_usage).toFixed(0)}%` });
            if ((Number(node.memory_usage) || 0) > 90) items.push({ level: 'warn', text: `RAM ${Number(node.memory_usage).toFixed(0)}%` });
            if ((Number(node.disk_usage) || 0) > 85) items.push({ level: 'warn', text: `Диск ${Number(node.disk_usage).toFixed(0)}%` });
            const cs = String(node.connection_status || '').toLowerCase();
            const wl = String(node.wan_link || '').toLowerCase();
            if (node.is_igd && (cs === 'disconnected' || wl === 'down')) items.push({ level: 'crit', text: 'WAN down' });
        }
        if (items.length) {
            levels.set(String(node.id), items);
            items.forEach((it) => list.push({ level: it.level, text: it.text, id: node.id, name: node.name }));
        }
    });
    state.alertLevels = levels;
    state.alertsList = list;
};

const renderAlerts = () => {
    if (!els.alerts) return;
    const alerts = state.alertsList;
    if (!alerts.length) {
        els.alerts.innerHTML = '<p class="muted">Проблем нет</p>';
        return;
    }
    els.alerts.innerHTML = alerts.slice(0, 60).map((alert) => `
        <button type="button" class="netmap-alert ${alert.level}" data-select-node="${escape(alert.id)}">
            <b>${escape(alert.name)}</b>
            <span>${escape(alert.text)}</span>
        </button>
    `).join('');
};

const renderStats = (nodes) => {
    if (!els.stats) return;
    const real = (nodes || []).filter((n) => n.id !== 'wan' && n.kind !== 'subnet' && n.kind !== 'client' && n.kind !== 'vpn');
    const online = real.filter(nodeIsOnline).length;
    const index = byId();
    const busy = state.links.filter((link) => {
        const a = index.get(String(link.from));
        const b = index.get(String(link.to));
        return a && b && linkIsBusy(link, a, b);
    }).length;
    const clients = (nodes || []).filter((n) => n.kind === 'client');
    const dhcp = clients.filter((n) => n.client_source === 'dhcp').length;
    const arp = clients.length - dhcp;
    const vpn = (nodes || []).filter((n) => n.kind === 'vpn').length;
    els.stats.innerHTML = `
        <span><b>${online}</b> online</span>
        <span><b>${Math.max(real.length - online, 0)}</b> offline</span>
        <span><b>${busy}</b> активных линий</span>
        ${vpn && state.prefs.showVpn ? `<span title="VPN-туннели и пиры"><b>${vpn}</b> VPN</span>` : ''}
        ${clients.length ? `<span title="DHCP — из таблиц UPnP-шлюзов, ARP — соседи из ARP-таблиц (не мониторятся)"><b>${dhcp}</b> DHCP</span><span><b>${arp}</b> ARP</span>` : ''}
    `;
};

const renderInspector = (node) => {
    renderSelected(node);
    const link = state.selectedLinkKey ? state.links.find((l) => linkKeyOf(l) === state.selectedLinkKey) : null;
    renderLinkDetails(link);
    renderNeighbors(node);
    renderAlerts();
    renderStats(state.nodes);
    if (typeof lucide !== 'undefined') lucide.createIcons();
};

const renderLegend = () => {
    if (!els.legend) return;
    const mode = state.prefs.colorMode;
    let items = [];
    if (mode === 'status') {
        items = [['online', '#4ade80'], ['offline', '#f87171'], ['проблема', '#fbbf24']];
    } else if (mode === 'load') {
        items = [['< 70%', '#4ade80'], ['70–85%', '#fbbf24'], ['> 85%', '#f87171']];
    } else if (mode === 'vendor') {
        const seen = new Map();
        state.nodes.forEach((n) => {
            const id = vendorOf(n);
            if (!seen.has(id)) seen.set(id, vendorLabelOf(n));
        });
        items = [...seen.entries()].slice(0, 10).map(([id, label]) => [label, id === 'generic' ? '#94a3b8' : hashColor(id)]);
    } else {
        items = Object.entries(KIND_COLOR).filter(([k]) => k !== 'subnet').map(([k, c]) => [kindLabelOf({ kind: k }), c]);
    }
    els.legend.innerHTML = items.map(([label, color]) => `
        <span class="netmap-legend-item"><span class="netmap-legend-dot" style="background:${escape(color)}"></span>${escape(label)}</span>
    `).join('');
};

/* ---------- отрисовка ---------- */

const SVG_NS = 'http://www.w3.org/2000/svg';
const svgEl = (name, attrs = {}) => {
    const el = document.createElementNS(SVG_NS, name);
    Object.entries(attrs).forEach(([key, value]) => {
        if (value == null || value === '') return;
        el.setAttribute(key, value);
    });
    return el;
};

const quadAt = (t, x0, y0, cx, cy, x1, y1) => {
    const u = 1 - t;
    return {
        x: u * u * x0 + 2 * u * t * cx + t * t * x1,
        y: u * u * y0 + 2 * u * t * cy + t * t * y1,
    };
};

const packets = [];
let pktRaf = 0;

const placePacket = (pkt, now) => {
    let t = ((now + pkt.shift) / pkt.dur) % 1;
    if (t < 0) t += 1;
    if (pkt.reverse) t = 1 - t;
    const pt = quadAt(t, pkt.x0, pkt.y0, pkt.cx, pkt.cy, pkt.x1, pkt.y1);
    pkt.el.setAttribute('cx', String(pt.x));
    pkt.el.setAttribute('cy', String(pt.y));
};

const tickPackets = (now) => {
    if (!state.paused) {
        packets.forEach((pkt) => placePacket(pkt, now));
    }
    pktRaf = requestAnimationFrame(tickPackets);
};

const ensurePacketLoop = () => {
    if (!pktRaf) pktRaf = requestAnimationFrame(tickPackets);
};

const addMovingPacket = (svg, curve, { durMs, shiftMs, reverse, cls }) => {
    const start = quadAt(reverse ? 1 : 0, curve.x0, curve.y0, curve.cx, curve.cy, curve.x1, curve.y1);
    const circle = svgEl('circle', {
        r: reverse ? '3' : '3.4',
        class: `netmap-pkt ${cls || ''} ${reverse ? 'netmap-pkt-rev' : ''}`.trim(),
        cx: String(start.x),
        cy: String(start.y),
    });
    svg.appendChild(circle);
    packets.push({
        el: circle,
        ...curve,
        dur: durMs,
        shift: shiftMs,
        reverse: !!reverse,
    });
};

const unclashLayer = (items, minGap, minX, maxX) => {
    if (!items.length) return items;
    items.sort((a, b) => a.x - b.x);
    for (let i = 1; i < items.length; i += 1) {
        if (items[i].x - items[i - 1].x < minGap) {
            items[i].x = items[i - 1].x + minGap;
        }
    }
    if (items[items.length - 1].x > maxX) {
        const overflow = items[items.length - 1].x - maxX;
        items.forEach((it) => { it.x -= overflow; });
    }
    if (items[0].x < minX) {
        const shift = minX - items[0].x;
        items.forEach((it) => { it.x += shift; });
    }
    if (items.length > 1 && items[items.length - 1].x > maxX) {
        const span = items[items.length - 1].x - items[0].x;
        const room = Math.max(maxX - minX, 1);
        if (span > 0) {
            const origin = items[0].x;
            items.forEach((it) => {
                it.x = minX + ((it.x - origin) / span) * room;
            });
        }
    }
    return items;
};

const loadPositions = () => {
    if (isPreview()) return {};
    let local = {};
    try {
        local = JSON.parse(localStorage.getItem(POS_KEY) || '{}') || {};
    } catch (e) {
        local = {};
    }
    return { ...(state.serverLayout || {}), ...local };
};

const savePositions = (positions) => {
    if (isPreview()) return;
    try {
        localStorage.setItem(POS_KEY, JSON.stringify(positions));
    } catch (e) {
        // ignore
    }
    scheduleLayoutSave(positions);
};

let layoutSaveTimer = 0;
const scheduleLayoutSave = (positions) => {
    if (isPreview()) return;
    clearTimeout(layoutSaveTimer);
    layoutSaveTimer = setTimeout(() => {
        apiJson(`${API_BASE}/topology.php?action=layout`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ positions }),
        }).catch(() => {});
    }, 700);
};

const hierarchyLayout = (nodes, links, width, height) => {
    const saved = loadPositions();
    const children = {};
    const parentOf = {};
    (links || []).forEach((link) => {
        const from = String(link.from);
        const to = String(link.to);
        (children[from] ||= []).push(to);
        if (!parentOf[to]) parentOf[to] = from;
    });

    const layers = [];
    const visited = new Set();
    const walk = (id, depth) => {
        if (visited.has(id)) return;
        visited.add(id);
        (layers[depth] ||= []).push(id);
        (children[id] || []).forEach((cid) => walk(cid, depth + 1));
    };
    walk('wan', 0);
    nodes.forEach((node) => {
        const id = String(node.id);
        if (!visited.has(id)) walk(id, Math.max(layers.length, 1));
    });

    const padX = 118;
    const padY = 118;
    const minGap = 168;
    const usableH = Math.max(height - padY * 2, 200);
    const maxDepth = Math.max(layers.length - 1, 1);
    const xs = {};

    layers.forEach((layer, depth) => {
        const y = padY + (depth / maxDepth) * usableH;
        const groups = new Map();
        layer.forEach((id) => {
            const parent = parentOf[id] || `__root_${depth}`;
            if (!groups.has(parent)) groups.set(parent, []);
            groups.get(parent).push(id);
        });
        const items = [];
        groups.forEach((siblings, parent) => {
            const parentX = xs[parent] != null ? xs[parent] : width / 2;
            const spread = Math.max(siblings.length - 1, 0) * minGap;
            siblings.forEach((id, si) => {
                items.push({
                    id,
                    x: siblings.length === 1 ? parentX : parentX - spread / 2 + si * minGap,
                });
            });
        });
        unclashLayer(items, minGap, padX, width - padX).forEach((it) => {
            xs[it.id] = it.x;
            const node = nodes.find((n) => String(n.id) === it.id);
            if (node) {
                node._lx = it.x;
                node._ly = y;
            }
        });
    });

    return nodes.map((node) => {
        const custom = saved[node.id];
        if (custom && Number.isFinite(custom.x) && Number.isFinite(custom.y)) {
            return { ...node, x: custom.x, y: custom.y };
        }
        return { ...node, x: node._lx ?? width / 2, y: node._ly ?? height / 2 };
    });
};

const stageSize = () => {
    const rect = els.stage?.getBoundingClientRect() || { width: 0, height: 0 };
    return {
        width: rect.width > 40 ? rect.width : 900,
        height: rect.height > 40 ? rect.height : 560,
    };
};

const drawGroups = (svg, groups) => {
    groups.forEach((grp) => {
        const collapsed = state.collapsedGroups.has(grp.key);
        const g = svgEl('g', {
            class: `netmap-group${collapsed ? ' collapsed' : ''}`,
            'data-group-key': grp.key,
        });
        const b = grp.bounds;
        g.appendChild(svgEl('rect', {
            x: String(b.minX),
            y: String(b.minY),
            width: String(Math.max(b.maxX - b.minX, 80)),
            height: String(Math.max(b.maxY - b.minY, 60)),
            rx: '16',
        }));
        const text = svgEl('text', { x: String(b.minX + 14), y: String(b.minY + 21) });
        text.textContent = `${collapsed ? '▸' : '▾'} ${grp.label} · ${grp.members.length}`;
        g.appendChild(text);
        svg.appendChild(g);
    });
};

const shouldShowLabel = (link, a, b) => {
    if (!link.label) return false;
    if (state.prefs.showLabels) return true;
    if (state.selectedLinkKey && linkKeyOf(link) === state.selectedLinkKey) return true;
    if (state.selectedId && (String(a.id) === String(state.selectedId) || String(b.id) === String(state.selectedId))) return true;
    if (state.routePath && state.routePath.links.has(linkKeyOf(link))) return true;
    if ((link.kind || '') === 'wan') return true;
    return false;
};

const drawLinks = () => {
    if (!els.links) return;
    const { width, height } = stageSize();
    els.links.setAttribute('viewBox', `0 0 ${Math.round(width)} ${Math.round(height)}`);
    els.links.setAttribute('preserveAspectRatio', 'none');
    els.links.setAttribute('overflow', 'visible');
    packets.length = 0;
    while (els.links.firstChild) els.links.removeChild(els.links.firstChild);

    const defs = svgEl('defs');
    const grad = svgEl('linearGradient', { id: 'netmapBlue', x1: '0%', y1: '0%', x2: '0%', y2: '100%' });
    grad.appendChild(svgEl('stop', { offset: '0%', 'stop-color': '#60a5fa' }));
    grad.appendChild(svgEl('stop', { offset: '100%', 'stop-color': '#22c55e' }));
    defs.appendChild(grad);
    els.links.appendChild(defs);

    const groups = buildGroups();
    drawGroups(els.links, groups);

    const visible = new Set(visibleNodes().map((n) => String(n.id)));
    const index = byId();
    const selected = state.selectedId;

    state.links.forEach((link, i) => {
        const fromId = String(link.from);
        const toId = String(link.to);
        if (!visible.has(fromId) || !visible.has(toId)) return;
        const a = index.get(fromId);
        const b = index.get(toId);
        if (!a || !b || a.x == null || b.x == null) return;
        const online = nodeLinkOnline(a) && nodeLinkOnline(b);
        const busy = linkIsBusy(link, a, b);
        const key = linkKeyOf(link);
        const isSelected = state.selectedLinkKey === key;
        const isActive = isSelected || (selected && (String(selected) === fromId || String(selected) === toId));
        const inRoute = state.routePath && state.routePath.links.has(key);
        const util = Number(link.utilization);
        let loadCls = '';
        if (online && Number(link.traffic) > 0) {
            if (Number.isFinite(util) && link.utilization != null) {
                loadCls = util >= 80 ? 'load-high' : util >= 40 ? 'load-mid' : 'load-low';
            } else {
                loadCls = Number(link.traffic) > 1048576 ? 'load-high' : Number(link.traffic) > 131072 ? 'load-mid' : 'load-low';
            }
        }
        const cls = [
            'netmap-link',
            link.kind || 'lan',
            online ? '' : 'offline',
            busy ? 'busy' : '',
            isActive ? 'active' : '',
            loadCls,
            inRoute ? 'route' : '',
            state.selectedLinkKey && !isSelected && !inRoute ? 'dimmed' : '',
        ].filter(Boolean).join(' ');
        const mx = (a.x + b.x) / 2;
        const my = (a.y + b.y) / 2;
        const cx = mx;
        const cy = Math.min(a.y, b.y) + Math.abs(a.y - b.y) * 0.35;
        const pathId = `nl-${i}`;
        const d = `M ${a.x} ${a.y} Q ${cx} ${cy} ${b.x} ${b.y}`;

        els.links.appendChild(svgEl('path', {
            id: pathId,
            class: cls,
            d,
            fill: 'none',
            'data-link-idx': String(i),
        }));
        const hit = svgEl('path', {
            class: 'netmap-link-hit',
            d,
            fill: 'none',
            'data-link-idx': String(i),
        });
        const title = svgEl('title');
        title.textContent = `${a.name} ↔ ${b.name}\n${link.label || ''}\nИсточник: ${SOURCE_LABEL[link.source] || link.source || link.kind || '—'}\nТрафик: ${Number(link.traffic) ? formatRate(link.traffic) : '—'}${link.speed_mbps ? `\nСкорость: ${link.speed_mbps} Мбит/с` : ''}`;
        hit.appendChild(title);
        els.links.appendChild(hit);
        els.links.appendChild(svgEl('circle', {
            class: `netmap-dot ${online ? '' : 'off'}`,
            cx: String(a.x),
            cy: String(a.y),
            r: '3.5',
        }));
        els.links.appendChild(svgEl('circle', {
            class: `netmap-dot ${online ? '' : 'off'}`,
            cx: String(b.x),
            cy: String(b.y),
            r: '3.5',
        }));
        if (link.label) {
            const persistent = shouldShowLabel(link, a, b);
            const text = svgEl('text', {
                class: `netmap-llabel${persistent ? '' : ' is-hidden'}`,
                x: String(mx),
                y: String(my - 8),
                'data-label-idx': String(i),
                'data-persistent': persistent ? '1' : '0',
            });
            text.textContent = String(link.label);
            els.links.appendChild(text);
        }
        if (!busy) return;
        const wan = (link.kind || '') === 'wan';
        const traffic = (Number(a.network_in) || 0) + (Number(a.network_out) || 0)
            + (Number(b.network_in) || 0) + (Number(b.network_out) || 0);
        const hot = traffic > 512 * 1024;
        const curve = { x0: a.x, y0: a.y, cx, cy, x1: b.x, y1: b.y };
        const durMs = wan ? (hot ? 1050 : 1350) : (hot ? 1350 : 1800);
        const pktCls = wan ? 'wan' : '';
        addMovingPacket(els.links, curve, { durMs, shiftMs: 0, reverse: false, cls: pktCls });
        addMovingPacket(els.links, curve, { durMs, shiftMs: hot ? 350 : 550, reverse: false, cls: pktCls });
        addMovingPacket(els.links, curve, { durMs: wan ? 1550 : 2050, shiftMs: 250, reverse: true, cls: pktCls });
        if (hot) {
            addMovingPacket(els.links, curve, { durMs: 1150, shiftMs: 700, reverse: true, cls: pktCls });
        }
    });
    ensurePacketLoop();
};

const nodeBadgesHtml = (node) => {
    const badges = [];
    if (node.kind === 'vpn') badges.push(`<span class="netmap-node-badge">${escape(vpnLabelOf(node.vpn_type))}</span>`);
    if (node.is_igd) badges.push('<span class="netmap-node-badge">IGD</span>');
    if (Number(node.mapping_count) > 0) badges.push(`<span class="netmap-node-badge">NAT ${Number(node.mapping_count)}</span>`);
    if (Array.isArray(node.wlan) && node.wlan.length) {
        badges.push(`<span class="netmap-node-badge">${escape(node.wlan[0].ssid || 'Wi‑Fi')}</span>`);
    }
    if (Array.isArray(node.wlan_clients) && node.wlan_clients.length) {
        badges.push(`<span class="netmap-node-badge">Wi‑Fi ${node.wlan_clients.length}</span>`);
    }
    if (Array.isArray(node.dhcp_hosts) && node.dhcp_hosts.length) {
        badges.push(`<span class="netmap-node-badge">DHCP ${node.dhcp_hosts.length}</span>`);
    }
    if (!badges.length) return '';
    return `<div class="netmap-node-badges">${badges.slice(0, 3).join('')}</div>`;
};

const renderNodes = () => {
    if (!els.nodes) return;
    const nodes = visibleNodes();
    const routeNodes = state.routePath ? state.routePath.nodes : null;
    els.nodes.innerHTML = nodes.map((node) => {
        const vendor = vendorOf(node);
        const selected = String(node.id) === String(state.selectedId) ? 'selected' : '';
        const isNeighbor = node.kind === 'client' && node.status !== 'online';
        const offline = (nodeIsOnline(node) || isNeighbor) ? '' : 'offline';
        const level = nodeAlertLevel(node);
        const alertCount = alertsOfNode(node).length;
        const isNew = state.newIds.has(String(node.id)) && Date.now() < state.newUntil;
        const routeCls = routeNodes && routeNodes.has(String(node.id))
            ? (String(node.id) === String(state.routePath.from) || String(node.id) === String(state.routePath.to) ? ' route-end' : ' route-node')
            : '';
        const classes = [
            'netmap-node', selected, offline, `kind-${node.kind || 'server'}`, `vendor-${vendor}`,
            isNeighbor ? 'is-neighbor' : '',
            level ? 'has-alert' : '', level === 'warn' ? 'alert-warn' : '', level === 'crit' ? 'alert-crit' : '',
            isNew ? 'is-new' : '', routeCls.trim(),
        ].filter(Boolean).join(' ');
        return `
            <div class="${classes}" data-id="${escape(node.id)}" style="left:${node.x}px;top:${node.y}px" title="${escape(node.name + (node.detail ? ' — ' + node.detail : ''))}">
                <div class="icon" style="color:${nodeColor(node)}">
                    <i data-lucide="${iconFor(node)}"></i>
                    ${alertCount ? `<span class="netmap-alert-dot">${alertCount > 9 ? '9+' : alertCount}</span>` : ''}
                </div>
                <div class="name">${escape(node.name)}</div>
                <div class="meta">${escape(node.host || node.subnet || '')}</div>
                ${nodeBadgesHtml(node)}
            </div>
        `;
    }).join('');
    if (typeof lucide !== 'undefined') lucide.createIcons();
};

const renderChanges = () => {
    if (!els.changesBlock || !els.changes) return;
    if (!state.changes.length) {
        els.changesBlock.classList.add('hidden');
        els.changes.innerHTML = '';
        return;
    }
    els.changesBlock.classList.remove('hidden');
    els.changes.innerHTML = state.changes.slice(0, 30).map((ch) => `
        <div class="netmap-change-row">
            <span class="tag ${escape(ch.type)}">${ch.type === 'add' ? '+' : ch.type === 'del' ? '−' : '!'}</span>
            <span>${escape(ch.text)}</span>
        </div>
    `).join('');
};

const minimizeVisibleSet = () => {
    const map = new Map();
    visibleNodes().forEach((n) => map.set(String(n.id), n));
    return map;
};

const updateChanges = (prevNodes, prevLinks) => {
    const changes = [];
    const curNodes = new Map(state.nodes.map((n) => [String(n.id), n]));
    const oldNodes = new Map((prevNodes || []).map((n) => [String(n.id), n]));
    curNodes.forEach((n, id) => {
        const old = oldNodes.get(id);
        if (!old) {
            changes.push({ type: 'add', text: `Появился узел «${n.name}»` });
        } else if ((old.status === 'online') !== (n.status === 'online')) {
            changes.push({ type: 'alert', text: `Узел «${n.name}» ${n.status === 'online' ? 'вернулся в сеть' : 'пропал из сети'}` });
        }
    });
    oldNodes.forEach((n, id) => {
        if (!curNodes.has(id)) changes.push({ type: 'del', text: `Исчез узел «${n.name}»` });
    });
    const curLinks = new Map(state.links.map((l) => [linkKeyOf(l), l]));
    const oldLinks = new Map((prevLinks || []).map((l) => [linkKeyOf(l), l]));
    const nameOf = (id) => curNodes.get(String(id))?.name || oldNodes.get(String(id))?.name || String(id);
    curLinks.forEach((l, k) => {
        if (!oldLinks.has(k)) changes.push({ type: 'add', text: `Новая связь ${nameOf(l.from)} ↔ ${nameOf(l.to)}` });
    });
    oldLinks.forEach((l, k) => {
        if (!curLinks.has(k)) changes.push({ type: 'del', text: `Связь пропала ${nameOf(l.from)} ↔ ${nameOf(l.to)}` });
    });
    state.changes = changes;
    state.newIds = new Set(changes.filter((c) => c.type === 'add' && c.text.startsWith('Появился')).map((c) => {
        const name = c.text.match(/«(.*)»/)?.[1];
        const node = state.nodes.find((n) => n.name === name);
        return node ? String(node.id) : '';
    }).filter(Boolean));
    state.newUntil = Date.now() + 9000;
    if (state.newIds.size) {
        setTimeout(() => {
            state.newIds.clear();
            renderNodes();
            updateMinimap();
        }, 9200);
    }
    renderChanges();
};

/* ---------- мини-карта, зум, панорама ---------- */

const applyPan = () => {
    const t = `translate(${state.panX}px, ${state.panY}px) scale(${state.zoom})`;
    if (els.nodes) els.nodes.style.transform = t;
    if (els.links) els.links.style.transform = t;
    updateMinimapView();
};

const setZoom = (next, clientX, clientY) => {
    const rect = els.stage?.getBoundingClientRect() || { width: 900, height: 560, left: 0, top: 0 };
    const px = clientX != null ? clientX - rect.left : rect.width / 2;
    const py = clientY != null ? clientY - rect.top : rect.height / 2;
    const clamped = Math.max(0.35, Math.min(3.5, next));
    const wx = (px - state.panX) / state.zoom;
    const wy = (py - state.panY) / state.zoom;
    state.zoom = clamped;
    state.panX = px - wx * clamped;
    state.panY = py - wy * clamped;
    applyPan();
};

const minimapMetrics = () => {
    if (!els.minimap) return null;
    const nodes = visibleNodes();
    const xs = nodes.map((n) => n.x).filter(Number.isFinite);
    const ys = nodes.map((n) => n.y).filter(Number.isFinite);
    if (!xs.length || !ys.length) return null;
    const pad = 90;
    const minX = Math.min(...xs) - pad;
    const maxX = Math.max(...xs) + pad;
    const minY = Math.min(...ys) - pad;
    const maxY = Math.max(...ys) + pad;
    const w = els.minimap.clientWidth || 190;
    const h = els.minimap.clientHeight || 120;
    return { minX, maxX, minY, maxY, spanX: Math.max(maxX - minX, 1), spanY: Math.max(maxY - minY, 1), w, h };
};

const updateMinimapView = () => {
    if (!els.minimapView) return;
    const b = state.miniBounds;
    if (!b) {
        els.minimapView.style.display = 'none';
        return;
    }
    const rect = els.stage?.getBoundingClientRect() || { width: 900, height: 560 };
    const vx = -state.panX / state.zoom;
    const vy = -state.panY / state.zoom;
    const vw = rect.width / state.zoom;
    const vh = rect.height / state.zoom;
    const left = ((vx - b.minX) / b.spanX) * b.w;
    const top = ((vy - b.minY) / b.spanY) * b.h;
    const width = (vw / b.spanX) * b.w;
    const height = (vh / b.spanY) * b.h;
    els.minimapView.style.display = '';
    els.minimapView.style.left = `${Math.max(0, Math.min(b.w, left))}px`;
    els.minimapView.style.top = `${Math.max(0, Math.min(b.h, top))}px`;
    els.minimapView.style.width = `${Math.max(6, Math.min(b.w, width))}px`;
    els.minimapView.style.height = `${Math.max(6, Math.min(b.h, height))}px`;
};

const updateMinimap = () => {
    if (!els.minimap) return;
    els.minimap.querySelectorAll('.netmap-minimap-dot').forEach((d) => d.remove());
    const b = minimapMetrics();
    state.miniBounds = b;
    if (!b) {
        updateMinimapView();
        return;
    }
    visibleNodes().forEach((node) => {
        const dot = document.createElement('div');
        dot.className = `netmap-minimap-dot${String(node.id) === String(state.selectedId) ? ' selected' : ''}`;
        dot.style.left = `${((node.x - b.minX) / b.spanX) * b.w}px`;
        dot.style.top = `${((node.y - b.minY) / b.spanY) * b.h}px`;
        dot.style.background = nodeColor(node);
        els.minimap.insertBefore(dot, els.minimapView);
    });
    updateMinimapView();
};

const render = ({ geometry = true, panel = true } = {}) => {
    if (!state.booted || state.loading) {
        els.empty?.classList.add('hidden');
        return;
    }
    const nodes = visibleNodes();
    const real = nodes.filter((n) => n.id !== 'wan' && n.kind !== 'subnet');
    if (!real.length) {
        packets.length = 0;
        els.empty?.classList.remove('hidden');
        const title = els.empty?.querySelector('h3');
        const text = els.empty?.querySelector('p');
        if (title) title.textContent = state.nodes.length ? 'Ничего не найдено' : 'Нет узлов';
        if (text) text.textContent = state.nodes.length ? 'Измените фильтры или группировку' : 'Добавьте ноды, чтобы построить карту сети';
        if (els.links) while (els.links.firstChild) els.links.removeChild(els.links.firstChild);
        if (els.nodes) els.nodes.innerHTML = '';
        updateMinimap();
        if (panel) renderInspector(state.nodes.find((n) => String(n.id) === String(state.selectedId)));
        return;
    }
    els.empty?.classList.add('hidden');
    if (geometry) {
        drawLinks();
        renderNodes();
        renderLegend();
        syncPacketPause();
        updateMinimap();
    }
    applyPan();
    if (panel) {
        renderInspector(state.nodes.find((n) => String(n.id) === String(state.selectedId)));
    }
};

const syncPacketPause = () => {
    els.links?.classList.toggle('is-paused', !!state.paused);
};

/* ---------- загрузка, SSE, история изменений ---------- */

const fetchTopology = async () => {
    if (isPreview()) {
        return JSON.parse(JSON.stringify(window.NETMAP_TOPOLOGY));
    }
    const suffix = (state.prefs.showClients || state.prefs.showArp) ? '?clients=1' : '';
    const res = await fetch(`${API_BASE}/topology.php${suffix}`, { credentials: 'include' });
    if (!res.ok) throw new Error(`API ${res.status}`);
    return res.json();
};

const layoutFresh = (payload) => {
    const { width, height } = stageSize();
    if (els.links) {
        els.links.setAttribute('viewBox', `0 0 ${Math.round(width)} ${Math.round(height)}`);
        els.links.setAttribute('preserveAspectRatio', 'none');
    }
    const nodes = payload.nodes || payload;
    const links = payload.links || state.links;
    state.links = links;
    state.nodes = hierarchyLayout(nodes, links, width, height);
};

const stripLayout = (nodes) => nodes.map(({ x, y, _lx, _ly, ...rest }) => rest);

const relayout = () => {
    if (!els.stage || !state.nodes.length) return;
    layoutFresh({ nodes: stripLayout(state.nodes), links: state.links });
    render();
};

const setLoading = (on, message = 'Загрузка карты узлов…') => {
    state.loading = !!on;
    els.stage?.classList.toggle('is-loading', on);
    if (els.loading) {
        const label = els.loading.querySelector('p');
        if (label && message) label.textContent = message;
        els.loading.classList.toggle('hidden', !on);
        els.loading.setAttribute('aria-busy', on ? 'true' : 'false');
    }
    if (on) els.empty?.classList.add('hidden');
    if (els.refresh) {
        els.refresh.classList.toggle('is-loading', on);
        els.refresh.disabled = !!on;
    }
    if (els.stats && on && !state.booted) {
        els.stats.innerHTML = '<span class="muted">Загрузка…</span>';
    }
};

const resetEmptyCopy = () => {
    const title = els.empty?.querySelector('h3');
    const text = els.empty?.querySelector('p');
    if (title) title.textContent = 'Нет узлов';
    if (text) text.textContent = 'Добавьте ноды, чтобы построить карту сети';
};

const load = async (silent = false) => {
    if (!els.stage) return;
    if (state.loading && silent) return;
    setLoading(true, silent && state.booted ? 'Обновление карты…' : 'Загрузка карты узлов…');
    if (silent && state.booted && els.loading) {
        els.loading.classList.add('hidden');
    }
    try {
        const payload = await fetchTopology();
        const prevNodes = state.prevNodes;
        const prevLinks = state.prevLinks;
        const wasBooted = state.booted;
        state.serverLayout = payload.layout && typeof payload.layout === 'object' ? payload.layout : state.serverLayout || {};
        layoutFresh(payload);
        collectAlerts(state.nodes);
        if (payload.clients) state.clientsLoaded = true;
        if (wasBooted) updateChanges(prevNodes, prevLinks);
        state.prevNodes = state.nodes.map((n) => ({ ...n }));
        state.prevLinks = state.links.map((l) => ({ ...l }));
        if (state.selectedId && !state.nodes.some((n) => String(n.id) === String(state.selectedId))) {
            state.selectedId = null;
            state.selectedLinkKey = null;
        }
        if (state.selectedLinkKey && !state.links.some((l) => linkKeyOf(l) === state.selectedLinkKey)) {
            state.selectedLinkKey = null;
        }
        if (!state.selectedId) {
            const first = state.nodes.find((n) => n.kind === 'core' || n.kind === 'router') || state.nodes.find((n) => n.id !== 'wan');
            state.selectedId = first ? first.id : 'wan';
        }
        state.booted = true;
        state.loading = false;
        resetEmptyCopy();
        populateVendorFilter();
        render();
        if (silent && state.booted) setLoading(false);
    } catch (error) {
        console.error('Карта сети:', error);
        if (els.stats && !state.booted) {
            els.stats.innerHTML = '<span class="muted">Ошибка загрузки</span>';
        }
        if (window.showToast) window.showToast('Не удалось загрузить топологию', 'error');
        if (!state.booted) {
            state.booted = true;
            state.loading = false;
            els.empty?.classList.remove('hidden');
            const title = els.empty?.querySelector('h3');
            const text = els.empty?.querySelector('p');
            if (title) title.textContent = 'Не удалось загрузить';
            if (text) text.textContent = 'Проверьте API topology.php и обновите карту';
        }
    } finally {
        state.loading = false;
        els.stage?.classList.remove('is-loading');
        if (els.loading) {
            els.loading.classList.add('hidden');
            els.loading.setAttribute('aria-busy', 'false');
        }
        if (els.refresh) {
            els.refresh.classList.remove('is-loading');
            els.refresh.disabled = false;
        }
    }
};

const initLive = () => {
    if (isPreview() || !els.stage) return;
    if (typeof EventSource === 'undefined') {
        state.fallbackTimer = setInterval(() => { if (!document.hidden) load(true); }, 15000);
        return;
    }
    const base = String(API_BASE || '/api').replace(/\/api\/?$/, '');
    const url = `${base}/topology_stream.php`;
    try {
        const es = new EventSource(url, { withCredentials: true });
        state.live = es;
        es.addEventListener('topology', () => {
            if (!document.hidden) load(true);
        });
        es.onopen = () => {
            if (state.fallbackTimer) {
                clearInterval(state.fallbackTimer);
                state.fallbackTimer = null;
            }
        };
        es.onerror = () => {
            if (!state.fallbackTimer) {
                state.fallbackTimer = setInterval(() => { if (!document.hidden) load(true); }, 15000);
            }
        };
    } catch (e) {
        state.fallbackTimer = setInterval(() => { if (!document.hidden) load(true); }, 15000);
    }
};

/* ---------- маршрут ---------- */

const computeRoute = (fromId, toId) => {
    if (!fromId || !toId || String(fromId) === String(toId)) return false;
    const adj = new Map();
    state.links.forEach((l) => {
        const a = String(l.from);
        const b = String(l.to);
        if (!adj.has(a)) adj.set(a, []);
        if (!adj.has(b)) adj.set(b, []);
        adj.get(a).push({ peer: b, key: linkKeyOf(l) });
        adj.get(b).push({ peer: a, key: linkKeyOf(l) });
    });
    const queue = [String(fromId)];
    const parent = new Map([[String(fromId), null]]);
    const parentLink = new Map();
    while (queue.length) {
        const cur = queue.shift();
        if (cur === String(toId)) break;
        (adj.get(cur) || []).forEach(({ peer, key }) => {
            if (parent.has(peer)) return;
            parent.set(peer, cur);
            parentLink.set(peer, key);
            queue.push(peer);
        });
    }
    if (!parent.has(String(toId))) return false;
    const nodes = new Set();
    const links = new Set();
    let cur = String(toId);
    nodes.add(cur);
    while (parent.get(cur) != null) {
        links.add(parentLink.get(cur));
        cur = parent.get(cur);
        nodes.add(cur);
    }
    state.routePath = { from: String(fromId), to: String(toId), nodes, links };
    state.routeFrom = null;
    state.selectedLinkKey = null;
    if (els.routeHint) els.routeHint.classList.add('hidden');
    return true;
};

const startRoute = (fromId) => {
    state.routeFrom = String(fromId);
    state.routePath = null;
    state.selectedLinkKey = null;
    if (els.routeHint) els.routeHint.classList.remove('hidden');
    render();
};

const clearRoute = () => {
    state.routeFrom = null;
    state.routePath = null;
    if (els.routeHint) els.routeHint.classList.add('hidden');
    render();
};

const selectNode = (id) => {
    state.selectedId = id;
    state.selectedLinkKey = null;
    if (els.linkBlock) els.linkBlock.classList.add('hidden');
    render();
};

/* ---------- экспорт / снимки ---------- */

const downloadBlob = (blob, filename) => {
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
};

const stamp = () => {
    const d = new Date();
    const p = (n) => String(n).padStart(2, '0');
    return `${d.getFullYear()}${p(d.getMonth() + 1)}${p(d.getDate())}-${p(d.getHours())}${p(d.getMinutes())}`;
};

const buildExport = () => {
    const nodes = visibleNodes();
    const visible = new Set(nodes.map((n) => String(n.id)));
    const links = state.links.filter((l) => visible.has(String(l.from)) && visible.has(String(l.to)));
    const index = byId();
    const xs = nodes.map((n) => n.x).filter(Number.isFinite);
    const ys = nodes.map((n) => n.y).filter(Number.isFinite);
    const pad = 110;
    const minX = (xs.length ? Math.min(...xs) : 0) - pad;
    const minY = (ys.length ? Math.min(...ys) : 0) - pad;
    const maxX = (xs.length ? Math.max(...xs) : 900) + pad;
    const maxY = (ys.length ? Math.max(...ys) : 560) + pad;
    const width = Math.max(maxX - minX, 600);
    const height = Math.max(maxY - minY, 400);
    const parts = [];
    parts.push(`<svg xmlns="http://www.w3.org/2000/svg" width="${width}" height="${height}" viewBox="${minX} ${minY} ${width} ${height}">`);
    parts.push(`<rect x="${minX}" y="${minY}" width="${width}" height="${height}" fill="#0b0e14"/>`);
    links.forEach((l) => {
        const a = index.get(String(l.from));
        const b = index.get(String(l.to));
        if (!a || !b) return;
        const online = nodeIsOnline(a) && nodeIsOnline(b);
        const color = !online ? '#4b5563' : ((l.kind || '') === 'wan' ? '#60a5fa' : '#38bdf8');
        parts.push(`<line x1="${a.x}" y1="${a.y}" x2="${b.x}" y2="${b.y}" stroke="${color}" stroke-width="2.4" stroke-linecap="round"${online ? '' : ' stroke-dasharray="7 6"'} opacity="${online ? 0.9 : 0.6}"/>`);
        if (l.label) {
            const mx = (a.x + b.x) / 2;
            const my = (a.y + b.y) / 2;
            parts.push(`<text x="${mx}" y="${my - 8}" fill="#cbd5e1" font-family="Inter, sans-serif" font-size="10" text-anchor="middle">${escape(l.label)}</text>`);
        }
    });
    nodes.forEach((n) => {
        if (n.id === 'wan' || n.kind === 'subnet') return;
        const color = nodeColor(n);
        parts.push(`<circle cx="${n.x}" cy="${n.y}" r="20" fill="#181b24" stroke="${color}" stroke-width="3"/>`);
        parts.push(`<circle cx="${n.x + 14}" cy="${n.y - 14}" r="4" fill="${nodeIsOnline(n) ? '#4ade80' : '#f87171'}"/>`);
        parts.push(`<text x="${n.x}" y="${n.y + 36}" fill="#f4f5f7" font-family="Inter, sans-serif" font-size="12" font-weight="700" text-anchor="middle">${escape(n.name)}</text>`);
        if (n.host) parts.push(`<text x="${n.x}" y="${n.y + 50}" fill="#9aa3b2" font-family="Inter, sans-serif" font-size="10" text-anchor="middle">${escape(n.host)}</text>`);
    });
    parts.push('</svg>');
    return { svg: parts.join(''), width, height };
};

const exportSvg = () => {
    const { svg } = buildExport();
    downloadBlob(new Blob([svg], { type: 'image/svg+xml;charset=utf-8' }), `hostmonitor-map-${stamp()}.svg`);
};

const exportJson = () => {
    const data = {
        exported_at: new Date().toISOString(),
        nodes: state.nodes.map((n) => ({ ...n })),
        links: state.links.map((l) => ({ ...l })),
    };
    downloadBlob(new Blob([JSON.stringify(data, null, 2)], { type: 'application/json;charset=utf-8' }), `hostmonitor-map-${stamp()}.json`);
};

const exportPng = () => {
    const { svg, width, height } = buildExport();
    const blob = new Blob([svg], { type: 'image/svg+xml;charset=utf-8' });
    const url = URL.createObjectURL(blob);
    const img = new Image();
    img.onload = () => {
        try {
            const canvas = document.createElement('canvas');
            const scale = Math.min(2, 4000 / Math.max(width, height));
            canvas.width = Math.round(width * scale);
            canvas.height = Math.round(height * scale);
            const ctx = canvas.getContext('2d');
            ctx.fillStyle = '#0b0e14';
            ctx.fillRect(0, 0, canvas.width, canvas.height);
            ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
            canvas.toBlob((png) => {
                if (png) downloadBlob(png, `hostmonitor-map-${stamp()}.png`);
            }, 'image/png');
        } catch (e) {
            if (window.showToast) window.showToast('Не удалось экспортировать PNG', 'error');
        }
        URL.revokeObjectURL(url);
    };
    img.onerror = () => {
        URL.revokeObjectURL(url);
        if (window.showToast) window.showToast('Не удалось экспортировать PNG', 'error');
    };
    img.src = url;
};

const snapshotSummary = () => ({
    id: `snap-${Date.now()}`,
    ts: Date.now(),
    nodes: state.nodes.map((n) => ({ id: String(n.id), name: n.name, kind: n.kind, status: n.status })),
    links: state.links.map((l) => ({ key: linkKeyOf(l), label: l.label || '' })),
});

const loadSnapshots = () => {
    try {
        state.snapshots = JSON.parse(localStorage.getItem(SNAP_KEY) || '[]') || [];
    } catch (e) {
        state.snapshots = [];
    }
};

const saveSnapshots = () => {
    try {
        localStorage.setItem(SNAP_KEY, JSON.stringify(state.snapshots.slice(0, 10)));
    } catch (e) {
        // ignore
    }
};

const takeSnapshot = () => {
    loadSnapshots();
    state.snapshots.unshift(snapshotSummary());
    state.snapshots = state.snapshots.slice(0, 10);
    saveSnapshots();
    if (window.showToast) window.showToast('Снимок топологии сохранён', 'success');
    renderSnapshots();
};

const compareSnapshot = (snap) => {
    const curNodes = new Map(state.nodes.map((n) => [String(n.id), n]));
    const snapNodes = new Map((snap.nodes || []).map((n) => [String(n.id), n]));
    const changes = [];
    curNodes.forEach((n, id) => {
        if (!snapNodes.has(id)) changes.push({ type: 'add', text: `Появился узел «${n.name}»` });
    });
    snapNodes.forEach((n, id) => {
        if (!curNodes.has(id)) changes.push({ type: 'del', text: `Исчез узел «${n.name || id}»` });
    });
    const curLinks = new Set(state.links.map(linkKeyOf));
    const snapLinks = new Set((snap.links || []).map((l) => l.key));
    curLinks.forEach((k) => { if (!snapLinks.has(k)) changes.push({ type: 'add', text: `Новая связь (${k.replace('|', ' ↔ ')})` }); });
    snapLinks.forEach((k) => { if (!curLinks.has(k)) changes.push({ type: 'del', text: `Связь пропала (${k.replace('|', ' ↔ ')})` }); });
    state.changes = changes.length ? changes : [{ type: 'alert', text: 'Отличий от снимка нет' }];
    state.newIds = new Set();
    renderChanges();
    closeSnapshots();
};

const renderSnapshots = () => {
    if (!els.snapshotsList) return;
    if (!state.snapshots.length) {
        els.snapshotsList.innerHTML = '<p class="muted">Снимков пока нет. Нажмите иконку камеры на панели карты.</p>';
        return;
    }
    els.snapshotsList.innerHTML = state.snapshots.map((snap) => `
        <div class="netmap-snapshot-row">
            <div>
                <b>${escape(new Date(snap.ts).toLocaleString('ru-RU'))}</b>
                <small>${snap.nodes.length} узлов · ${snap.links.length} связей</small>
            </div>
            <div style="display:flex; gap:6px;">
                <button type="button" data-snapshot-compare="${escape(snap.id)}">Сравнить</button>
                <button type="button" data-snapshot-delete="${escape(snap.id)}">Удалить</button>
            </div>
        </div>
    `).join('');
};

const openSnapshots = () => {
    loadSnapshots();
    renderSnapshots();
    if (!els.snapshotsModal) return;
    els.snapshotsModal.classList.remove('hidden');
    els.snapshotsModal.classList.add('active');
    if (typeof lucide !== 'undefined') lucide.createIcons();
};

const closeSnapshots = () => {
    if (!els.snapshotsModal) return;
    els.snapshotsModal.classList.remove('active');
    setTimeout(() => els.snapshotsModal.classList.add('hidden'), 180);
};

/* ---------- фильтры, инструменты, события ---------- */

const populateVendorFilter = () => {
    if (!els.filterVendor) return;
    const prev = els.filterVendor.value;
    const list = window.HostMonitorGear ? HostMonitorGear.listVendors(state.nodes) : [];
    els.filterVendor.innerHTML = '<option value="">Все вендоры</option>' + list.map(([id, label]) => `<option value="${escape(id)}">${escape(label)}</option>`).join('');
    if (prev && list.some(([id]) => id === prev)) els.filterVendor.value = prev;
};

const syncControls = () => {
    if (els.search) els.search.value = state.filters.q;
    if (els.filterStatus) els.filterStatus.value = state.filters.status;
    if (els.filterType) els.filterType.value = state.filters.type;
    if (els.filterVendor) els.filterVendor.value = state.filters.vendor;
    if (els.colorMode) els.colorMode.value = state.prefs.colorMode;
    if (els.groupMode) els.groupMode.value = state.prefs.groupMode;
    if (els.showClients) els.showClients.checked = !!state.prefs.showClients;
    if (els.showArp) els.showArp.checked = !!state.prefs.showArp;
    if (els.showVpn) els.showVpn.checked = !!state.prefs.showVpn;
    if (els.showLabels) els.showLabels.checked = !!state.prefs.showLabels;
};

const rerenderFromFilters = () => {
    render();
    updateMinimap();
};

const bindToolbar = () => {
    els.toolbarToggle?.addEventListener('click', () => {
        const expanded = !els.toolbar?.classList.contains('is-expanded');
        els.toolbar?.classList.toggle('is-expanded', expanded);
        els.toolbarToggle.classList.toggle('active', expanded);
        els.toolbarToggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
    });
    els.search?.addEventListener('input', () => {
        state.filters.q = els.search.value.trim();
        rerenderFromFilters();
    });
    els.filterStatus?.addEventListener('change', () => {
        state.filters.status = els.filterStatus.value;
        rerenderFromFilters();
    });
    els.filterType?.addEventListener('change', async () => {
        state.filters.type = els.filterType.value;
        if (state.filters.type === 'client' && (!state.prefs.showClients || !state.prefs.showArp)) {
            state.prefs.showClients = true;
            state.prefs.showArp = true;
            savePrefs();
            if (els.showClients) els.showClients.checked = true;
            if (els.showArp) els.showArp.checked = true;
            state.clientsLoaded = false;
            await load();
        }
        rerenderFromFilters();
    });
    els.filterVendor?.addEventListener('change', () => {
        state.filters.vendor = els.filterVendor.value;
        rerenderFromFilters();
    });
    els.colorMode?.addEventListener('change', () => {
        state.prefs.colorMode = els.colorMode.value;
        savePrefs();
        render();
    });
    els.groupMode?.addEventListener('change', () => {
        state.prefs.groupMode = els.groupMode.value;
        state.collapsedGroups.clear();
        savePrefs();
        render();
    });
    els.showLabels?.addEventListener('change', () => {
        state.prefs.showLabels = !!els.showLabels.checked;
        savePrefs();
        render();
    });
    const onClientToggle = async () => {
        state.prefs.showClients = !!els.showClients?.checked;
        state.prefs.showArp = !!els.showArp?.checked;
        savePrefs();
        state.clientsLoaded = false;
        await load();
        render();
    };
    els.showClients?.addEventListener('change', onClientToggle);
    els.showArp?.addEventListener('change', onClientToggle);
    els.showVpn?.addEventListener('change', () => {
        state.prefs.showVpn = !!els.showVpn?.checked;
        savePrefs();
        render();
    });
    els.snapshotBtn?.addEventListener('click', takeSnapshot);
    els.snapshotsOpen?.addEventListener('click', openSnapshots);
    els.snapshotsClose?.addEventListener('click', closeSnapshots);
    els.snapshotsModal?.addEventListener('click', (event) => {
        if (event.target === els.snapshotsModal) closeSnapshots();
        const del = event.target.closest('[data-snapshot-delete]');
        if (del) {
            state.snapshots = state.snapshots.filter((s) => s.id !== del.getAttribute('data-snapshot-delete'));
            saveSnapshots();
            renderSnapshots();
            return;
        }
        const cmp = event.target.closest('[data-snapshot-compare]');
        if (cmp) {
            const snap = state.snapshots.find((s) => s.id === cmp.getAttribute('data-snapshot-compare'));
            if (snap) compareSnapshot(snap);
        }
    });
    els.exportSvg?.addEventListener('click', exportSvg);
    els.exportJson?.addEventListener('click', exportJson);
    els.exportPng?.addEventListener('click', exportPng);
    els.noc?.addEventListener('click', () => toggleNoc());
    els.fullscreen?.addEventListener('click', toggleFullscreen);
    els.routeCancel?.addEventListener('click', clearRoute);
};

const toggleNoc = (force) => {
    state.noc = force != null ? !!force : !state.noc;
    els.root?.classList.toggle('noc-mode', state.noc);
    els.noc?.classList.toggle('active', state.noc);
    if (state.noc) {
        startNocRotation();
    } else {
        clearInterval(state.nocTimer);
        state.nocTimer = null;
    }
};

const startNocRotation = () => {
    clearInterval(state.nocTimer);
    const pickList = () => {
        const all = state.nodes.filter((n) => n.id !== 'wan' && n.kind !== 'subnet' && n.kind !== 'client' && passesFilters(n, false));
        const problem = all.filter((n) => alertsOfNode(n).length);
        return problem.length ? [...problem, ...all] : all;
    };
    state.nocTimer = setInterval(() => {
        if (!state.noc) return;
        const list = pickList();
        if (!list.length) return;
        state.nocIndex = (state.nocIndex + 1) % list.length;
        state.selectedId = list[state.nocIndex].id;
        state.selectedLinkKey = null;
        render();
    }, 6500);
};

const toggleFullscreen = async () => {
    if (!els.root) return;
    if (document.fullscreenElement) {
        try { await document.exitFullscreen(); } catch (e) { /* ignore */ }
        els.root.classList.remove('is-fullscreen');
        return;
    }
    els.root.classList.add('is-fullscreen');
    if (els.root.requestFullscreen) {
        try {
            await els.root.requestFullscreen();
        } catch (e) {
            // fallback CSS-режим
        }
    }
};

const bindStage = () => {
    if (!els.stage) return;
    const nodeFromEvent = (event) => event.target.closest('.netmap-node');
    const stageVisible = () => {
        const page = els.stage.closest('.mk-page');
        if (page && !page.classList.contains('active')) return false;
        const rect = els.stage.getBoundingClientRect();
        return rect.width > 8 && rect.height > 8;
    };
    const pointers = new Map();

    els.stage.addEventListener('pointerdown', (event) => {
        if (!stageVisible()) return;
        if (event.target.closest('.netmap-minimap, .netmap-toolbar, .netmap-legend, .netmap-route-hint')) return;
        if (event.pointerType === 'touch') {
            pointers.set(event.pointerId, { x: event.clientX, y: event.clientY });
            if (pointers.size === 2) {
                const pts = [...pointers.values()];
                const dist = Math.hypot(pts[0].x - pts[1].x, pts[0].y - pts[1].y);
                const rect = els.stage.getBoundingClientRect();
                const midX = (pts[0].x + pts[1].x) / 2 - rect.left;
                const midY = (pts[0].y + pts[1].y) / 2 - rect.top;
                state.pinch = {
                    dist: Math.max(dist, 1),
                    zoom: state.zoom,
                    midX,
                    midY,
                    wx: (midX - state.panX) / state.zoom,
                    wy: (midY - state.panY) / state.zoom,
                };
                state.dragging = null;
                state.panning = null;
                return;
            }
        }
        const nodeEl = nodeFromEvent(event);
        if (nodeEl && state.routeFrom) {
            const target = nodeEl.dataset.id;
            if (String(target) !== String(state.routeFrom)) {
                const ok = computeRoute(state.routeFrom, target);
                if (!ok && window.showToast) window.showToast('Маршрут не найден', 'warning');
                render();
            }
            return;
        }
        if (state.tool === 'pan' || (!nodeEl && event.button === 0)) {
            state.panning = { x: event.clientX - state.panX, y: event.clientY - state.panY };
            els.stage.classList.add('is-panning');
            return;
        }
        if (nodeEl && state.tool === 'select') {
            state.selectedId = nodeEl.dataset.id;
            state.selectedLinkKey = null;
            if (els.linkBlock) els.linkBlock.classList.add('hidden');
            state.dragging = {
                id: nodeEl.dataset.id,
                dx: event.clientX,
                dy: event.clientY,
                ox: state.nodes.find((n) => String(n.id) === nodeEl.dataset.id)?.x || 0,
                oy: state.nodes.find((n) => String(n.id) === nodeEl.dataset.id)?.y || 0,
            };
            render();
        }
    });

    window.addEventListener('pointermove', (event) => {
        if (event.pointerType === 'touch' && pointers.has(event.pointerId)) {
            pointers.set(event.pointerId, { x: event.clientX, y: event.clientY });
            if (state.pinch && pointers.size >= 2) {
                const pts = [...pointers.values()];
                const dist = Math.hypot(pts[0].x - pts[1].x, pts[0].y - pts[1].y);
                const ratio = dist / state.pinch.dist;
                const nextZoom = Math.max(0.35, Math.min(3.5, state.pinch.zoom * ratio));
                const rect = els.stage.getBoundingClientRect();
                const midX = (pts[0].x + pts[1].x) / 2 - rect.left;
                const midY = (pts[0].y + pts[1].y) / 2 - rect.top;
                state.zoom = nextZoom;
                state.panX = midX - state.pinch.wx * nextZoom;
                state.panY = midY - state.pinch.wy * nextZoom;
                applyPan();
                return;
            }
        }
        if (!stageVisible() && !state.panning && !state.dragging) return;
        if (state.panning) {
            state.panX = event.clientX - state.panning.x;
            state.panY = event.clientY - state.panning.y;
            applyPan();
            return;
        }
        if (!state.dragging) return;
        const node = state.nodes.find((n) => String(n.id) === String(state.dragging.id));
        if (!node) return;
        node.x = state.dragging.ox + (event.clientX - state.dragging.dx) / state.zoom;
        node.y = state.dragging.oy + (event.clientY - state.dragging.dy) / state.zoom;
        render({ geometry: true, panel: false });
    });

    window.addEventListener('pointerup', (event) => {
        if (event.pointerType === 'touch') {
            pointers.delete(event.pointerId);
            if (pointers.size < 2) state.pinch = null;
        }
        if (state.dragging) persistLayout();
        state.dragging = null;
        state.panning = null;
        state.pinch = null;
        els.stage.classList.remove('is-panning');
    });
    window.addEventListener('pointercancel', (event) => {
        if (event.pointerType === 'touch') pointers.delete(event.pointerId);
        state.pinch = null;
        state.dragging = null;
        state.panning = null;
        els.stage.classList.remove('is-panning');
    });

    els.stage.addEventListener('wheel', (event) => {
        if (!stageVisible()) return;
        if (event.target.closest('.netmap-toolbar, .netmap-panel')) return;
        event.preventDefault();
        const factor = event.deltaY < 0 ? 1.12 : 1 / 1.12;
        setZoom(state.zoom * factor, event.clientX, event.clientY);
    }, { passive: false });

    els.links?.addEventListener('click', (event) => {
        const group = event.target.closest('.netmap-group');
        if (group) {
            const key = group.getAttribute('data-group-key');
            if (key) {
                if (state.collapsedGroups.has(key)) state.collapsedGroups.delete(key);
                else state.collapsedGroups.add(key);
                render();
            }
            return;
        }
        const hit = event.target.closest('.netmap-link-hit, .netmap-link');
        if (!hit) return;
        const idx = Number(hit.getAttribute('data-link-idx'));
        const link = state.links[idx];
        if (!link) return;
        state.selectedLinkKey = linkKeyOf(link);
        state.selectedId = null;
        render({ panel: true, geometry: true });
        if (els.linkBlock) els.linkBlock.classList.remove('hidden');
    });

    els.links?.addEventListener('mouseover', (event) => {
        const hit = event.target.closest('.netmap-link-hit');
        if (!hit) return;
        const idx = hit.getAttribute('data-link-idx');
        const label = els.links.querySelector(`.netmap-llabel[data-label-idx="${idx}"]`);
        if (label) label.classList.remove('is-hidden');
    });
    els.links?.addEventListener('mouseout', (event) => {
        const hit = event.target.closest('.netmap-link-hit');
        if (!hit) return;
        const idx = hit.getAttribute('data-link-idx');
        const label = els.links.querySelector(`.netmap-llabel[data-label-idx="${idx}"]`);
        if (label && label.getAttribute('data-persistent') !== '1') label.classList.add('is-hidden');
    });

    els.minimap?.addEventListener('click', (event) => {
        const b = state.miniBounds;
        if (!b) return;
        const rect = els.minimap.getBoundingClientRect();
        const x = (event.clientX - rect.left) / b.w;
        const y = (event.clientY - rect.top) / b.h;
        const wx = b.minX + x * b.spanX;
        const wy = b.minY + y * b.spanY;
        const stageRect = els.stage.getBoundingClientRect();
        state.panX = stageRect.width / 2 - wx * state.zoom;
        state.panY = stageRect.height / 2 - wy * state.zoom;
        applyPan();
    });

    document.querySelectorAll('.netmap-tool[data-tool]').forEach((btn) => {
        btn.addEventListener('click', () => {
            document.querySelectorAll('.netmap-tool[data-tool]').forEach((el) => el.classList.remove('active'));
            btn.classList.add('active');
            state.tool = btn.dataset.tool;
            els.stage.classList.toggle('is-panning', state.tool === 'pan');
        });
    });

    els.panel?.addEventListener('click', async (event) => {
        const selectedBtn = event.target.closest('[data-select-node]');
        if (selectedBtn) {
            const id = selectedBtn.getAttribute('data-select-node');
            if (state.routeFrom) {
                const ok = computeRoute(state.routeFrom, id);
                if (!ok && window.showToast) window.showToast('Маршрут не найден', 'warning');
                render();
            } else {
                selectNode(id);
            }
            return;
        }
        const copyBtn = event.target.closest('[data-copy-ip]');
        if (copyBtn) {
            const text = copyBtn.getAttribute('data-copy-ip');
            try {
                if (navigator.clipboard?.writeText) await navigator.clipboard.writeText(text);
                else throw new Error('no clipboard');
                if (window.showToast) window.showToast('IP скопирован', 'success');
            } catch (e) {
                if (window.showToast) window.showToast(`IP: ${text}`, 'info');
            }
            return;
        }
        const pingBtn = event.target.closest('[data-ping]');
        if (pingBtn) {
            const rawId = Number(pingBtn.getAttribute('data-ping') || 0);
            if (!rawId) return;
            try {
                const result = await apiJson(`${API_BASE}/nodes.php?action=refresh&id=${rawId}`);
                const node = state.nodes.find((n) => Number(n.raw_id || 0) === rawId);
                if (node && result?.node?.status) node.status = result.node.status;
                const pingText = result?.node?.ping === true ? 'доступна' : (result?.node?.ping === false ? 'не отвечает на ping' : 'проверено');
                if (window.showToast) window.showToast(`Нода ${pingText}`, result?.node?.ping === false ? 'warning' : 'success');
                collectAlerts(state.nodes);
                render();
            } catch (e) {
                if (window.showToast) window.showToast(e.message, 'error');
            }
            return;
        }
        const routeBtn = event.target.closest('[data-route]');
        if (routeBtn) {
            startRoute(routeBtn.getAttribute('data-route'));
            return;
        }
        const routeLinkBtn = event.target.closest('[data-route-link]');
        if (routeLinkBtn) {
            startRoute(routeLinkBtn.getAttribute('data-route-link'));
            return;
        }
        if (event.target.closest('[data-clear-route]')) {
            clearRoute();
            return;
        }
        if (event.target.closest('[data-close-link]')) {
            state.selectedLinkKey = null;
            render();
            return;
        }
        const delBtn = event.target.closest('[data-del-device]');
        if (delBtn) {
            const ok = await window.showConfirm('Удалить UPnP-устройство из списка? Если оно доступно, агент вернёт его при следующем скане.', 'UPnP', 'danger');
            if (!ok) return;
            try {
                await apiJson(`${API_BASE}/upnp.php?action=delete-device`, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ device_id: Number(delBtn.getAttribute('data-del-device')) }),
                });
                if (window.showToast) window.showToast('Устройство удалено', 'success');
                await load(true);
                render();
            } catch (e) {
                if (window.showToast) window.showToast(e.message, 'error');
            }
            return;
        }
    });

    els.panel?.addEventListener('change', (event) => {
        const hr = event.target.closest('[data-history-range]');
        if (!hr) return;
        state.historyRange = hr.value;
        const node = state.nodes.find((n) => String(n.id) === String(state.selectedId));
        if (node) renderSelected(node);
    });

    document.getElementById('netmap-refresh')?.addEventListener('click', () => load());
    document.getElementById('netmap-fit')?.addEventListener('click', () => {
        localStorage.removeItem(POS_KEY);
        state.serverLayout = {};
        scheduleLayoutSave({});
        state.panX = 0;
        state.panY = 0;
        state.zoom = 1;
        layoutFresh({ nodes: stripLayout(state.nodes), links: state.links });
        persistLayout();
        render();
    });
    document.getElementById('netmap-reset')?.addEventListener('click', () => {
        localStorage.removeItem(POS_KEY);
        state.serverLayout = {};
        scheduleLayoutSave({});
        state.panX = 0;
        state.panY = 0;
        state.zoom = 1;
        layoutFresh({ nodes: stripLayout(state.nodes), links: state.links });
        render();
    });
    document.getElementById('netmap-zoom-in')?.addEventListener('click', () => setZoom(state.zoom * 1.12));
    document.getElementById('netmap-zoom-out')?.addEventListener('click', () => setZoom(state.zoom / 1.12));
    document.getElementById('netmap-pause')?.addEventListener('click', (event) => {
        state.paused = !state.paused;
        event.currentTarget.classList.toggle('active', state.paused);
        event.currentTarget.title = state.paused ? 'Включить анимацию трафика' : 'Пауза анимации трафика';
        event.currentTarget.innerHTML = state.paused
            ? '<i data-lucide="play"></i>'
            : '<i data-lucide="pause"></i>';
        if (typeof lucide !== 'undefined') lucide.createIcons();
        syncPacketPause();
    });

    window.addEventListener('resize', () => {
        if (window.NETMAP_TOPOLOGY) relayout();
        else render();
    });
    document.addEventListener('fullscreenchange', () => {
        if (!document.fullscreenElement) els.root?.classList.remove('is-fullscreen');
    });
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && state.booted) load(true);
    });
    document.addEventListener('keydown', (event) => {
        const tag = (event.target?.tagName || '').toLowerCase();
        if (tag === 'input' || tag === 'select' || tag === 'textarea') {
            if (event.key === 'Escape') event.target.blur();
            return;
        }
        if (event.key === '/') {
            event.preventDefault();
            els.search?.focus();
        } else if (event.key === 'Escape') {
            if (state.routeFrom || state.routePath) clearRoute();
            else if (state.selectedLinkKey) { state.selectedLinkKey = null; render(); }
            else if (state.noc) toggleNoc(false);
        } else if (event.key.toLowerCase() === 'n') {
            toggleNoc();
        } else if (event.key.toLowerCase() === 'f') {
            toggleFullscreen();
        }
    });
};

const persistLayout = () => {
    const positions = {};
    state.nodes.forEach((node) => {
        positions[node.id] = { x: node.x, y: node.y };
    });
    state.serverLayout = { ...(state.serverLayout || {}), ...positions };
    savePositions(positions);
};

const init = () => {
    if (!els.stage) return;
    loadSnapshots();
    syncControls();
    bindToolbar();
    bindStage();
    populateVendorFilter();
    renderLegend();
    load();
    initLive();
};

window.HostMonitorNetmap = { load, relayout, render, toggleNoc };

window.addEventListener('hm-panel-toggle', (event) => {
    if (event.detail?.id === 'netmap-inspector') relayout();
});

if (els.stage) {
    init();
}
}
