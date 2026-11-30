-- Migration 003: Performance indexes for high-traffic JOINs and filters
-- Run: psql -d inventario_db -f db/migrations/003_indices_performance.sql

BEGIN;

-- bienes: FKs y filtros frecuentes (el JOIN más común en todo el sistema)
CREATE INDEX IF NOT EXISTS idx_bienes_cve_aula ON bienes(cve_aula);
CREATE INDEX IF NOT EXISTS idx_bienes_cve_encargado ON bienes(cve_encargado);
CREATE INDEX IF NOT EXISTS idx_bienes_cve_modelo ON bienes(cve_modelo);
CREATE INDEX IF NOT EXISTS idx_bienes_cve_articulo ON bienes(cve_articulo);
CREATE INDEX IF NOT EXISTS idx_bienes_activo ON bienes(activo);
CREATE INDEX IF NOT EXISTS idx_bienes_estado_prestamo ON bienes(estado_prestamo);

-- prestamos: FKs y filtros más usados
CREATE INDEX IF NOT EXISTS idx_prestamos_cve_bien ON prestamos(cve_bien);
CREATE INDEX IF NOT EXISTS idx_prestamos_cve_persona ON prestamos(cve_persona_solicita);
CREATE INDEX IF NOT EXISTS idx_prestamos_estado ON prestamos(estado_prestamo);
CREATE INDEX IF NOT EXISTS idx_prestamos_no_devueltos ON prestamos(estado_prestamo, fecha_devolucion_real) WHERE fecha_devolucion_real IS NULL;

-- aula: FKs y filtros
CREATE INDEX IF NOT EXISTS idx_aula_cve_profesor ON aula(cve_profesor);
CREATE INDEX IF NOT EXISTS idx_aula_cve_edificio ON aula(cve_edificio);
CREATE INDEX IF NOT EXISTS idx_aula_cve_tipo_aula ON aula(cve_tipo_aula);
CREATE INDEX IF NOT EXISTS idx_aula_cve_adscripcion ON aula(cve_adscripcion);

-- modelos: FK a marcas
CREATE INDEX IF NOT EXISTS idx_modelos_cve_marca ON modelos(cve_marca);

-- articulos: FK a familias
CREATE INDEX IF NOT EXISTS idx_articulos_cve_familia ON articulos(cve_familia);

-- familias_articulos: FK a tipos
CREATE INDEX IF NOT EXISTS idx_familias_cve_tipo ON familias_articulos(cve_tipo);

-- profesor: FK a persona
CREATE INDEX IF NOT EXISTS idx_profesor_cve_persona ON profesor(cve_persona);

-- usuarios: FKs
CREATE INDEX IF NOT EXISTS idx_usuarios_cve_persona ON usuarios(cve_persona);
CREATE INDEX IF NOT EXISTS idx_usuarios_cve_rol ON usuarios(cve_rol);

-- auditoria_detalle: FKs
CREATE INDEX IF NOT EXISTS idx_aud_det_cve_auditoria ON auditoria_detalle(cve_auditoria);
CREATE INDEX IF NOT EXISTS idx_aud_det_cve_bien ON auditoria_detalle(cve_bien);

-- adscripcion_persona: filtro compuesto
CREATE INDEX IF NOT EXISTS idx_adscripcion_persona_activo ON adscripcion_persona(cve_persona, activo);

COMMIT;
