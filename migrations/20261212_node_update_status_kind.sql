-- Тип причины сбоя проверки обновлений: 'error' (настоящая ошибка) или
-- 'unsupported' (агент без прав на apt / apt отсутствует — нодой нельзя
-- управлять из панели, это не авария и не должно выглядеть тревогой).

ALTER TABLE node_update_status
    ADD COLUMN last_error_kind VARCHAR(16) NULL;
