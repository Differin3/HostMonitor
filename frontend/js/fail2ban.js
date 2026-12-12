/* ============================================================
 * Fail2ban — обзор, баны, график.
 * Данные: api/fail2ban.php (summary / jails / bans / series).
 * Зависит от common.js (esc) и chart.min.js.
 * ============================================================ */
'use strict';

const F2B_API = `${typeof API_BASE !== 'undefined' ? API_BASE : '/api'}/fail2ban.php`;

function f2bCanManage() {
    return window.F2B_CAN_MANAGE === true;
}

function f2bPost(data) {
    return fetch(F2B_API, {
        method: 'POST',
        credentials: 'include',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(data),
    }).then((r) => r.json().then((body) => {
        if (!r.ok) throw new Error(body.error || `HTTP ${r.status}`);
        return body;
    }));
}

function f2bToast(message, type) {
    if (typeof window.showToast === 'function') {
        window.showToast(message, type || 'info');
    }
}

/* Модалки открываются/закрываются через одну точку: пока открыта хотя бы
 * одна, body не прокручивается — иначе на телефоне свайп по шторке уводил
 * страницу под ней. */
function f2bModalSet(id, open) {
    const modal = document.getElementById(id);
    if (!modal) return;
    modal.hidden = !open;
    const anyOpen = [...document.querySelectorAll('.f2b-modal')].some((m) => !m.hidden);
    document.body.classList.toggle('f2b-modal-open', anyOpen);
}

/* Ошибки формы показываем прямо в модалке: тост уезжает под шторку и на
 * телефоне его легко не заметить. */
function f2bEditError(message) {
    const el = document.getElementById('f2b-edit-error');
    if (!el) return;
    el.hidden = !message;
    el.textContent = message || '';
}

let f2bBansPage = 1;
let f2bBansPages = 1;
let f2bBansTimer = null;
let f2bChart = null;
let f2bJails = [];
let f2bRules = [];
let f2bDiffNode = null;
let f2bCurrentTab = 'overview';
let f2bRefreshTimer = null;

function f2bFetch(params) {
    const qs = new URLSearchParams(params).toString();
    return fetch(`${F2B_API}?${qs}`, { credentials: 'include' }).then((r) => {
        if (!r.ok) throw new Error(`HTTP ${r.status}`);
        return r.json();
    });
}

function f2bFmtDate(value) {
    if (!value) return '—';
    const s = String(value).replace('T', ' ');
    const m = s.match(/^\d{4}-(\d{2})-(\d{2})[ ](\d{2}):(\d{2})/);
    if (!m) return s;
    return `${m[2]}.${m[1]} ${m[3]}:${m[4]}`;
}

function f2bFmtDuration(sec) {
    if (sec === null || sec === undefined || sec === '') return '—';
    const n = Number(sec);
    if (!Number.isFinite(n)) return '—';
    if (n < 0) return 'навсегда';
    if (n === 0) return '0';
    const units = [['д', 86400], ['ч', 3600], ['м', 60], ['с', 1]];
    const parts = [];
    let rest = n;
    for (const [label, size] of units) {
        const v = Math.floor(rest / size);
        if (v > 0) {
            parts.push(`${v}${label}`);
            rest -= v * size;
        }
        if (parts.length === 2) break;
    }
    return parts.join(' ') || '0';
}

function f2bNodeState(node) {
    // Отсутствие снимка != «fail2ban не установлен»: так выглядят ноды
    // со старым агентом, который ещё не умеет собирать fail2ban.
    if (!node.collected_at) return 'unknown';
    if (!node.installed) return 'off';
    if (node.active) return 'active';
    return 'error';
}

function f2bRenderNodes(nodes) {
    const wrap = document.getElementById('f2b-nodes');
    if (!wrap) return;
    if (!nodes.length) {
        wrap.innerHTML = '<div class="f2b-node-card"><div class="f2b-node-name">Нод нет</div></div>';
        return;
    }
    wrap.innerHTML = nodes.map((n) => {
        const state = f2bNodeState(n);
        const version = n.version ? `v${esc(n.version)}` : '—';
        const meta = !n.collected_at
            ? 'нет снимка — обновите агент'
            : (n.installed
                ? `${n.jail_count} джейл(ов) · ${n.active_bans} бан(ов)`
                : 'fail2ban не установлен');
        const error = n.error ? `<div class="f2b-node-error" title="${esc(n.error)}">${esc(n.error)}</div>` : '';
        const subtitle = n.collected_at ? `снимок: ${f2bFmtDate(n.collected_at)}` : 'снимка ещё не было';
        return `
            <div class="f2b-node-card" data-status="${state}">
                <div class="f2b-node-head">
                    <span class="f2b-dot"></span>
                    <span class="f2b-node-name" title="${esc(n.host || '')}">${esc(n.name)}</span>
                    <span class="f2b-badge">${version}</span>
                </div>
                <div class="f2b-node-meta"><span>${esc(meta)}</span></div>
                <div class="f2b-node-sub">${esc(subtitle)}</div>
                ${error}
            </div>`;
    }).join('');
}

function f2bFillSelect(id, items, currentValue) {
    const select = document.getElementById(id);
    if (!select) return;
    const keep = currentValue !== undefined ? currentValue : select.value;
    const head = select.querySelector('option[value=""]');
    select.innerHTML = '';
    if (head) select.appendChild(head);
    items.forEach((item) => {
        const opt = document.createElement('option');
        opt.value = item.value;
        opt.textContent = item.label;
        select.appendChild(opt);
    });
    if (keep && [...select.options].some((o) => o.value === keep)) {
        select.value = keep;
    }
}

