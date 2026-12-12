<?php
require_once __DIR__ . '/includes/layout.php';

render_layout_start('Fail2ban', 'fail2ban', '<button class="secondary" onclick="reloadFail2ban()"><i data-lucide="refresh-cw"></i> Обновить</button>');
?>

<style>
.f2b-nodes { display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 12px; margin-top: 16px; }
.f2b-node-card { background: var(--bg-secondary, #1a1a1a); border: 1px solid var(--border-color, #2a2a2a); border-radius: 12px; padding: 14px 16px; }
.f2b-node-card[data-status="active"] { border-color: rgba(52, 211, 153, .45); }
.f2b-node-card[data-status="error"] { border-color: rgba(248, 113, 113, .45); }
.f2b-node-card[data-status="off"] { opacity: .7; }
.f2b-node-card[data-status="unknown"] { opacity: .55; border-style: dashed; }
.f2b-node-head { display: flex; align-items: center; gap: 8px; margin-bottom: 8px; }
.f2b-dot { width: 9px; height: 9px; border-radius: 50%; background: #6b7280; flex-shrink: 0; }
.f2b-node-card[data-status="active"] .f2b-dot { background: #34d399; box-shadow: 0 0 8px rgba(52, 211, 153, .7); }
.f2b-node-card[data-status="error"] .f2b-dot { background: #f87171; }
.f2b-node-card[data-status="off"] .f2b-dot { background: #fbbf24; }
.f2b-node-name { font-weight: 600; font-size: 14px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.f2b-badge { margin-left: auto; font-size: 11px; color: var(--text-secondary, #999); border: 1px solid var(--border-color, #2a2a2a); border-radius: 6px; padding: 1px 6px; white-space: nowrap; }
.f2b-node-meta { font-size: 13px; color: var(--text-secondary, #999); display: flex; gap: 12px; }
.f2b-node-sub { margin-top: 6px; font-size: 11px; color: var(--text-muted, #666); }
.f2b-node-error { margin-top: 6px; font-size: 11px; color: #f87171; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.f2b-mono { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 12px; }
.f2b-badge-active { color: #34d399; }
.f2b-badge-expired { color: var(--text-secondary, #999); }
.f2b-chart-wrap { position: relative; height: 360px; margin-top: 16px; }

.f2b-jails-table { font-size: 13px; }
.f2b-jails-table th { white-space: nowrap; }
.f2b-jails-table td { padding-top: 10px; padding-bottom: 10px; vertical-align: middle; }
.f2b-node-cell { font-weight: 600; white-space: nowrap; border-right: 1px solid var(--border-color, #2a2a2a); }
.f2b-jail-name { white-space: nowrap; }
.f2b-count { white-space: nowrap; font-variant-numeric: tabular-nums; }
.f2b-count-val { display: inline-block; white-space: nowrap; }
.f2b-count-now { font-weight: 600; }
.f2b-count-now.is-hot { color: #f87171; }
.f2b-total { color: var(--text-secondary, #999); font-size: 12px; margin-left: 4px; }
.f2b-policy { white-space: nowrap; color: var(--text-secondary, #999); }
.f2b-log { max-width: 280px; }
.f2b-log-main { display: inline-block; max-width: 210px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; vertical-align: bottom; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 12px; }
.f2b-pill { display: inline-block; font-size: 11px; line-height: 16px; padding: 0 6px; border-radius: 6px; background: rgba(148, 163, 184, .15); color: var(--text-secondary, #999); vertical-align: bottom; }
.f2b-actions { white-space: nowrap; text-align: right; }
.f2b-action-btn { font-size: 12px; padding: 4px 10px; }
.f2b-pending { font-size: 12px; color: #fbbf24; white-space: nowrap; }

/* Модалки: колонка «шапка — прокручиваемое тело — футер». На телефоне
 * коробка превращается в bottom-sheet, поэтому у тела обязателен
 * собственный скролл: иначе при открытой клавиатуре футер уезжает за экран. */
.f2b-modal { position: fixed; inset: 0; z-index: 1000; background: rgba(0, 0, 0, .55); backdrop-filter: blur(8px); -webkit-backdrop-filter: blur(8px); display: flex; align-items: center; justify-content: center; padding: 16px; }
.f2b-modal[hidden] { display: none; }
body.f2b-modal-open { overflow: hidden; }
/* Плотнее карточек: сквозь rgba(--bg-card) видно текст страницы, а под
 * модалкой он ещё и не размыт. */
.f2b-modal-box { background: var(--glass-strong, rgba(16, 16, 18, .92)); backdrop-filter: blur(18px); -webkit-backdrop-filter: blur(18px); border: 1px solid var(--border-color, #2a2a2a); border-radius: 12px; padding: 18px 20px; width: min(420px, calc(100vw - 32px)); max-height: calc(100dvh - 32px); display: flex; flex-direction: column; min-height: 0; }
.f2b-modal-head { display: flex; align-items: center; justify-content: space-between; gap: 10px; margin-bottom: 12px; font-weight: 600; flex: 0 0 auto; }
.f2b-modal-head > span { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.f2b-modal-close { width: 32px; height: 32px; min-width: 32px; margin: 0; padding: 0; display: grid; place-items: center; border-radius: 8px; }
.f2b-modal-body { display: flex; flex-direction: column; gap: 12px; overflow-y: auto; min-height: 0; -webkit-overflow-scrolling: touch; overscroll-behavior: contain; }
.f2b-modal-foot { display: flex; justify-content: flex-end; gap: 8px; margin-top: 14px; flex: 0 0 auto; }
.f2b-modal-foot > button { margin: 0; }
.f2b-edit-grid { display: grid; gap: 12px; }
/* Глобальный style.css задаёт label { display:flex; flex-direction:column },
 * поэтому направление и выравнивание нужно перебить явно. */
.f2b-field { display: flex; flex-direction: row; align-items: center; justify-content: space-between; gap: 12px; font-size: 13px; color: var(--text-secondary, #999); }
/* display:flex у .f2b-field перебивает UA-правило [hidden], поэтому поля
 * «джейл»/«нода» оставались видимыми в режиме правки. */
.f2b-field[hidden] { display: none; }
.f2b-field-label { flex: 1 1 auto; min-width: 0; }
.f2b-field > input, .f2b-field > select { flex: 0 0 auto; width: 160px; }
.f2b-field-wide > input { width: 240px; }
.f2b-field-check { flex-direction: row; justify-content: flex-start; gap: 10px; color: var(--text-primary, #e5e7eb); cursor: pointer; }
.f2b-field-check > input { flex: 0 0 auto; width: auto; }
.f2b-form-error { padding: 8px 10px; border-radius: 8px; border: 1px solid rgba(248, 113, 113, .45); background: rgba(248, 113, 113, .1); color: #fca5a5; font-size: 13px; }
.f2b-form-error[hidden] { display: none; }
.f2b-edit-danger { margin-top: 2px; padding-top: 12px; border-top: 1px dashed var(--border-color, #2a2a2a); }
.f2b-edit-danger button { width: 100%; margin: 0; color: #f87171; border-color: rgba(248, 113, 113, .35); }
#f2b-diff-body { flex: 1 1 auto; min-height: 120px; }
.f2b-drift-banner { display: flex; align-items: center; gap: 10px; margin-top: 16px; padding: 10px 14px; border-radius: 10px; border: 1px solid rgba(251, 191, 36, .45); background: rgba(251, 191, 36, .08); color: #fbbf24; font-size: 13px; }
.f2b-drift-banner[hidden] { display: none; }
.f2b-drift-banner button { margin-left: auto; }
.f2b-managed-card { margin-top: 16px; }
.f2b-managed-meta { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; font-size: 12px; color: var(--text-secondary, #999); }
.f2b-managed-meta[hidden] { display: none; }
.f2b-managed-meta + .f2b-managed-meta { margin-top: 6px; }
.f2b-managed-status { font-size: 11px; border-radius: 6px; padding: 1px 7px; border: 1px solid transparent; }
.f2b-managed-status.is-ok { color: #34d399; border-color: rgba(52, 211, 153, .45); }
.f2b-managed-status.is-drift { color: #fbbf24; border-color: rgba(251, 191, 36, .45); }
.f2b-managed-status.is-missing { color: var(--text-secondary, #999); border-color: var(--border-color, #2a2a2a); }
.f2b-managed-actions { display: flex; gap: 8px; }
.f2b-managed-table { margin-top: 12px; }
.f2b-rule-state { font-size: 12px; white-space: nowrap; }
.f2b-rule-state.is-managed { color: #34d399; }
.f2b-rule-state.is-inherit { color: var(--text-secondary, #999); }
.f2b-rule-state.is-off { color: #fbbf24; }
.f2b-diff { max-height: 58vh; overflow: auto; background: #0d0d0d; border: 1px solid var(--border-color, #2a2a2a); border-radius: 8px; padding: 10px 12px; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 12px; line-height: 1.5; white-space: pre; }
.f2b-diff-line.is-add { color: #34d399; }
.f2b-diff-line.is-del { color: #f87171; }
.f2b-diff-line.is-same { color: #6b7280; }
.f2b-diff-empty { color: var(--text-secondary, #999); font-size: 13px; }
.f2b-managed-error { margin-top: 8px; font-size: 12px; color: #f87171; }
.f2b-history-changes { font-size: 12px; color: var(--text-secondary, #999); }
.f2b-history-action { font-size: 12px; white-space: nowrap; }
.f2b-history-action.is-save { color: #34d399; }
.f2b-history-action.is-delete { color: #f87171; }

/* ============================================================
 * Мобильная раскладка (≤ 820px, тот же breakpoint, что в mobile.css).
 *
 * Таблица правил на телефоне нечитаема: восемь колонок уезжают в
 * горизонтальный скролл, а кнопки «Изменить»/«Снять» оказываются за
 * правым краем — до них ещё нужно доскроллить и попасть пальцем.
 * Поэтому таблицы с классом .f2b-cards превращаются в карточки:
 * заголовок строки — из data-title, подпись поля — из data-label.
 * ============================================================ */
@media (max-width: 820px) {

    /* ——— Вкладки: помещаются по ширине, без горизонтального скролла ——— */
    .f2b-tabs { overflow-x: visible; }
    .f2b-tabs .tab-btn { flex: 1 1 0; min-width: 0; justify-content: center; gap: 6px; padding: 10px 6px; }

    /* ——— KPI: 2×2 вместо четырёх во всю ширину ——— */
    .stats-grid.f2b-stats { grid-template-columns: repeat(2, minmax(0, 1fr)) !important; gap: 10px; }
    .stats-grid.f2b-stats .stat-card { padding: 12px; gap: 10px; border-radius: 12px; }
    .stats-grid.f2b-stats .stat-card-icon { width: 34px; height: 34px; border-radius: 10px; }
    .stats-grid.f2b-stats .stat-card-icon i,
    .stats-grid.f2b-stats .stat-card-icon svg { width: 18px; height: 18px; }
    .stats-grid.f2b-stats .stat-card h3 { font-size: 12px; }
    .stats-grid.f2b-stats .stat-value { font-size: 20px; }
    .stats-grid.f2b-stats .stat-subtitle { font-size: 11px; }

    /* ——— Таблицы → карточки ——— */
    /* min-width: 0 важен: mobile.css растягивает любую таблицу до 560px,
     * и без сброса карточки всё равно уезжали бы за экран. */
    table.f2b-cards { display: block; width: 100%; min-width: 0 !important; }
    .f2b-cards thead { display: none; }
    .f2b-cards tbody { display: block; width: 100%; }
    .f2b-cards tr {
        display: block;
        position: relative;
        margin: 0 0 10px;
        padding: 10px 12px;
        border: 1px solid var(--border-color, #2a2a2a);
        border-radius: 12px;
        background: rgba(255, 255, 255, .02);
    }
    .f2b-cards tr:last-child { margin-bottom: 0; }
    .f2b-cards tr[data-title]::before {
        content: attr(data-title);
        display: block;
        margin: -2px 0 8px;
        padding-bottom: 8px;
        border-bottom: 1px solid var(--border-color, #2a2a2a);
        font-size: 14px;
        font-weight: 600;
        white-space: normal;
        overflow-wrap: anywhere;
    }
    .f2b-cards td {
        display: flex;
        align-items: baseline;
        justify-content: space-between;
        gap: 12px;
        padding: 3px 0 !important;
        border: 0 !important;
        white-space: normal !important;
        text-align: right;
        font-size: 13px;
    }
    .f2b-cards td::before {
        content: attr(data-label);
        flex: 0 0 auto;
        font-size: 12px;
        font-weight: 500;
        color: var(--text-muted, #8b93a1);
        text-align: left;
    }
    .f2b-cards td:not([data-label])::before { content: none; }
    /* Имя ноды в углу карточки: заголовок строки — джейл, а нода нужна как
     * контекст, но дублировать её заголовком у каждого джейла слишком шумно. */
    .f2b-cards tr[data-node]::before { padding-right: 45%; }
    .f2b-cards tr[data-node]::after {
        content: attr(data-node);
        position: absolute;
        top: 11px;
        right: 12px;
        max-width: 45%;
        font-size: 11.5px;
        line-height: 18px;
        color: var(--text-muted, #8b93a1);
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }
    .f2b-cards td[colspan] { display: block; text-align: center; color: var(--text-secondary, #999); }
    .f2b-cards td.f2b-node-cell { display: none; }
    .f2b-cards td.f2b-hide-mobile { display: none; }
    .f2b-cards td.f2b-actions {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        margin-top: 10px;
        padding-top: 10px !important;
        border-top: 1px solid var(--border-color, #2a2a2a) !important;
        text-align: left;
    }
    .f2b-cards td.f2b-actions > button { flex: 1 1 0; min-width: 0; margin: 0; }
    .f2b-cards td.f2b-actions > .f2b-pending { flex: 1 1 100%; text-align: left; }
    .f2b-cards .f2b-log-main { max-width: none; white-space: normal; overflow-wrap: anywhere; }
    .f2b-cards .f2b-policy { white-space: normal; }
    .f2b-cards .f2b-jail-name { white-space: normal; }
    .f2b-cards .f2b-history-changes { overflow-wrap: anywhere; }

    /* ——— Кнопки в шапках карточек: во всю ширину ——— */
    .f2b-managed-actions { flex-wrap: wrap; }
    .f2b-managed-actions > button,
    .f2b-managed-actions > .sort-control { flex: 1 1 100%; width: 100%; margin: 0; }

    /* ——— Дрейф-баннер: текст переносится, кнопка снизу ——— */
    .f2b-drift-banner { flex-wrap: wrap; align-items: flex-start; }
    .f2b-drift-banner button { width: 100%; margin-left: 0; }

    /* ——— Модалки: bottom-sheet ——— */
    .f2b-modal { align-items: flex-end; padding: 8px; }
    .f2b-modal-box {
        width: 100% !important;
        max-width: 100% !important;
        max-height: 92dvh !important;
        padding: 16px;
        border-radius: 18px 18px 12px 12px;
    }
    .f2b-modal-head { margin-bottom: 10px; font-size: 15px; }
    .f2b-modal-close { width: 40px; height: 40px; min-width: 40px; }
    .f2b-modal-foot { flex-direction: column; margin-top: 12px; }
    .f2b-modal-foot > button { width: 100%; min-height: 44px; }

    /* ——— Поля формы: подпись над полем, контрол на всю ширину ——— */
    .f2b-field { flex-direction: column; align-items: stretch; gap: 6px; font-size: 12.5px; }
    .f2b-field > input, .f2b-field > select,
    .f2b-field-wide > input { width: 100%; }
    .f2b-field-check { flex-direction: row; align-items: center; }
    .f2b-field-check > input { width: auto; }
}

@media (max-width: 480px) {
    /* Иконки в табах съедают ширину — на узких экранах оставляем текст. */
    .f2b-tabs .tab-btn i,
    .f2b-tabs .tab-btn svg { display: none; }
    .f2b-tabs .tab-btn { padding: 10px 4px; font-size: 12.5px; }
    .f2b-cards td { font-size: 12.5px; }
    .stats-grid.f2b-stats .stat-card { padding: 10px; }
}
</style>

<div class="tabs f2b-tabs">
    <button type="button" class="tab-btn active" data-tab="overview" onclick="switchFail2banTab('overview')">
        <i data-lucide="shield"></i> Обзор
    </button>
    <button type="button" class="tab-btn" data-tab="bans" onclick="switchFail2banTab('bans')">
        <i data-lucide="ban"></i> Баны
    </button>
    <button type="button" class="tab-btn" data-tab="rules" onclick="switchFail2banTab('rules')">
        <i data-lucide="file-cog"></i> Правила
    </button>
    <button type="button" class="tab-btn" data-tab="chart" onclick="switchFail2banTab('chart')">
        <i data-lucide="activity"></i> График
    </button>
</div>

<div id="f2b-overview-tab" class="tab-content active">
    <div id="f2b-drift-banner" class="f2b-drift-banner" hidden>
        <i data-lucide="alert-triangle"></i>
        <span id="f2b-drift-text">Файл правил на ноде отличается от настроек панели</span>
        <button class="secondary f2b-action-btn" onclick="switchFail2banTab('rules')">Открыть правила</button>
    </div>
    <div class="stats-grid f2b-stats" style="margin-top: 16px;">
        <div class="stat-card">
            <div class="stat-card-icon" style="background: linear-gradient(180deg, #34d399, #059669);"><i data-lucide="shield-check"></i></div>
            <div class="stat-card-content"><h3>Нод с fail2ban</h3><div class="stat-value" id="f2b-stat-nodes">0 / 0</div><p class="stat-subtitle">служба активна</p></div>
        </div>
        <div class="stat-card">
            <div class="stat-card-icon" style="background: linear-gradient(180deg, #f87171, #dc2626);"><i data-lucide="ban"></i></div>
            <div class="stat-card-content"><h3>Активных банов</h3><div class="stat-value" id="f2b-stat-bans">0</div><p class="stat-subtitle">сейчас</p></div>
        </div>
        <div class="stat-card">
            <div class="stat-card-icon" style="background: linear-gradient(180deg, #fbbf24, #d97706);"><i data-lucide="clock"></i></div>
            <div class="stat-card-content"><h3>Банов за 24 часа</h3><div class="stat-value" id="f2b-stat-24h">0</div><p class="stat-subtitle">новые события</p></div>
        </div>
        <div class="stat-card">
            <div class="stat-card-icon" style="background: linear-gradient(180deg, #818cf8, #4f46e5);"><i data-lucide="layers"></i></div>
            <div class="stat-card-content"><h3>Джейлов</h3><div class="stat-value" id="f2b-stat-jails">0</div><p class="stat-subtitle">на всех нодах</p></div>
        </div>
    </div>

    <div id="f2b-nodes" class="f2b-nodes"></div>

    <div class="table-container" style="margin-top: 16px;">
        <table class="f2b-jails-table f2b-cards">
            <thead>
                <tr>
                    <th>Нода</th>
                    <th>Джейл</th>
                    <th title="Сейчас / всего за всё время">Провалы</th>
                    <th title="Сейчас / всего за всё время">Баны</th>
                    <th title="maxretry × findtime → bantime">Политика</th>
                    <th>Логи</th>
                    <th></th>
                </tr>
            </thead>
            <tbody id="f2b-jails-tbody">
                <tr><td colspan="7" class="text-center">Загрузка…</td></tr>
            </tbody>
        </table>
    </div>
</div>

<div id="f2b-bans-tab" class="tab-content">
    <div class="page-controls">
        <div class="sort-control">
            <select id="f2b-node-filter" class="compact-select" onchange="f2bBansPage = 1; loadFail2banBans();">
                <option value="">Все ноды</option>
            </select>
        </div>
        <div class="sort-control">
            <select id="f2b-jail-filter" onchange="f2bBansPage = 1; loadFail2banBans();">
                <option value="">Все джейлы</option>
            </select>
        </div>
        <div class="sort-control">
            <select id="f2b-status-filter" onchange="f2bBansPage = 1; loadFail2banBans();">
                <option value="active" selected>Активные</option>
                <option value="expired">Истёкшие</option>
                <option value="all">Все</option>
            </select>
        </div>
        <div class="search-control">
            <input type="text" id="f2b-bans-search" placeholder="Поиск по IP…" oninput="f2bOnBansSearch()">
        </div>
    </div>

    <div class="table-container" style="margin-top: 16px;">
        <table class="f2b-cards">
            <thead>
                <tr>
                    <th>Нода</th>
                    <th>Джейл</th>
                    <th>IP</th>
                    <th>Статус</th>
                    <th>Забанен</th>
                    <th>Истекает</th>
                    <th>Последний раз виден</th>
                    <th></th>
                </tr>
            </thead>
            <tbody id="f2b-bans-tbody">
                <tr><td colspan="8" class="text-center">Загрузка…</td></tr>
            </tbody>
        </table>
    </div>
    <div class="table-pagination">
        <button id="f2b-bans-prev" onclick="f2bBansPage = Math.max(1, f2bBansPage - 1); loadFail2banBans();">&laquo;</button>
        <span id="f2b-bans-page-info">Стр. 1</span>
        <button id="f2b-bans-next" onclick="f2bBansPage = f2bBansPage + 1; loadFail2banBans();">&raquo;</button>
    </div>
</div>

<div id="f2b-chart-tab" class="tab-content">
    <div class="page-controls">
        <div class="sort-control">
            <select id="f2b-chart-days" onchange="loadFail2banSeries()">
                <option value="1" selected>За сутки (по часам)</option>
                <option value="7">За 7 дней</option>
                <option value="30">За 30 дней</option>
            </select>
        </div>
    </div>
    <div class="card" style="margin-top: 16px;">
        <div class="card-header">
            <div class="card-title"><i data-lucide="activity"></i><span>Баны и разбаны</span></div>
        </div>
        <div class="card-body">
            <div class="f2b-chart-wrap"><canvas id="f2b-chart"></canvas></div>
        </div>
    </div>
</div>

<div id="f2b-rules-tab" class="tab-content">
    <div class="card" style="margin-top: 16px;">
        <div class="card-header">
            <div class="card-title"><i data-lucide="file-cog"></i><span>Управляемый файл</span></div>
            <div class="f2b-managed-actions">
                <div class="sort-control">
                    <select id="f2b-rules-node" class="compact-select" onchange="f2bRenderRules()">
                        <option value="">Все ноды</option>
                    </select>
                </div>
                <button type="button" class="secondary f2b-action-btn" id="f2b-add-rule-btn" onclick="f2bAddRule()">+ Джейл</button>
            </div>
        </div>
        <div class="card-body">
            <div class="f2b-managed-meta">
                <span>Панель перезаписывает <span class="f2b-mono">90-hostmonitor.local</span> целиком: незаданные здесь параметры наследуются из штатных конфигов джейла.</span>
            </div>
            <div id="f2b-rules-hint" class="f2b-managed-meta" hidden></div>
        </div>
    </div>
    <div id="f2b-rules-nodes"></div>
</div>

<div id="f2b-edit-modal" class="f2b-modal" hidden>
    <div class="f2b-modal-box" role="dialog" aria-modal="true" aria-labelledby="f2b-edit-title">
        <div class="f2b-modal-head">
            <span id="f2b-edit-title">Параметры джейла</span>
            <button type="button" class="secondary f2b-modal-close" onclick="f2bCloseEdit()" aria-label="Закрыть">
                <i data-lucide="x"></i>
            </button>
        </div>
        <div class="f2b-modal-body">
            <div id="f2b-edit-error" class="f2b-form-error" hidden></div>
            <div class="f2b-edit-grid">
                <label class="f2b-field" id="f2b-edit-node-wrap" hidden>
                    <span class="f2b-field-label">Нода</span>
                    <select id="f2b-edit-node"></select>
                </label>
                <label class="f2b-field" id="f2b-edit-jail-wrap" hidden>
                    <span class="f2b-field-label">Джейл</span>
                    <input id="f2b-edit-jail" type="text" placeholder="например apache-auth"
                           autocomplete="off" autocapitalize="none" spellcheck="false">
                </label>
                <label class="f2b-field">
                    <span class="f2b-field-label">maxretry</span>
                    <input id="f2b-edit-maxretry" type="number" inputmode="numeric" min="1" max="100" placeholder="по умолчанию">
                </label>
                <label class="f2b-field">
                    <span class="f2b-field-label">findtime, мин</span>
                    <input id="f2b-edit-findtime" type="number" inputmode="numeric" min="1" max="1440" placeholder="по умолчанию">
                </label>
                <label class="f2b-field">
                    <span class="f2b-field-label">bantime, мин</span>
                    <input id="f2b-edit-bantime" type="number" inputmode="numeric" min="1" max="525600" placeholder="по умолчанию">
                </label>
            </div>
            <label class="f2b-field f2b-field-check">
                <input id="f2b-edit-forever" type="checkbox" onchange="f2bSyncForever()">
                <span>бан навсегда</span>
            </label>
            <label class="f2b-field f2b-field-check">
                <input id="f2b-edit-enabled" type="checkbox" checked>
                <span>джейл включён</span>
            </label>
            <label class="f2b-field f2b-field-wide">
                <span class="f2b-field-label">ignoreip</span>
                <input id="f2b-edit-ignoreip" type="text" placeholder="127.0.0.1 10.0.0.0/8"
                       autocomplete="off" autocapitalize="none" spellcheck="false">
            </label>
            <div class="f2b-managed-meta">Файл <span class="f2b-mono">90-hostmonitor.local</span> будет перезаписан целиком — остальные джейлы берут настройки из своих конфигов.</div>
            <div class="f2b-edit-danger" id="f2b-edit-danger" hidden>
                <button type="button" class="secondary" onclick="f2bDeleteFromEdit()">Снять джейл с управления</button>
            </div>
        </div>
        <div class="f2b-modal-foot">
            <button type="button" class="secondary" onclick="f2bCloseEdit()">Отмена</button>
            <button type="button" class="primary" id="f2b-edit-save" onclick="f2bSaveJail()">Сохранить</button>
        </div>
    </div>
</div>

<div id="f2b-totp-modal" class="f2b-modal" hidden>
    <div class="f2b-modal-box" role="dialog" aria-modal="true" aria-labelledby="f2b-totp-title"
         style="width: min(380px, calc(100vw - 32px));">
        <div class="f2b-modal-head">
            <span id="f2b-totp-title">Подтверждение 2FA</span>
            <button type="button" class="secondary f2b-modal-close" onclick="f2bTotpCancel()" aria-label="Закрыть">
                <i data-lucide="x"></i>
            </button>
        </div>
        <div class="f2b-modal-body">
            <label class="f2b-field">
                <span class="f2b-field-label">Код из приложения</span>
                <input id="f2b-totp-code" type="text" inputmode="numeric" maxlength="11" placeholder="6 цифр" autocomplete="one-time-code">
            </label>
            <div class="f2b-managed-meta">Перезапись файла стирает ручные правки, поэтому нужно подтвердить действие кодом 2FA.</div>
        </div>
        <div class="f2b-modal-foot">
            <button type="button" class="secondary" onclick="f2bTotpCancel()">Отмена</button>
            <button type="button" class="primary" id="f2b-totp-submit">Подтвердить</button>
        </div>
    </div>
</div>

<div id="f2b-history-modal" class="f2b-modal" hidden>
    <div class="f2b-modal-box" role="dialog" aria-modal="true" aria-labelledby="f2b-history-title"
         style="width: min(860px, calc(100vw - 32px));">
        <div class="f2b-modal-head">
            <span id="f2b-history-title">История правил</span>
            <button type="button" class="secondary f2b-modal-close" onclick="f2bCloseHistory()" aria-label="Закрыть">
                <i data-lucide="x"></i>
            </button>
        </div>
        <div class="f2b-modal-body">
            <div class="table-container">
                <table class="f2b-jails-table f2b-cards">
                    <thead><tr><th>Когда</th><th>Кто</th><th>Джейл</th><th>Действие</th><th>Изменения</th></tr></thead>
                    <tbody id="f2b-history-tbody">
                        <tr><td colspan="5" class="text-center">Загрузка…</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
        <div class="f2b-modal-foot">
            <button type="button" class="secondary" onclick="f2bCloseHistory()">Закрыть</button>
        </div>
    </div>
</div>

<div id="f2b-diff-modal" class="f2b-modal" hidden>
    <div class="f2b-modal-box" role="dialog" aria-modal="true" aria-labelledby="f2b-diff-title"
         style="width: min(780px, calc(100vw - 32px));">
        <div class="f2b-modal-head">
            <span id="f2b-diff-title">Предпросмотр правил</span>
            <button type="button" class="secondary f2b-modal-close" onclick="f2bCloseDiff()" aria-label="Закрыть">
                <i data-lucide="x"></i>
            </button>
        </div>
        <div id="f2b-diff-body" class="f2b-diff"></div>
        <div class="f2b-modal-foot">
            <button type="button" class="secondary" onclick="f2bCloseDiff()">Закрыть</button>
            <button type="button" class="primary" id="f2b-diff-apply" onclick="f2bApplyFromDiff()">Применить</button>
        </div>
    </div>
</div>

<script>window.F2B_CAN_MANAGE = <?= (($_SESSION['role'] ?? 'admin') === 'admin') ? 'true' : 'false' ?>;</script>
<?php render_layout_end(['/frontend/js/chart.min.js', '/frontend/js/fail2ban.js']); ?>
