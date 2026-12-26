<?php
require_once __DIR__ . '/includes/layout.php';

render_layout_start('Обновления системы', 'updates');
?>
<style>
.updates-page {
    display: flex;
    flex-direction: column;
    gap: 18px;
}
.updates-page .upd-stats {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 14px;
    margin: 0;
}
.updates-page .upd-stat {
    display: flex;
    align-items: center;
    gap: 14px;
    min-width: 0;
    padding: 16px 18px;
    border: 1px solid var(--border-color);
    border-radius: 16px;
    background: var(--bg-card);
    box-shadow: 0 10px 30px rgba(0, 0, 0, 0.22);
}
.updates-page .upd-stat-icon {
    width: 44px;
    height: 44px;
    flex: 0 0 auto;
    border-radius: 13px;
    display: flex;
    align-items: center;
    justify-content: center;
    color: #fff;
}
.updates-page .upd-stat-icon.blue { background: linear-gradient(180deg, #60a5fa, #2563eb); }
.updates-page .upd-stat-icon.red { background: linear-gradient(180deg, #f87171, #dc2626); }
.updates-page .upd-stat-icon.cyan { background: linear-gradient(180deg, #38bdf8, #0284c7); }
.updates-page .upd-stat-icon i { width: 21px; height: 21px; }
.updates-page .upd-stat-content { min-width: 0; flex: 1; }
.updates-page .upd-stat-label {
    margin: 0 0 3px;
    color: var(--text-muted);
    font-size: 11px;
    font-weight: 600;
    letter-spacing: 0.06em;
    text-transform: uppercase;
}
.updates-page .upd-stat-value {
    color: var(--text-primary);
    font-size: 24px;
    font-weight: 700;
    line-height: 1.1;
    letter-spacing: -0.03em;
    overflow: hidden;
    text-overflow: ellipsis;
}
.updates-page #last-check { font-size: 18px; white-space: normal; }
.updates-page .upd-stat-sub {
    margin: 3px 0 0;
    color: var(--text-muted);
    font-size: 12px;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.updates-page .card {
    margin: 0;
    padding: 0;
    overflow: hidden;
    border-radius: 16px;
}
.updates-page .upd-head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 14px;
    flex-wrap: wrap;
    padding: 16px 20px 10px;
}
.updates-page .upd-heading {
    display: flex;
    align-items: center;
    gap: 10px;
    min-width: 0;
    padding-top: 4px;
}
.updates-page .upd-heading i {
    width: 18px;
    height: 18px;
    flex: 0 0 auto;
    color: var(--accent);
}
.updates-page .upd-heading h2 {
    margin: 0;
    color: var(--text-primary);
    font-size: 15px;
    font-weight: 600;
    line-height: 1.3;
}
.updates-page .upd-head-actions {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    flex-wrap: wrap;
    gap: 8px;
    min-width: 0;
}
.updates-page button {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
    flex: 0 0 auto;
    width: auto;
    height: 34px;
    margin: 0;
    padding: 0 13px;
    border-radius: 10px;
    font-size: 13px;
    font-weight: 500;
    line-height: 1;
    white-space: nowrap;
}
.updates-page button i { width: 15px; height: 15px; }
.updates-page button:disabled { opacity: 0.45; cursor: not-allowed; box-shadow: none; }
.updates-page .btn-outline {
    border: 1px solid var(--border-color);
    background: rgba(255, 255, 255, 0.025);
}
.updates-page .btn-outline:hover { border-color: var(--accent); color: #fff; }

.updates-page .upd-sub {
    margin: 0;
    padding: 0 20px 14px;
    color: var(--text-muted);
    font-size: 12.5px;
    line-height: 1.45;
    white-space: normal;
    overflow: visible;
    text-overflow: clip;
}
.updates-page .upd-auto-card { padding: 14px 18px; }
.updates-page .upd-auto-main {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px 20px;
    flex-wrap: wrap;
}
.updates-page .upd-auto-info {
    display: flex;
    align-items: center;
    gap: 12px;
    flex: 1 1 280px;
    min-width: 0;
}
.updates-page .upd-auto-icon {
    display: flex;
    align-items: center;
    justify-content: center;
    flex: 0 0 auto;
    width: 38px;
    height: 38px;
    border: 1px solid rgba(59, 130, 246, 0.2);
    border-radius: 11px;
    background: rgba(59, 130, 246, 0.12);
    color: var(--accent);
}
.updates-page .upd-auto-icon i { width: 18px; height: 18px; }
.updates-page .upd-auto-text { min-width: 0; }
.updates-page .upd-auto-text h2 {
    margin: 0;
    color: var(--text-primary);
    font-size: 14px;
    font-weight: 600;
    line-height: 1.3;
}
.updates-page .upd-auto-meta {
    margin: 3px 0 0;
    color: var(--text-muted);
    font-size: 12px;
    line-height: 1.4;
    white-space: normal;
}
.updates-page .upd-auto-controls {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px 14px;
}
.updates-page .upd-switch {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    color: var(--text-primary);
    font-size: 13px;
    white-space: nowrap;
    cursor: pointer;
    user-select: none;
}
.updates-page .upd-switch input {
    position: absolute;
    opacity: 0;
    width: 0;
    height: 0;
}
.updates-page .upd-switch-ui {
    position: relative;
    flex: 0 0 auto;
    width: 34px;
    height: 20px;
    border: 1px solid var(--border-color);
    border-radius: 999px;
    background: rgba(148, 163, 184, 0.25);
    transition: background 0.15s, border-color 0.15s;
}
.updates-page .upd-switch-ui::after {
    content: '';
    position: absolute;
    top: 2px;
    left: 2px;
    width: 14px;
    height: 14px;
    border-radius: 50%;
    background: #cbd5e1;
    transition: transform 0.15s, background 0.15s;
}
.updates-page .upd-switch input:checked + .upd-switch-ui {
    border-color: rgba(96, 165, 250, 0.7);
    background: rgba(37, 99, 235, 0.85);
}
.updates-page .upd-switch input:checked + .upd-switch-ui::after {
    transform: translateX(14px);
    background: #fff;
}
.updates-page .upd-switch input:focus-visible + .upd-switch-ui {
    box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.25);
}
.updates-page .upd-field {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    color: var(--text-primary);
    font-size: 13px;
    white-space: nowrap;
}
.updates-page .upd-field .upd-time-select {
    width: 96px;
    min-width: 96px;
    height: 34px;
    margin: 0;
    padding: 0 30px 0 10px;
    font-size: 13px;
    color: var(--text-primary);
    color-scheme: dark;
    background-color: rgba(0, 0, 0, 0.28);
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='14' height='14' viewBox='0 0 24 24' fill='none' stroke='%2394a3b8' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='6 9 12 15 18 9'/%3E%3C/svg%3E");
    background-repeat: no-repeat;
    background-position: right 9px center;
    -webkit-appearance: none;
    appearance: none;
    cursor: pointer;
}
.updates-page .upd-field .upd-time-select:focus {
    border-color: var(--accent);
    outline: none;
    box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.18);
}
.updates-page .upd-field .upd-time-select option {
    padding: 6px 10px;
    background-color: #18181c;
    color: var(--text-primary);
}
.updates-page .upd-check {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    color: var(--text-primary);
    font-size: 13px;
    white-space: nowrap;
    cursor: pointer;
}
.updates-page .upd-check input[type="checkbox"] {
    width: 16px;
    height: 16px;
    margin: 0;
    accent-color: var(--accent);
}
.updates-page .upd-toolbar {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px;
    padding: 0 20px 14px;
}
.updates-page .upd-toolbar .compact-search {
    flex: 1 1 240px;
    min-width: 180px;
    max-width: none;
    margin: 0;
}
.updates-page .upd-toolbar .compact-search input {
    width: 100%;
    height: 34px;
    margin: 0;
    padding: 0 12px;
    font-size: 13px;
}
.updates-page .upd-toolbar select {
    width: auto;
    min-width: 160px;
    max-width: 230px;
    height: 34px;
    margin: 0;
    padding: 0 10px;
    font-size: 13px;
}

.updates-page .table-container {
    margin: 0;
    border: 0;
    border-top: 1px solid var(--border-color);
    border-radius: 0;
    background: transparent;
    box-shadow: none;
    overflow-x: auto;
}
.updates-page .table-container table {
    width: 100%;
    margin: 0;
    border-collapse: collapse;
}
.updates-page .table-container thead th {
    padding: 10px 14px;
    background: rgba(18, 18, 20, 0.55);
    font-size: 11px;
}
.updates-page .table-container tbody td {
    padding: 10px 14px;
    vertical-align: middle;
}
.updates-page .table-container tbody tr:last-child td { border-bottom: 0; }

.updates-page .updates-warnings {
    display: flex;
    flex-direction: column;
    gap: 8px;
    margin: 0 20px 14px;
}
.updates-page .updates-warnings[hidden] { display: none; }
.updates-page .updates-warning,
.updates-page .updates-note {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    padding: 9px 12px;
    border-radius: 10px;
    font-size: 12.5px;
    line-height: 1.4;
}
.updates-page .updates-warning {
    border: 1px solid rgba(251, 191, 36, 0.45);
    background: rgba(251, 191, 36, 0.08);
    color: #fbbf24;
}
.updates-page .updates-note {
    border: 1px solid var(--border-color);
    background: rgba(148, 163, 184, 0.08);
    color: var(--text-secondary);
}
.updates-page .updates-warning i,
.updates-page .updates-note i {
    width: 16px;
    height: 16px;
    flex: 0 0 auto;
    margin-top: 2px;
}
.updates-page .updates-warning > span,
.updates-page .updates-note > span {
    min-width: 0;
    overflow-wrap: anywhere;
}

@media (max-width: 900px) {
    .updates-page .upd-stats { grid-template-columns: 1fr; }
}
@media (max-width: 680px) {
    .updates-page { gap: 14px; }
    .updates-page .upd-head { padding: 14px 14px 8px; }
    .updates-page .upd-head-actions { width: 100%; justify-content: flex-start; }
    .updates-page .upd-auto-card { padding: 14px; }
    .updates-page .upd-auto-main { align-items: flex-start; }
    .updates-page .upd-auto-controls { width: 100%; }
    .updates-page .upd-sub,
    .updates-page .upd-toolbar { padding-left: 14px; padding-right: 14px; }
    .updates-page .upd-toolbar select,
    .updates-page .upd-field .upd-time-select { flex: 1 1 140px; max-width: none; }
    .updates-page .upd-toolbar .compact-search { flex: 1 1 100%; min-width: 0; }
    .updates-page .updates-warnings { margin-left: 14px; margin-right: 14px; }
}
</style>

<div class="updates-page">
    <div class="upd-stats">
        <div class="upd-stat">
            <div class="upd-stat-icon blue"><i data-lucide="package"></i></div>
            <div class="upd-stat-content">
                <p class="upd-stat-label">Доступно</p>
                <div class="upd-stat-value" id="updates-count">—</div>
                <p class="upd-stat-sub">пакетов</p>
            </div>
        </div>
        <div class="upd-stat">
            <div class="upd-stat-icon red"><i data-lucide="shield-alert"></i></div>
            <div class="upd-stat-content">
                <p class="upd-stat-label">Критические</p>
                <div class="upd-stat-value" id="security-updates-count">—</div>
                <p class="upd-stat-sub">security</p>
            </div>
        </div>
        <div class="upd-stat">
            <div class="upd-stat-icon cyan"><i data-lucide="clock"></i></div>
            <div class="upd-stat-content">
                <p class="upd-stat-label">Проверка</p>
                <div class="upd-stat-value" id="last-check">—</div>
                <p class="upd-stat-sub">последний запуск</p>
            </div>
        </div>
    </div>

    <div class="card upd-auto-card">
        <div class="upd-auto-main">
            <div class="upd-auto-info">
                <div class="upd-auto-icon"><i data-lucide="clock"></i></div>
                <div class="upd-auto-text">
                    <h2>Автообновления пакетов</h2>
                    <p class="upd-auto-meta" id="auto-updates-meta">Загрузка...</p>
                </div>
            </div>
            <div class="upd-auto-controls">
                <label class="upd-switch">
                    <input type="checkbox" id="auto-updates-enabled">
                    <span class="upd-switch-ui"></span>
                    <span>Включено</span>
                </label>
                <label class="upd-field">
                    Время
                    <select id="auto-updates-time" class="upd-time-select" title="Время ежедневного запуска">
<?php for ($mins = 0; $mins < 24 * 60; $mins += 15): ?>
                        <option value="<?= sprintf('%02d:%02d', intdiv($mins, 60), $mins % 60) ?>"<?= $mins === 240 ? ' selected' : '' ?>><?= sprintf('%02d:%02d', intdiv($mins, 60), $mins % 60) ?></option>
<?php endfor; ?>
                    </select>
                </label>
                <label class="upd-check">
                    <input type="checkbox" id="auto-updates-security-only"> Только security
                </label>
                <button class="primary" type="button" id="auto-updates-save">
                    <i data-lucide="save"></i> Сохранить
                </button>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="upd-head">
            <div class="upd-heading">
                <i data-lucide="bot"></i>
                <h2>Агенты HostMonitor</h2>
            </div>
            <div class="upd-head-actions">
                <button class="btn-outline" type="button" id="agent-check-btn" onclick="checkAgentUpdates()">
                    <i data-lucide="search"></i> Проверить агенты
                </button>
                <button class="primary" type="button" id="agent-apply-btn" onclick="applyAgentUpdates()">
                    <i data-lucide="download"></i> Обновить устаревшие
                </button>
            </div>
        </div>
        <p class="upd-sub" id="agent-desired-label">Целевая версия: —</p>
        <div class="table-container">
            <table>
                <thead>
                    <tr>
                        <th>Нода</th>
                        <th>Статус</th>
                        <th>Версия</th>
                        <th>Commit</th>
                        <th>Remote</th>
                        <th>Обновление</th>
                    </tr>
                </thead>
                <tbody id="agent-updates-tbody">
                    <tr><td colspan="6" class="text-center">Загрузка...</td></tr>
                </tbody>
            </table>
        </div>
    </div>

    <div class="card">
        <div class="upd-head">
            <div class="upd-heading">
                <i data-lucide="package"></i>
                <h2>Доступные обновления пакетов</h2>
            </div>
            <div class="upd-head-actions">
                <button class="primary" type="button" onclick="checkUpdates()">
                    <i data-lucide="refresh-cw"></i> Проверить обновления
                </button>
                <button class="btn-outline" type="button" onclick="installUpdates()" id="install-btn" disabled>
                    <i data-lucide="download"></i> Установить выбранные
                </button>
            </div>
        </div>
        <div class="upd-toolbar">
            <select id="nodeFilter" class="compact-select">
                <option value="">Все ноды</option>
            </select>
            <select id="priorityFilter" class="compact-select">
                <option value="">Все приоритеты</option>
                <option value="security">Критические</option>
                <option value="important">Важные</option>
                <option value="normal">Обычные</option>
            </select>
            <div class="compact-search">
                <input type="text" id="updates-search" placeholder="Поиск пакета...">
            </div>
        </div>
        <div id="updates-warnings" class="updates-warnings" hidden></div>
        <div class="table-container">
            <table>
                <thead>
                    <tr>
                        <th style="width: 40px;"><input type="checkbox" id="select-all-updates" title="Выбрать все"></th>
                        <th>Пакет</th>
                        <th>Текущая версия</th>
                        <th>Новая версия</th>
                        <th>Приоритет</th>
                        <th>Нода</th>
                        <th>Статус</th>
                    </tr>
                </thead>
                <tbody id="updates-tbody">
                    <tr><td colspan="7" class="text-center">Нажмите «Проверить обновления» для начала</td></tr>
                </tbody>
            </table>
        </div>
    </div>

    <div class="card">
        <div class="upd-head">
            <div class="upd-heading">
                <i data-lucide="list"></i>
                <h2>Установленные пакеты и версии</h2>
            </div>
            <div class="upd-head-actions">
                <button class="primary" type="button" id="packages-request-btn" onclick="requestPackages()">
                    <i data-lucide="send"></i> Запросить с ноды
                </button>
                <button class="btn-outline" type="button" onclick="loadPackages()">
                    <i data-lucide="refresh-cw"></i> Обновить
                </button>
                <button class="btn-outline" type="button" id="packages-export-btn" onclick="exportPackagesCsv()" disabled>
                    <i data-lucide="download"></i> CSV
                </button>
            </div>
        </div>
        <div class="upd-toolbar">
            <select id="packages-node-filter" class="compact-select">
                <option value="">Выберите ноду</option>
            </select>
            <div class="compact-search">
                <input type="text" id="packages-search" placeholder="Поиск по имени пакета или версии...">
            </div>
        </div>
        <p class="upd-sub" id="packages-meta">Выберите ноду и запросите список установленных пакетов.</p>
        <div id="packages-warning" class="updates-warnings" hidden></div>
        <div class="table-container">
            <table>
                <thead>
                    <tr>
                        <th>Пакет</th>
                        <th>Версия</th>
                        <th>Архитектура</th>
                        <th>Источник</th>
                    </tr>
                </thead>
                <tbody id="packages-tbody">
                    <tr><td colspan="4" class="text-center">Выберите ноду</td></tr>
                </tbody>
            </table>
        </div>
    </div>

    <div class="card">
        <div class="upd-head">
            <div class="upd-heading">
                <i data-lucide="history"></i>
                <h2>История обновлений</h2>
            </div>
        </div>
        <div class="upd-toolbar">
            <select id="history-node-filter" class="compact-select">
                <option value="">Все ноды</option>
            </select>
            <select id="history-status-filter" class="compact-select">
                <option value="">Все результаты</option>
                <option value="success">Успешные</option>
                <option value="failed">Ошибки</option>
            </select>
            <button class="btn-outline" type="button" onclick="loadHistory()">
                <i data-lucide="refresh-cw"></i> Обновить
            </button>
        </div>
        <div class="table-container">
            <table>
                <thead>
                    <tr>
                        <th>Дата</th>
                        <th>Нода</th>
                        <th>Пакет</th>
                        <th>Версия</th>
                        <th>Результат</th>
                        <th>Сообщение</th>
                    </tr>
                </thead>
                <tbody id="updates-history-tbody">
                    <tr><td colspan="6" class="text-center">Нет данных</td></tr>
                </tbody>
            </table>
        </div>
    </div>

    <div class="toast hidden" id="toast"></div>
</div>
<?php
render_layout_end(['/frontend/js/updates.js']);