function loadFail2banSummary() {
    return f2bFetch({ action: 'summary' }).then((data) => {
        const t = data.totals || {};
        const set = (id, value) => {
            const el = document.getElementById(id);
            if (el) el.textContent = value;
        };
        set('f2b-stat-nodes', `${t.active || 0} / ${t.nodes || 0}`);
        set('f2b-stat-bans', t.active_bans || 0);
        set('f2b-stat-24h', t.bans_24h || 0);

        const nodes = data.nodes || [];
        set('f2b-stat-jails', nodes.reduce((sum, n) => sum + (Number(n.jail_count) || 0), 0));
        f2bRenderNodes(nodes);
        f2bFillSelect('f2b-node-filter', nodes.map((n) => ({ value: String(n.id), label: n.name })));

        const banner = document.getElementById('f2b-drift-banner');
        if (banner) {
            const drift = Number(t.drift) || 0;
            banner.hidden = drift === 0;
            const text = document.getElementById('f2b-drift-text');
            if (text) {
                text.textContent = drift
                    ? `Managed-правила на ${drift} нод(ах) отличаются от настроек панели — файл правили вручную.`
                    : '';
            }
        }
    });
}

function f2bCounts(now, total) {
    const current = Number(now) || 0;
    const hot = current > 0 ? ' is-hot' : '';
    // Один враппер на два числа: в мобильной карточке ячейка — flex-строка
    // «подпись / значение», и «сейчас / всего» должно ехать к правому краю
    // одним куском, а не разваливаться по краям.
    return `<span class="f2b-count-val"><span class="f2b-count-now${hot}">${current}</span><span class="f2b-total">/ ${Number(total) || 0}</span></span>`;
}

function f2bPolicy(j) {
    const retry = j.maxretry === null || j.maxretry === undefined ? '—' : j.maxretry;
    return `<span title="maxretry × findtime → bantime">${esc(retry)} × ${f2bFmtDuration(j.findtime)} → ${f2bFmtDuration(j.bantime)}</span>`;
}

function f2bLogCell(j) {
    const raw = String(j.logpath || '').trim();
    if (!raw) return '<span class="f2b-count-val"><span class="f2b-total">—</span></span>';
    if (String(j.backend || '') === 'systemd' || raw.charAt(0) !== '/') {
        const unit = raw.match(/_SYSTEMD_UNIT=([^\s+]+)/);
        const label = unit ? unit[1] : 'journald';
        return `<span class="f2b-count-val"><span class="f2b-pill" title="${esc(raw)}">journald</span> <span class="f2b-log-main">${esc(label)}</span></span>`;
    }
    const paths = raw.split(/\s+/).filter(Boolean);
    const first = paths[0];
    const base = first.substring(first.lastIndexOf('/') + 1) || first;
    const extra = paths.length > 1
        ? ` <span class="f2b-pill" title="${esc(paths.slice(1).join('\n'))}">+${paths.length - 1}</span>`
        : '';
    return `<span class="f2b-count-val"><span class="f2b-log-main" title="${esc(paths.join('\n'))}">${esc(base)}</span>${extra}</span>`;
}

function f2bRenderJailRows(jails) {
    // Джейлы одной ноды группируем в одну ячейку с rowspan — иначе имя ноды
    // повторяется в каждой строке и таблица превращается в простыню.
    // data-title/data-label нужны мобильной раскладке: там таблица
    // превращается в карточки, а rowspan-ячейка скрыта.
    const rows = [];
    let i = 0;
    while (i < jails.length) {
        const node = jails[i].node_name;
        let count = 1;
        while (i + count < jails.length && jails[i + count].node_name === node) {
            count++;
        }
        for (let k = 0; k < count; k++) {
            const j = jails[i + k];
            const nodeCell = k === 0 ? `<td class="f2b-node-cell" rowspan="${count}">${esc(node)}</td>` : '';
            const editBtn = f2bCanManage()
                ? `<button type="button" class="secondary f2b-action-btn" data-f2b-node="${Number(j.node_id)}" data-f2b-jail="${esc(j.jail)}" onclick="f2bEditJailButton(this)">Изменить</button>`
                : '';
            rows.push(`
                <tr data-title="${esc(j.jail)}" data-node="${esc(node)}">
                    ${nodeCell}
                    <td class="f2b-jail-name f2b-hide-mobile"><strong>${esc(j.jail)}</strong></td>
                    <td class="f2b-count" data-label="Провалы">${f2bCounts(j.currently_failed, j.total_failed)}</td>
                    <td class="f2b-count" data-label="Баны">${f2bCounts(j.currently_banned, j.total_banned)}</td>
                    <td class="f2b-policy" data-label="Политика">${f2bPolicy(j)}</td>
                    <td class="f2b-log" data-label="Логи">${f2bLogCell(j)}</td>
                    <td class="f2b-actions">${editBtn}</td>
                </tr>`);
        }
        i += count;
    }
    return rows.join('');
}

function loadFail2banJails() {
    return f2bFetch({ action: 'jails' }).then((data) => {
        f2bJails = data.items || [];
        const tbody = document.getElementById('f2b-jails-tbody');
        if (tbody) {
            if (!f2bJails.length) {
                tbody.innerHTML = '<tr><td colspan="7" class="text-center">Данных пока нет — агент ещё не присылал снимок</td></tr>';
            } else {
                tbody.innerHTML = f2bRenderJailRows(f2bJails);
            }
        }
        const jails = [...new Set(f2bJails.map((j) => j.jail))].sort();
        f2bFillSelect('f2b-jail-filter', jails.map((j) => ({ value: j, label: j })));
    });
}

function f2bOnBansSearch() {
    clearTimeout(f2bBansTimer);
    f2bBansTimer = setTimeout(() => {
        f2bBansPage = 1;
        loadFail2banBans();
    }, 300);
}

