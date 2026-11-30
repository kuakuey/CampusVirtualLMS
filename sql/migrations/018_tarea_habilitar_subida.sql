-- Migración 018: Habilitar/deshabilitar subida de archivos en tareas
ALTER TABLE assignments
    ADD COLUMN allow_upload TINYINT(1) NOT NULL DEFAULT 0 AFTER max_score;

-- Conservar el comportamiento actual en tareas ya creadas
UPDATE assignments SET allow_upload = 1;
