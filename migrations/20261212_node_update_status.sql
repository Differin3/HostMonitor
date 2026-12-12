-- Статус последней проверки обновлений по ноде.
-- Причина сбоя проверки (например, apt-get update падает из-за мёртвого
-- стороннего репозитория) раньше терялась: агент присылал пустой список,
-- панель стирала сохранённые обновления и показывала «0 пакетов», как будто
-- нода обновлена. Теперь ошибка хранится здесь и выводится предупреждением.

CREATE TABLE IF NOT EXISTS node_update_status (
    node_id INT NOT NULL PRIMARY KEY,
    last_check DATETIME NULL,
    last_error VARCHAR(500) NULL,
    updates_count INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