function loadFail2banBans() {
    const params = {
        action: 'bans',
        page: f2bBansPage,
        per_page: 50,
        status: document.getElementById('f2b-status-filter')?.value || 'active',
        node_id: document.getElementById('f2b-node-filter')?.value || '',
        jail: document.getElementById('f2b-jail-filter')?.value || '',
        q: (document.getElementById('f2b-bans-search')?.value || '').trim(),
    };
    return f2bFetch(params).then((data) => {
        f2bBansPage = data.page || 1;
        f2bBansPages = data.pages || 1;
        const tbody = document.getElementById('f2b-bans-tbody');
        const items = data.items || [];
        if (tbody) {
            if (!items.length) {
                tbody.innerHTML = '<tr><td colspan="8" class="text-center">Банов нет</td></tr>';
            } else {
                tbody.innerHTML = items.map((b) => {
                    const active = Number(b.active) === 1;
                    let actions = '';
                    if (f2bCanManage() && active) {
                        actions = b.unban_requested_at
                            ? `<span class="f2b-pending" title="запрошено ${esc(f2bFmtDate(b.unban_requested_at))}">запрошено</span>`
                            : `<button type="button" class="secondary f2b-action-btn" data-f2b-id="${Number(b.id)}" data-f2b-ip="${esc(b.ip)}" data-f2b-jail="${esc(b.jail)}" onclick="f2bUnbanButton(this)">Разбанить</button>`;
                    }
                    return `
                        <tr>
                            <td data-label="Нода">${esc(b.node_name)}</td>
                            <td data-label="Джейл">${esc(b.jail)}</td>
                            <td class="f2b-mono" data-label="IP">${esc(b.ip)}</td>
                            <td class="${active ? 'f2b-badge-active' : 'f2b-badge-expired'}" data-label="Статус">${active ? 'активен' : 'истёк'}</td>
                            <td data-label="Забанен">${f2bFmtDate(b.banned_at)}</td>
                            <td data-label="Истекает">${f2bFmtDate(b.expires_at)}</td>
                            <td data-label="Последний раз">${f2bFmtDate(b.last_seen)}</td>
                            <td class="f2b-actions">${actions}</td>
                        </tr>`;
                }).join('');
            }
        }
        const info = document.getElementById('f2b-bans-page-info');
        if (info) info.textContent = `Стр. ${f2bBansPage} из ${f2bBansPages} · ${data.total || 0}`;
        const prev = document.getElementById('f2b-bans-prev');
        const next = document.getElementById('f2b-bans-next');
        if (prev) prev.disabled = f2bBansPage <= 1;
        if (next) next.disabled = f2bBansPage >= f2bBansPages;
    });
}

function f2bChartLabel(bucket, days) {
    const s = String(bucket || '');
    const m = s.match(/^\d{4}-(\d{2})-(\d{2})[ ](\d{2})?:?(\d{2})?/);
    if (!m) return s;
    return days <= 1 ? `${m[3]}:00` : `${m[2]}.${m[1]}`;
}

function loadFail2banSeries() {
    const days = Number(document.getElementById('f2b-chart-days')?.value || 1);
    return f2bFetch({ action: 'series', days }).then((data) => {
        const points = data.points || [];
        const canvas = document.getElementById('f2b-chart');
        if (!canvas) return;
        const series = {
            labels: points.map((p) => f2bChartLabel(p.bucket, days)),
            bans: points.map((p) => Number(p.bans) || 0),
            unbans: points.map((p) => Number(p.unbans) || 0),
        };
        if (f2bChart) {
            f2bChart.data.labels = series.labels;
            f2bChart.data.datasets[0].data = series.bans;
            f2bChart.data.datasets[1].data = series.unbans;
            f2bChart.update();
            return;
        }
        f2bChart = new Chart(canvas.getContext('2d'), {
            type: 'bar',
            data: {
                labels: series.labels,
                datasets: [
                    {
                        label: 'Баны',
                        data: series.bans,
                        backgroundColor: 'rgba(248, 113, 113, .75)',
                        borderColor: 'rgba(220, 38, 38, 1)',
                        borderWidth: 1,
                        borderRadius: 3,
                    },
                    {
                        label: 'Разбаны',
                        data: series.unbans,
                        backgroundColor: 'rgba(52, 211, 153, .7)',
                        borderColor: 'rgba(5, 150, 105, 1)',
                        borderWidth: 1,
                        borderRadius: 3,
                    },
                ],
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                plugins: { legend: { labels: { color: '#9ca3af' } } },
                scales: {
                    x: { ticks: { color: '#9ca3af', maxRotation: 0, autoSkip: true }, grid: { color: 'rgba(148,163,184,.1)' } },
                    y: { beginAtZero: true, ticks: { color: '#9ca3af', precision: 0 }, grid: { color: 'rgba(148,163,184,.1)' } },
                },
            },
        });
    });
}

function f2bUnbanButton(btn) {
    if (!btn) return;
    f2bUnban(Number(btn.dataset.f2bId), btn.dataset.f2bIp, btn.dataset.f2bJail);
}

function f2bUnban(id, ip, jail) {
    const ask = typeof window.showConfirm === 'function'
        ? window.showConfirm(`Разбанить ${ip} в джейле ${jail}?`, 'Разбан IP', 'warning')
        : Promise.resolve(window.confirm(`Разбанить ${ip} в джейле ${jail}?`));
    ask.then((ok) => {
        if (!ok) return;
        return f2bPost({ action: 'unban', id })
            .then(() => {
                f2bToast('Команда разбана отправлена', 'success');
                loadFail2banBans().catch(() => {});
                setTimeout(reloadFail2ban, 20000);
            })
            .catch((e) => f2bToast(`Разбан не удался: ${e.message}`, 'error'));
    });
}

let f2bEditState = null;

function f2bEditJailButton(btn) {
    if (!btn) return;
    f2bEditJail(Number(btn.dataset.f2bNode), btn.dataset.f2bJail);
}

