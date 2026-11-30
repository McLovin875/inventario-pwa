ALTER TABLE audit_log ADD COLUMN IF NOT EXISTS modulo VARCHAR(50);
ALTER TABLE audit_log ADD COLUMN IF NOT EXISTS descripcion TEXT;

CREATE OR REPLACE FUNCTION fn_audit_log()
RETURNS TRIGGER AS $$
DECLARE
    _user_id INT;
    _nombre_usuario TEXT;
    _registro_id INT;
    _objeto_nombre TEXT;
    _old_json JSONB := NULL;
    _new_json JSONB := NULL;
BEGIN
    _user_id := NULLIF(current_setting('app.cve_usuario', true), '')::INT;

    SELECT CONCAT(p.nombre, ' ', COALESCE(p.apellido_paterno, ''))
    INTO _nombre_usuario
    FROM usuarios u JOIN persona p ON u.cve_persona = p.cve_persona
    WHERE u.cve_usuario = _user_id;

    _nombre_usuario := COALESCE(_nombre_usuario, 'Sistema');

    IF TG_OP = 'DELETE' THEN
        _registro_id := (row_to_json(OLD)::JSONB ->> TG_ARGV[2])::INT;
        _objeto_nombre := row_to_json(OLD)::JSONB ->> 'nombre';
        _old_json := row_to_json(OLD)::JSONB;
    ELSE
        _registro_id := (row_to_json(NEW)::JSONB ->> TG_ARGV[2])::INT;
        _objeto_nombre := row_to_json(NEW)::JSONB ->> 'nombre';
        _new_json := row_to_json(NEW)::JSONB;
    END IF;
    IF TG_OP = 'UPDATE' THEN
        _old_json := row_to_json(OLD)::JSONB;
    END IF;

    INSERT INTO audit_log (user_id, accion, tabla, registro_id, modulo, descripcion, datos_anteriores, datos_nuevos)
    VALUES (_user_id, TG_OP, TG_TABLE_NAME, _registro_id, TG_ARGV[0],
        _nombre_usuario || ' ' ||
        CASE TG_OP WHEN 'INSERT' THEN 'registró' WHEN 'UPDATE' THEN 'modificó' WHEN 'DELETE' THEN 'eliminó' END
        || ' ' || TG_ARGV[1] || ' ' ||
        COALESCE('"' || _objeto_nombre || '"', 'ID ' || _registro_id),
        _old_json, _new_json);
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER trg_audit_bienes AFTER INSERT OR UPDATE OR DELETE ON bienes FOR EACH ROW EXECUTE FUNCTION fn_audit_log('INVENTARIO', 'Bien', 'cve_bien');
CREATE TRIGGER trg_audit_prestamos AFTER INSERT OR UPDATE OR DELETE ON prestamos FOR EACH ROW EXECUTE FUNCTION fn_audit_log('PRESTAMOS', 'Préstamo', 'cve_prestamo');
CREATE TRIGGER trg_audit_aula AFTER INSERT OR UPDATE OR DELETE ON aula FOR EACH ROW EXECUTE FUNCTION fn_audit_log('AULAS', 'Aula', 'cve_aula');
CREATE TRIGGER trg_audit_usuarios AFTER INSERT OR UPDATE OR DELETE ON usuarios FOR EACH ROW EXECUTE FUNCTION fn_audit_log('USUARIOS', 'Usuario', 'cve_usuario');
CREATE TRIGGER trg_audit_auditorias AFTER INSERT OR UPDATE OR DELETE ON auditorias FOR EACH ROW EXECUTE FUNCTION fn_audit_log('AUDITORIAS', 'Auditoría', 'cve_auditoria');
CREATE TRIGGER trg_audit_marcas AFTER INSERT OR UPDATE OR DELETE ON marcas FOR EACH ROW EXECUTE FUNCTION fn_audit_log('CATALOGOS', 'Marca', 'cve_marca');
CREATE TRIGGER trg_audit_modelos AFTER INSERT OR UPDATE OR DELETE ON modelos FOR EACH ROW EXECUTE FUNCTION fn_audit_log('CATALOGOS', 'Modelo', 'cve_modelo');

-- Triggers adicionales para tablas sin cobertura
CREATE TRIGGER trg_audit_persona AFTER INSERT OR UPDATE OR DELETE ON persona FOR EACH ROW EXECUTE FUNCTION fn_audit_log('PERSONAS', 'Persona', 'cve_persona');
CREATE TRIGGER trg_audit_profesor AFTER INSERT OR UPDATE OR DELETE ON profesor FOR EACH ROW EXECUTE FUNCTION fn_audit_log('PERSONAS', 'Profesor', 'cve_profesor');
CREATE TRIGGER trg_audit_alumnos AFTER INSERT OR UPDATE OR DELETE ON alumnos FOR EACH ROW EXECUTE FUNCTION fn_audit_log('PERSONAS', 'Alumno', 'cve_alumno');
CREATE TRIGGER trg_audit_auditoria_detalle AFTER INSERT OR UPDATE OR DELETE ON auditoria_detalle FOR EACH ROW EXECUTE FUNCTION fn_audit_log('AUDITORIAS', 'Detalle Auditoría', 'cve_auditoria_det');
CREATE TRIGGER trg_audit_adscripcion_persona AFTER INSERT OR UPDATE OR DELETE ON adscripcion_persona FOR EACH ROW EXECUTE FUNCTION fn_audit_log('ADSCRIPCIONES', 'Adscripción-Persona', 'cve_adscripcion_persona');
CREATE TRIGGER trg_audit_edificio AFTER INSERT OR UPDATE OR DELETE ON edificio FOR EACH ROW EXECUTE FUNCTION fn_audit_log('CATALOGOS', 'Edificio', 'cve_edificio');
CREATE TRIGGER trg_audit_adscripcion AFTER INSERT OR UPDATE OR DELETE ON adscripcion FOR EACH ROW EXECUTE FUNCTION fn_audit_log('CATALOGOS', 'Adscripción', 'cve_adscripcion');
CREATE TRIGGER trg_audit_roles AFTER INSERT OR UPDATE OR DELETE ON roles FOR EACH ROW EXECUTE FUNCTION fn_audit_log('CATALOGOS', 'Rol', 'cve_rol');
CREATE TRIGGER trg_audit_tipos_bien AFTER INSERT OR UPDATE OR DELETE ON tipos_bien FOR EACH ROW EXECUTE FUNCTION fn_audit_log('CATALOGOS', 'Tipo Bien', 'cve_tipo');
CREATE TRIGGER trg_audit_familias_articulos AFTER INSERT OR UPDATE OR DELETE ON familias_articulos FOR EACH ROW EXECUTE FUNCTION fn_audit_log('CATALOGOS', 'Familia Artículo', 'cve_familia');
CREATE TRIGGER trg_audit_articulos AFTER INSERT OR UPDATE OR DELETE ON articulos FOR EACH ROW EXECUTE FUNCTION fn_audit_log('CATALOGOS', 'Artículo', 'cve_articulo');
CREATE TRIGGER trg_audit_tipo_aula AFTER INSERT OR UPDATE OR DELETE ON tipo_aula FOR EACH ROW EXECUTE FUNCTION fn_audit_log('CATALOGOS', 'Tipo Aula', 'cve_tipo_aula');
CREATE TRIGGER trg_audit_motivo_mov AFTER INSERT OR UPDATE OR DELETE ON motivo_de_movimiento FOR EACH ROW EXECUTE FUNCTION fn_audit_log('CATALOGOS', 'Motivo', 'cve_motivo');