// Правку открываем сразу, если настройки панели уже в памяти. Иначе (правка
// со вкладки «Обзор») сначала тянем managed: без ignoreip и флага enabled
// форма показала бы пустые значения и при сохранении стёрла бы их.
function f2bEditJail(nodeId, jail) {
    if (f2bRules.length || !f2bCanManage()) {
        f2bOpenEditJail(nodeId, jail);
        return;
    }
    loadFail2banRules()
        .then(() => f2bOpenEditJail(nodeId, jail))
        .catch(() => f2bOpenEditJail(nodeId, jail));
}

function f2bOpenEditJail(nodeId, jail) {
    const row = f2bJails.find((j) => Number(j.node_id) === Number(nodeId) && j.jail === jail) || null;
    const rulesNode = f2bFindRuleNode(nodeId);
    const setting = rulesNode ? (rulesNode.settings || []).find((s) => s.jail === jail) || null : null;
    const source = setting || (row ? {
        maxretry: row.maxretry,
        findtime: row.findtime,
        bantime: row.bantime,
    } : null);
    if (!source) {
        f2bToast('Не удалось получить параметры джейла — обновите страницу', 'error');
        return;
    }
    const numOrNull = (v) => (v === null || v === undefined || v === '' ? null : Number(v));
    f2bEditState = {
        node_id: Number(nodeId),
        jail,
        node_name: row ? row.node_name : (rulesNode ? rulesNode.node_name : ''),
        maxretry: numOrNull(source.maxretry),
        findtime: numOrNull(source.findtime),
        bantime: numOrNull(source.bantime),
        ignoreip: setting && setting.ignoreip ? String(setting.ignoreip) : '',
        enabled: !setting || setting.enabled !== false,
        managed: !!setting,
        isNew: false,
    };
    f2bEditError('');
    const nodeWrap = document.getElementById('f2b-edit-node-wrap');
    if (nodeWrap) nodeWrap.hidden = true;
    const jailWrap = document.getElementById('f2b-edit-jail-wrap');
    if (jailWrap) jailWrap.hidden = true;
    const danger = document.getElementById('f2b-edit-danger');
    if (danger) danger.hidden = !f2bEditState.managed;
    document.getElementById('f2b-edit-title').textContent = `Параметры · ${f2bEditState.jail}`
        + (f2bEditState.node_name ? ` · ${f2bEditState.node_name}` : '');
    document.getElementById('f2b-edit-maxretry').value = f2bEditState.maxretry ?? '';
    document.getElementById('f2b-edit-findtime').value = f2bEditState.findtime ? Math.round(f2bEditState.findtime / 60) : '';
    const forever = f2bEditState.bantime !== null && f2bEditState.bantime < 0;
    document.getElementById('f2b-edit-forever').checked = forever;
    document.getElementById('f2b-edit-bantime').value = forever || !f2bEditState.bantime
        ? ''
        : Math.round(f2bEditState.bantime / 60);
    document.getElementById('f2b-edit-bantime').disabled = forever;
    document.getElementById('f2b-edit-enabled').checked = f2bEditState.enabled;
    document.getElementById('f2b-edit-ignoreip').value = f2bEditState.ignoreip;
    f2bModalSet('f2b-edit-modal', true);
}

/* «Бан навсегда»: поле bantime не нужно, но введённое значение не теряем —
 * если галочку сняли обратно, возвращаем его. */
function f2bSyncForever() {
    const foreverEl = document.getElementById('f2b-edit-forever');
    const ban = document.getElementById('f2b-edit-bantime');
    if (!foreverEl || !ban) return;
    if (foreverEl.checked) {
        // Перезаписываем всегда: иначе при пустом поле вернулось бы значение,
        // введённое для другого джейла.
        ban.dataset.f2bPrev = ban.value;
        ban.value = '';
        ban.disabled = true;
        return;
    }
    ban.disabled = false;
    if (ban.value === '' && ban.dataset.f2bPrev) {
        ban.value = ban.dataset.f2bPrev;
    }
    delete ban.dataset.f2bPrev;
}

function f2bFillEditNode(nodeId) {
    const select = document.getElementById('f2b-edit-node');
    if (!select) return;
    // Ноды без установленного fail2ban не годятся: save_settings их отвергает.
    const nodes = f2bRules.filter((n) => n.installed !== false);
    select.innerHTML = nodes.map((n) => `<option value="${Number(n.node_id)}">${esc(n.node_name)}</option>`).join('');
    if (nodeId && nodes.some((n) => Number(n.node_id) === Number(nodeId))) {
        select.value = String(nodeId);
    }
}

function f2bAddRule() {
    if (!f2bCanManage()) return;
    const nodes = f2bRules.filter((n) => n.installed !== false);
    if (!nodes.length) {
        f2bToast('Нет нод с установленным fail2ban', 'warning');
        return;
    }
    // Ноду можно выбрать прямо в форме: раньше её приходилось задавать
    // фильтром над списком, что на телефоне неочевидно.
    const filter = document.getElementById('f2b-rules-node')?.value || '';
    const preferred = filter || (nodes.length === 1 ? Number(nodes[0].node_id) : 0);
    f2bFillEditNode(preferred);
    f2bEditState = {
        node_id: Number(preferred) || 0,
        node_name: '',
        jail: '',
        isNew: true,
        managed: false,
        maxretry: null,
        findtime: null,
        bantime: null,
        ignoreip: '',
        enabled: true,
    };
    f2bEditError('');
    document.getElementById('f2b-edit-title').textContent = 'Новый джейл';
    const nodeWrap = document.getElementById('f2b-edit-node-wrap');
    if (nodeWrap) nodeWrap.hidden = false;
    const wrap = document.getElementById('f2b-edit-jail-wrap');
    if (wrap) wrap.hidden = false;
    const danger = document.getElementById('f2b-edit-danger');
    if (danger) danger.hidden = true;
    const jailInput = document.getElementById('f2b-edit-jail');
    if (jailInput) jailInput.value = '';
    document.getElementById('f2b-edit-maxretry').value = '';
    document.getElementById('f2b-edit-findtime').value = '';
    document.getElementById('f2b-edit-bantime').value = '';
    document.getElementById('f2b-edit-bantime').disabled = false;
    document.getElementById('f2b-edit-forever').checked = false;
    document.getElementById('f2b-edit-enabled').checked = true;
    document.getElementById('f2b-edit-ignoreip').value = '';
    f2bModalSet('f2b-edit-modal', true);
    if (jailInput) setTimeout(() => jailInput.focus(), 60);
}

function f2bCloseEdit() {
    f2bModalSet('f2b-edit-modal', false);
    f2bEditState = null;
    f2bEditError('');
}

function f2bSaveJail() {
    if (!f2bEditState) return;
    const saveBtn = document.getElementById('f2b-edit-save');
    if (saveBtn && saveBtn.disabled) return;
    f2bEditError('');
    const intOrNull = (id) => {
        const raw = document.getElementById(id).value.trim();
        return raw === '' ? null : parseInt(raw, 10);
    };
    const retry = intOrNull('f2b-edit-maxretry');
    const findMin = intOrNull('f2b-edit-findtime');
    const forever = document.getElementById('f2b-edit-forever').checked;
    const banMin = forever ? -1 : intOrNull('f2b-edit-bantime');
    const enabled = document.getElementById('f2b-edit-enabled').checked;
    const ignoreip = document.getElementById('f2b-edit-ignoreip').value.trim();
    const jail = (f2bEditState.isNew
        ? (document.getElementById('f2b-edit-jail')?.value || '').trim()
        : f2bEditState.jail);

    // Диапазоны дублируют серверные: у числовых полей min/max не мешают
    // вводу, а ответ 400 приходил бы уже после отправки.
    const bad = (value, min, max) => value !== null && (Number.isNaN(value) || value < min || value > max);
    if (bad(retry, 1, 100)) {
        f2bEditError('maxretry: целое число от 1 до 100');
        return;
    }
    if (bad(findMin, 1, 1440)) {
        f2bEditError('findtime: от 1 до 1440 минут (сутки)');
        return;
    }
    if (!forever && bad(banMin, 1, 525600)) {
        f2bEditError('bantime: от 1 до 525600 минут или включите «бан навсегда»');
        return;
    }
    if (!/^[A-Za-z0-9_.@-]{1,64}$/.test(jail)) {
        f2bEditError('Имя джейла: латиница, цифры и символы _ . @ - (до 64 знаков)');
        return;
    }
    let nodeId = f2bEditState.node_id;
    if (f2bEditState.isNew) {
        nodeId = Number(document.getElementById('f2b-edit-node')?.value || 0);
        if (!nodeId) {
            f2bEditError('Выберите ноду, на которую применится правило');
            return;
        }
    }
    if (f2bEditState.isNew && enabled && retry === null && findMin === null && banMin === null && ignoreip === '') {
        f2bEditError('Задайте хотя бы один параметр или выключите джейл');
        return;
    }

    // Панель запоминает полный набор значений: из него детерминированно
    // рендерится managed-файл, поэтому неизменённые поля тоже нужно отправить.
    // «Навсегда» — это bantime = -1 (сентинел fail2ban), а не -60 секунд.
    if (saveBtn) {
        saveBtn.disabled = true;
        saveBtn.textContent = 'Сохраняю…';
    }
    f2bPost({
        action: 'save_settings',
        node_id: nodeId,
        jail,
        enabled,
        maxretry: retry,
        findtime: findMin === null ? null : findMin * 60,
        bantime: forever ? -1 : (banMin === null ? null : banMin * 60),
        ignoreip,
    })
        .then((res) => {
            if (res.warning) {
                f2bToast(`Сохранено, но применить не вышло: ${res.warning}`, 'warning');
            } else if (res.new_jail) {
                f2bToast('Джейл добавлен, конфиг применяется', 'success');
            } else {
                f2bToast('Правило сохранено, файл применяется', 'success');
            }
            f2bCloseEdit();
            // Настройки уже в БД — карточку можно обновить сразу, а снимок
            // с ноды дождёмся повторной загрузкой.
            loadFail2banRules().catch(() => {});
            setTimeout(() => {
                loadFail2banJails().catch(() => {});
                loadFail2banRules().catch(() => {});
            }, 15000);
        })
        .catch((e) => f2bEditError(`Сохранить не удалось: ${e.message}`))
        .finally(() => {
            if (saveBtn) {
                saveBtn.disabled = false;
                saveBtn.textContent = 'Сохранить';
            }
        });
}

function f2bFindRuleNode(nodeId) {
    return f2bRules.find((n) => Number(n.node_id) === Number(nodeId)) || null;
}

function loadFail2banRules() {
    return f2bFetch({ action: 'managed' }).then((data) => {
        f2bRules = data.nodes || [];
        const select = document.getElementById('f2b-rules-node');
        if (select) {
            const keep = select.value;
            select.innerHTML = '<option value="">Все ноды</option>';
            f2bRules.forEach((n) => {
                const opt = document.createElement('option');
                opt.value = String(n.node_id);
                opt.textContent = n.node_name;
                select.appendChild(opt);
            });
            if (keep && f2bRules.some((n) => String(n.node_id) === keep)) select.value = keep;
        }
        f2bRenderRules();
    });
}

function f2bRuleStatus(node) {
    if (!node.file_exists) return { cls: 'is-missing', label: 'файла нет' };
    if (node.drift) return { cls: 'is-drift', label: 'расходится с панелью' };
    return { cls: 'is-ok', label: 'совпадает с панелью' };
}

function f2bRenderRules() {
    const wrap = document.getElementById('f2b-rules-nodes');
    if (!wrap) return;
    const filter = document.getElementById('f2b-rules-node')?.value || '';
    const nodes = f2bRules.filter((n) => !filter || String(n.node_id) === filter);
    const canManage = f2bCanManage();

    const hint = document.getElementById('f2b-rules-hint');
    if (hint) {
        const drift = f2bRules.filter((n) => n.drift).length;
        hint.hidden = drift === 0;
        hint.textContent = drift ? `${drift} нод(а) с расхождением — файл правили вручную.` : '';
    }
    if (!nodes.length) {
        wrap.innerHTML = '<div class="card f2b-managed-card"><div class="card-body">Правил пока нет — откройте «Обзор» и нажмите «Изменить» у джейла.</div></div>';
        return;
    }

    wrap.innerHTML = nodes.map((n) => {
        const status = f2bRuleStatus(n);
        const settings = n.settings || [];
        const runtimeJails = new Set((n.jails || []).map((j) => j.jail));
        const seen = new Set();
        const rows = [];
        (n.jails || []).forEach((j) => {
            seen.add(j.jail);
            rows.push({ jail: j.jail, setting: settings.find((s) => s.jail === j.jail) || null });
        });
        settings.forEach((s) => {
            if (!seen.has(s.jail)) {
                rows.push({ jail: s.jail, setting: s });
            }
        });
        const body = rows.length ? rows.map((r) => {
            const st = r.setting;
            const state = !st
                ? ['is-inherit', 'наследует']
                : (st.enabled ? ['is-managed', 'управляется'] : ['is-off', 'выключен']);
            const isNew = st && !runtimeJails.has(st.jail);
            const actions = canManage
                ? `<button type="button" class="secondary f2b-action-btn" data-f2b-node="${Number(n.node_id)}" data-f2b-jail="${esc(r.jail)}" onclick="f2bEditJailButton(this)">Изменить</button>`
                    + (st ? `<button type="button" class="secondary f2b-action-btn" data-f2b-node="${Number(n.node_id)}" data-f2b-jail="${esc(r.jail)}" data-f2b-node-name="${esc(n.node_name)}" onclick="f2bDeleteRuleButton(this)">Снять</button>` : '')
                : '';
            return `<tr data-title="${esc(r.jail)}">
                    <td class="f2b-jail-name f2b-hide-mobile"><strong>${esc(r.jail)}</strong></td>
                    <td class="f2b-rule-state ${state[0]}" data-label="Состояние"><span class="f2b-rule-state-text">${state[1]}${isNew ? ' <span class="f2b-pill" title="правило есть в панели, но джейл не запущен на ноде">нет в рантайме</span>' : ''}</span></td>
                    <td class="f2b-mono" data-label="maxretry">${st && st.maxretry !== null ? esc(st.maxretry) : '—'}</td>
                    <td class="f2b-mono" data-label="findtime">${st ? f2bFmtDuration(st.findtime) : '—'}</td>
                    <td class="f2b-mono" data-label="bantime">${st ? f2bFmtDuration(st.bantime) : '—'}</td>
                    <td class="f2b-mono" data-label="ignoreip">${esc(st && st.ignoreip ? st.ignoreip : '—')}</td>
                    <td class="f2b-mono" data-label="Изменено">${st && st.updated_at ? esc(f2bFmtDate(st.updated_at)) : '—'}</td>
                    <td class="f2b-actions">${actions}</td>
                </tr>`;
        }).join('') : '<tr><td colspan="8" class="text-center">Джейлов нет</td></tr>';

        const lastCmd = n.last_command;
        const lastError = lastCmd && lastCmd.status === 'failed'
            ? `<div class="f2b-managed-error">Последняя синхронизация не удалась: ${esc(lastCmd.error || 'без описания')}</div>`
            : '';
        const actions = canManage
            ? `<button type="button" class="secondary f2b-action-btn" onclick="f2bShowHistory(${Number(n.node_id)})">История</button>
               <button type="button" class="secondary f2b-action-btn" onclick="f2bPreviewRules(${Number(n.node_id)})">Предпросмотр и diff</button>
               <button type="button" class="primary f2b-action-btn" onclick="f2bApplyRules(${Number(n.node_id)})">Применить</button>`
            : '';
        return `<div class="card f2b-managed-card">
                <div class="card-header">
                    <div class="card-title"><i data-lucide="server"></i><span>${esc(n.node_name)}</span></div>
                    <div class="f2b-managed-actions">${actions}</div>
                </div>
                <div class="card-body">
                    <div class="f2b-managed-meta">
                        <span class="f2b-mono">${esc(n.path)}</span>
                        <span class="f2b-managed-status ${status.cls}">${status.label}</span>
                        ${n.applied_at ? `<span>применено: ${esc(f2bFmtDate(n.applied_at))}</span>` : ''}
                        ${n.reported_at ? `<span>снимок: ${esc(f2bFmtDate(n.reported_at))}</span>` : ''}
                    </div>
                    <div class="f2b-managed-meta f2b-mono">
                        <span title="хеш рендера из настроек">desired: ${n.desired_hash ? esc(n.desired_hash.slice(0, 12)) : '—'}</span>
                        <span title="хеш файла на ноде">файл: ${n.file_hash ? esc(n.file_hash.slice(0, 12)) : '—'}</span>
                    </div>
                    ${lastError}
                    <div class="table-container f2b-managed-table">
                        <table class="f2b-jails-table f2b-cards">
                            <thead><tr><th>Джейл</th><th>Состояние</th><th>maxretry</th><th>findtime</th><th>bantime</th><th>ignoreip</th><th>Изменено</th><th></th></tr></thead>
                            <tbody>${body}</tbody>
                        </table>
                    </div>
                </div>
            </div>`;
    }).join('');
}

function f2bPreviewRules(nodeId) {
    const node = f2bFindRuleNode(nodeId);
    if (!node) return;
    f2bDiffNode = Number(nodeId);
    const title = document.getElementById('f2b-diff-title');
    if (title) title.textContent = `Предпросмотр · ${node.node_name}`;
    const body = document.getElementById('f2b-diff-body');
    if (body) {
        const lines = node.diff || [];
        const changed = lines.some((l) => l.op !== ' ');
        body.innerHTML = changed
            ? lines.map((l) => {
                const cls = l.op === '+' ? 'is-add' : (l.op === '-' ? 'is-del' : 'is-same');
                return `<div class="f2b-diff-line ${cls}">${esc(l.op)} ${esc(l.text)}</div>`;
            }).join('')
            : '<div class="f2b-diff-empty">Файл на ноде совпадает с настройками панели — изменений нет.</div>';
    }
    const applyBtn = document.getElementById('f2b-diff-apply');
    if (applyBtn) applyBtn.disabled = !node.desired_text;
    f2bModalSet('f2b-diff-modal', true);
}

function f2bCloseDiff() {
    f2bModalSet('f2b-diff-modal', false);
    f2bDiffNode = null;
}

function f2bApplyFromDiff() {
    const nodeId = f2bDiffNode;
    f2bCloseDiff();
    if (nodeId) f2bApplyRules(nodeId);
}

let f2bTotpResolve = null;

function f2bTotpCancel() {
    f2bModalSet('f2b-totp-modal', false);
    if (f2bTotpResolve) {
        const resolve = f2bTotpResolve;
        f2bTotpResolve = null;
        resolve(null);
    }
}

function f2bAskTotp(title) {
    return new Promise((resolve) => {
        const modal = document.getElementById('f2b-totp-modal');
        const input = document.getElementById('f2b-totp-code');
        const label = document.getElementById('f2b-totp-title');
        const submit = document.getElementById('f2b-totp-submit');
        if (!modal || !input || !submit) {
            resolve(null);
            return;
        }
        if (label && title) label.textContent = title;
        input.value = '';
        f2bTotpResolve = resolve;
        submit.onclick = () => {
            const code = input.value.trim();
            if (!code) {
                input.focus();
                return;
            }
            f2bModalSet('f2b-totp-modal', false);
            const done = f2bTotpResolve;
            f2bTotpResolve = null;
            if (done) done(code);
        };
        input.onkeydown = (e) => {
            if (e.key === 'Enter') submit.onclick();
        };
        f2bModalSet('f2b-totp-modal', true);
        setTimeout(() => input.focus(), 60);
    });
}

// Сервер отвечает 403 с упоминанием TOTP, если действие требует 2FA.
// Спрашиваем код и повторяем ровно один раз.
function f2bPostWithTotp(payload, title) {
    return f2bPost(payload).catch((err) => {
        if (!/TOTP/i.test(String(err && err.message ? err.message : err))) throw err;
        return f2bAskTotp(title).then((code) => {
            if (!code) throw new Error('Действие отменено');
            return f2bPost(Object.assign({}, payload, { totp_code: code }));
        });
    });
}

function f2bApplyRules(nodeId) {
    const node = f2bFindRuleNode(nodeId);
    if (!node) return;
    if (!node.desired_text) {
        f2bToast('Нет настроек для применения — сначала добавьте правило', 'warning');
        return;
    }
    const ask = typeof window.showConfirm === 'function'
        ? window.showConfirm(`Перезаписать ${node.path} на ноде ${node.node_name}?`, 'Применение правил', 'warning')
        : Promise.resolve(window.confirm(`Перезаписать ${node.path}?`));
    ask.then((ok) => {
        if (!ok) return;
        return f2bPostWithTotp({ action: 'sync', node_id: Number(nodeId) }, 'Подтверждение перезаписи правил')
            .then(() => {
                f2bToast('Команда применения отправлена', 'success');
                setTimeout(() => {
                    loadFail2banRules().catch(() => {});
                    loadFail2banJails().catch(() => {});
                }, 15000);
            })
            .catch((e) => f2bToast(`Применение не удалось: ${e.message}`, 'error'));
    });
}

function f2bDeleteRuleButton(btn) {
    if (!btn) return;
    f2bDeleteRule(Number(btn.dataset.f2bNode), btn.dataset.f2bJail, btn.dataset.f2bNodeName || '');
}

function f2bDeleteRule(nodeId, jail, nodeName) {
    const where = nodeName ? ` на ноде ${nodeName}` : '';
    const ask = typeof window.showConfirm === 'function'
        ? window.showConfirm(`Снять джейл ${jail}${where} с управления панелью? Его параметры вернутся к штатным.`, 'Снять правило', 'warning')
        : Promise.resolve(window.confirm(`Снять ${jail} с управления?`));
    ask.then((ok) => {
        if (!ok) return;
        return f2bPostWithTotp({ action: 'delete_settings', node_id: Number(nodeId), jail }, 'Подтверждение снятия правила')
            .then(() => {
                f2bToast('Джейл снят с управления', 'success');
                // Строка уже удалена в БД — обновляем карточки сразу, а
                // снимок с ноды (drift/«применено») дождёмся позже.
                loadFail2banRules().catch(() => {});
                setTimeout(() => loadFail2banRules().catch(() => {}), 15000);
            })
            .catch((e) => f2bToast(`Не удалось снять: ${e.message}`, 'error'));
    });
}

/* «Снять с управления» из формы правки: не нужно закрывать форму, искать
 * строку в таблице и попадать пальцем в узкую кнопку. */
function f2bDeleteFromEdit() {
    if (!f2bEditState || !f2bEditState.managed) return;
    const nodeId = f2bEditState.node_id;
    const jail = f2bEditState.jail;
    const nodeName = f2bEditState.node_name;
    f2bCloseEdit();
    f2bDeleteRule(nodeId, jail, nodeName);
}

function f2bHistorySummary(item) {
    if (item.action === 'delete') return 'правило снято';
    const oldV = item.old_values || {};
    const newV = item.new_values || {};
    const fmt = (key, value) => {
        if (key === 'enabled') return value ? 'вкл' : 'выкл';
        if (value === null || value === undefined || value === '') return '—';
        if (key === 'findtime' || key === 'bantime') return f2bFmtDuration(value);
        return String(value);
    };
    const parts = [];
    ['enabled', 'maxretry', 'findtime', 'bantime', 'ignoreip'].forEach((key) => {
        const a = oldV[key] === undefined ? null : oldV[key];
        const b = newV[key] === undefined ? null : newV[key];
        if (JSON.stringify(a) !== JSON.stringify(b)) {
            parts.push(`${key}: ${fmt(key, a)} → ${fmt(key, b)}`);
        }
    });
    return parts.length ? parts.join(', ') : 'без изменений';
}

function f2bRenderHistory(items) {
    const tbody = document.getElementById('f2b-history-tbody');
    if (!tbody) return;
    if (!items.length) {
        tbody.innerHTML = '<tr><td colspan="5" class="text-center">Истории пока нет</td></tr>';
        return;
    }
    tbody.innerHTML = items.map((h) => {
        const action = h.action === 'delete'
            ? '<span class="f2b-history-action is-delete">снято</span>'
            : '<span class="f2b-history-action is-save">сохранено</span>';
        return `<tr data-title="${esc(h.jail)}">
                <td class="f2b-mono" data-label="Когда">${esc(f2bFmtDate(h.created_at))}</td>
                <td data-label="Кто">${esc(h.username || '—')}</td>
                <td class="f2b-jail-name f2b-hide-mobile">${esc(h.jail)}</td>
                <td data-label="Действие">${action}</td>
                <td class="f2b-history-changes" data-label="Изменения">${esc(f2bHistorySummary(h))}</td>
            </tr>`;
    }).join('');
}

function f2bShowHistory(nodeId) {
    const node = f2bFindRuleNode(nodeId);
    if (!node) return;
    const title = document.getElementById('f2b-history-title');
    if (title) title.textContent = `История · ${node.node_name}`;
    const tbody = document.getElementById('f2b-history-tbody');
    if (tbody) tbody.innerHTML = '<tr><td colspan="5" class="text-center">Загрузка…</td></tr>';
    f2bModalSet('f2b-history-modal', true);
    f2bFetch({ action: 'history', node_id: Number(nodeId), limit: 100 })
        .then((data) => f2bRenderHistory(data.items || []))
        .catch((e) => {
            if (tbody) {
                tbody.innerHTML = `<tr><td colspan="5" class="text-center">Не удалось загрузить: ${esc(e.message)}</td></tr>`;
            }
        });
}

function f2bCloseHistory() {
    f2bModalSet('f2b-history-modal', false);
}

function switchFail2banTab(tab) {
    f2bCurrentTab = tab;
    document.querySelectorAll('.tab-btn').forEach((btn) => {
        btn.classList.toggle('active', btn.dataset.tab === tab);
    });
    document.getElementById('f2b-overview-tab')?.classList.toggle('active', tab === 'overview');
    document.getElementById('f2b-bans-tab')?.classList.toggle('active', tab === 'bans');
    document.getElementById('f2b-chart-tab')?.classList.toggle('active', tab === 'chart');
    document.getElementById('f2b-rules-tab')?.classList.toggle('active', tab === 'rules');
    if (tab === 'bans') loadFail2banBans().catch((e) => console.error(e));
    if (tab === 'chart') loadFail2banSeries().catch((e) => console.error(e));
    if (tab === 'rules') loadFail2banRules().catch((e) => console.error(e));
}

function reloadFail2ban() {
    loadFail2banSummary().catch((e) => console.error(e));
    loadFail2banJails().catch((e) => console.error(e));
    if (f2bCurrentTab === 'bans') loadFail2banBans().catch((e) => console.error(e));
    if (f2bCurrentTab === 'chart') loadFail2banSeries().catch((e) => console.error(e));
    if (f2bCurrentTab === 'rules') loadFail2banRules().catch((e) => console.error(e));
}

/* Модалки закрываются по Esc и тапом по затемнению — на телефоне тянуться
 * к крестику в углу неудобно, а шторка занимает почти весь экран. */
function f2bCloseTopModal() {
    const order = [
        ['f2b-edit-modal', f2bCloseEdit],
        ['f2b-totp-modal', f2bTotpCancel],
        ['f2b-history-modal', f2bCloseHistory],
        ['f2b-diff-modal', f2bCloseDiff],
    ];
    for (const [id, close] of order) {
        const modal = document.getElementById(id);
        if (modal && !modal.hidden) {
            close();
            return true;
        }
    }
    return false;
}

document.addEventListener('keydown', (e) => {
    if (e.key !== 'Escape') return;
    if (f2bCloseTopModal()) e.preventDefault();
});

document.addEventListener('DOMContentLoaded', () => {
    loadFail2banSummary().catch((e) => console.error(e));
    loadFail2banJails().catch((e) => console.error(e));
    document.querySelectorAll('.f2b-modal').forEach((modal) => {
        modal.addEventListener('click', (e) => {
            if (e.target === modal) f2bCloseTopModal();
        });
    });
    f2bRefreshTimer = setInterval(() => {
        if (document.hidden) return;
        if (f2bCurrentTab === 'overview') {
            loadFail2banSummary().catch(() => {});
            loadFail2banJails().catch(() => {});
        }
    }, 30000);
});

window.addEventListener('beforeunload', () => {
    if (f2bRefreshTimer) clearInterval(f2bRefreshTimer);
});
