-- =============================================================================
-- SEED DE PRUEBA - Módulo Inventario
-- Ejecutar en orden. Si las tablas ya tienen datos, usar las secciones
-- marcadas con [SKIP si ya existe].
-- =============================================================================

-- Limpiar datos existentes (opcional - descomenta si quieres empezar limpio)
-- TRUNCATE bienes, aula, edificio, modelos, marcas, articulos,
--          familias_articulos, tipos_bien, profesor, persona,
--          tipo_profesor, area, roles, usuarios CASCADE;

-- =============================================================================
-- 1. CATÁLOGOS BASE
-- =============================================================================

-- [SKIP si ya existe] Áreas
INSERT INTO area (cve_area_padre, abreviatura, nombre) VALUES
    (NULL, 'DIR',  'Dirección General'),
    (1,    'SIST', 'Sistemas'),
    (1,    'ELEC', 'Electrónica'),
    (1,    'ADM',  'Administración')
ON CONFLICT DO NOTHING;

-- [SKIP si ya existe] Tipos de profesor
INSERT INTO tipo_profesor (nombre) VALUES
    ('TC'),   -- Tiempo Completo
    ('AS'),   -- Asignatura
    ('MT')    -- Medio Tiempo
ON CONFLICT DO NOTHING;

-- [SKIP si ya existe] Roles
INSERT INTO roles (nombre, descripcion) VALUES
    ('Administrador', 'Acceso total al sistema'),
    ('Profesor',      'Acceso a módulos de profesor'),
    ('Estudiante',    'Acceso básico a módulos de estudiante')
ON CONFLICT (nombre) DO NOTHING;

-- =============================================================================
-- 2. PERSONAS (encargados / profesores)
-- =============================================================================
INSERT INTO persona (nombre, apellido_paterno, apellido_materno) VALUES
    ('Juan',     'Perez',    'Lopez'),    -- cve_persona = 1
    ('Maria',    'Gomez',    'Cruz'),     -- cve_persona = 2
    ('Carlos',   'Ruiz',     'Mendez'),  -- cve_persona = 3
    ('Ana',      'Torres',   'Vega'),    -- cve_persona = 4
    ('Luis',     'Hernandez','Mora'),    -- cve_persona = 5
    ('Sofia',    'Ramos',    'Diaz'),    -- cve_persona = 6
    ('Roberto',  'Castillo', 'Ortiz'),   -- cve_persona = 7
    ('Elena',    'Vargas',   'Fuentes')  -- cve_persona = 8
ON CONFLICT DO NOTHING;

-- =============================================================================
-- 3. PROFESORES (encargados de aulas)
-- =============================================================================
INSERT INTO profesor (cve_persona, cve_tipo_profesor, cve_area) VALUES
    (1, 1, 2),  -- Juan Perez  → Sistemas TC
    (2, 1, 2),  -- Maria Gomez → Sistemas TC
    (4, 2, 3),  -- Ana Torres  → Electrónica AS
    (5, 1, 4)   -- Luis Hernandez → Administración TC
ON CONFLICT DO NOTHING;

-- =============================================================================
-- 4. EDIFICIOS Y AULAS
-- (cve_profesor en aula = encargado del espacio)
-- =============================================================================
INSERT INTO edificio (nombre, abreviatura) VALUES
    ('Edificio A', 'ED-A'),
    ('Edificio B', 'ED-B'),
    ('Edificio C', 'ED-C')
ON CONFLICT DO NOTHING;

INSERT INTO tipo_aula (nombre) VALUES
    ('Aula Normal'),
    ('Laboratorio'),
    ('Sala de Cómputo'),
    ('Taller')
ON CONFLICT DO NOTHING;

-- Aulas con encargado asignado
INSERT INTO aula (cve_edificio, cve_tipo_aula, cve_profesor, nombre, capacidad) VALUES
    (1, 1, 1, 'Aula A-101', 35),   -- cve_aula=1, encargado: Juan Perez
    (1, 3, 2, 'Lab Cómputo A-201', 25),  -- cve_aula=2, encargado: Maria Gomez
    (2, 2, 3, 'Lab Electrónica B-101', 20),  -- cve_aula=3, encargado: Ana Torres
    (2, 1, 4, 'Aula B-201', 40),   -- cve_aula=4, encargado: Luis Hernandez
    (3, 4, 1, 'Taller C-101', 30), -- cve_aula=5, encargado: Juan Perez
    (1, 1, NULL, 'Aula A-102', 35) -- cve_aula=6, sin encargado asignado
ON CONFLICT DO NOTHING;

-- =============================================================================
-- 5. CATÁLOGO DE BIENES
-- =============================================================================
INSERT INTO tipos_bien (clave, nombre) VALUES
    ('MC', 'Cómputo'),
    ('MO', 'Mobiliario'),
    ('EL', 'Electrónico'),
    ('HE', 'Herramienta')
ON CONFLICT DO NOTHING;

INSERT INTO familias_articulos (clave, nombre, cve_tipo) VALUES
    ('EQ', 'Equipos de Cómputo',    1),
    ('MO', 'Muebles de Oficina',    2),
    ('AU', 'Audio y Video',         3),
    ('IM', 'Impresión',             1),
    ('TE', 'Telefonía',             3)
ON CONFLICT DO NOTHING;

INSERT INTO articulos (clave, nombre, cve_familia) VALUES
    ('LAP', 'Laptop',           1),
    ('DES', 'Desktop / PC',     1),
    ('SIL', 'Silla Ejecutiva',  2),
    ('MES', 'Mesa de Trabajo',  2),
    ('PRO', 'Proyector',        3),
    ('IMP', 'Impresora',        4),
    ('MON', 'Monitor',          1),
    ('TEL', 'Teléfono IP',      5)
ON CONFLICT DO NOTHING;

INSERT INTO marcas (nombre_marca) VALUES
    ('Dell'),
    ('HP'),
    ('Lenovo'),
    ('Epson'),
    ('Samsung'),
    ('Cisco'),
    ('Apple')
ON CONFLICT (nombre_marca) DO NOTHING;

INSERT INTO modelos (nombre_modelo, cve_marca, descripcion) VALUES
    ('Latitude 5420',   1, 'Laptop empresarial 14"'),
    ('Inspiron 15',     1, 'Laptop de uso general'),
    ('EliteBook 840',   2, 'Laptop profesional HP'),
    ('ThinkPad E15',    3, 'Laptop Lenovo ThinkPad'),
    ('EX3260',          4, 'Proyector 3600 lúmenes'),
    ('Officejet Pro',   2, 'Impresora multifuncional'),
    ('Monitor S24',     5, 'Monitor 24" Full HD'),
    ('IP Phone 7800',   6, 'Teléfono IP Cisco')
ON CONFLICT DO NOTHING;

-- =============================================================================
-- 6. BIENES (con aula, modelo, artículo → encargado por JOIN en aula)
-- =============================================================================
INSERT INTO bienes (
    nombre, codigo_barras, no_serie,
    cve_modelo, cve_articulo, cve_aula,
    estado_fisico, estado_prestamo, activo, descripcion
) VALUES
    -- Aula A-101 (Juan Perez Lopez)
    ('Laptop Dell Latitude',   'MC-EQ-LAP-001', 'SN-DELL-001', 1, 1, 1, 'bueno',      'disponible', TRUE, 'Laptop asignada al aula A-101'),
    ('Laptop Dell Inspiron',   'MC-EQ-LAP-002', 'SN-DELL-002', 2, 1, 1, 'bueno',      'disponible', TRUE, 'Segunda laptop del aula A-101'),
    ('Monitor Samsung 24"',    'MC-EQ-MON-001', 'SN-SAM-001',  7, 7, 1, 'bueno',      'disponible', TRUE, 'Monitor auxiliar'),

    -- Lab Cómputo A-201 (Maria Gomez Cruz)
    ('PC HP EliteDesk',        'MC-EQ-DES-001', 'SN-HP-001',   3, 2, 2, 'bueno',      'disponible', TRUE, 'PC de escritorio laboratorio'),
    ('Laptop Lenovo ThinkPad', 'MC-EQ-LAP-003', 'SN-LEN-001',  4, 1, 2, 'bueno',      'disponible', TRUE, 'Laptop instructor'),
    ('Impresora HP Officejet', 'MC-IM-IMP-001', 'SN-HP-IMP-1', 6, 6, 2, 'reparacion', 'disponible', TRUE, 'Impresora del laboratorio, en mantenimiento'),

    -- Lab Electrónica B-101 (Ana Torres Vega)
    ('Proyector Epson EX3260', 'EL-AU-PRO-001', 'SN-EPS-001',  5, 5, 3, 'bueno',      'disponible', TRUE, 'Proyector del laboratorio de electrónica'),
    ('Monitor Samsung 24" B',  'MC-EQ-MON-002', 'SN-SAM-002',  7, 7, 3, 'malo',       'disponible', TRUE, 'Monitor con pantalla dañada'),

    -- Aula B-201 (Luis Hernandez Mora)
    ('Teléfono Cisco IP',      'EL-TE-TEL-001', 'SN-CIS-001',  8, 8, 4, 'bueno',      'disponible', TRUE, 'Teléfono IP sala de juntas'),
    ('Laptop HP EliteBook',    'MC-EQ-LAP-004', 'SN-HP-LAP-1', 3, 1, 4, 'bueno',      'prestado',   TRUE, 'Laptop del coordinador'),

    -- Taller C-101 (Juan Perez Lopez)
    ('Proyector Epson Taller', 'EL-AU-PRO-002', 'SN-EPS-002',  5, 5, 5, 'bueno',      'disponible', TRUE, 'Proyector del taller'),

    -- Sin aula asignada (sin encargado)
    ('Laptop Dell Nueva',      'MC-EQ-LAP-005', 'SN-DELL-005', 1, 1, NULL, 'bueno',   'disponible', TRUE, 'Bien pendiente de asignación'),

    -- Bien inactivo (papelera)
    ('PC Antigua',             'MC-EQ-DES-002', 'SN-OLD-001',  2, 2, 1,    'malo',    'disponible', FALSE, 'Equipo dado de baja')
ON CONFLICT DO NOTHING;

-- =============================================================================
-- 7. MOTIVOS DE MOVIMIENTO
-- =============================================================================
INSERT INTO motivo_de_movimiento (nombre_motivo, requiere_aprobacion) VALUES
    ('Cambio de estado físico', FALSE),
    ('Préstamo',                TRUE),
    ('Mantenimiento',           FALSE),
    ('Baja de inventario',      TRUE),
    ('Asignación inicial',      FALSE)
ON CONFLICT DO NOTHING;

-- =============================================================================
-- 8. ALUMNOS
-- =============================================================================
INSERT INTO alumnos (cve_persona, matricula, fecha_inscrito, inscrito) VALUES
    (3, '202200123', '2022-08-15', TRUE),
    (6, '202300456', '2023-08-14', TRUE),
    (7, '202300789', '2023-08-14', TRUE),
    (8, '202400321', '2024-08-12', TRUE)
ON CONFLICT DO NOTHING;

-- =============================================================================
-- 9. USUARIOS DE ACCESO
-- Contraseña de todos: Admin123! (hash bcrypt)
-- =============================================================================
INSERT INTO usuarios (usuario, contrasena_hash, cve_rol, nombre, email, activo) VALUES
    ('admin',    '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 1, 'Administrador del Sistema',  'admin@universidad.edu',    TRUE),
    ('jperez',   '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 2, 'Juan Perez Lopez',           'jperez@universidad.edu',   TRUE),
    ('mgomez',   '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 2, 'Maria Gomez Cruz',           'mgomez@universidad.edu',   TRUE),
    ('atorres',  '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 2, 'Ana Torres Vega',            'atorres@universidad.edu',  TRUE),
    ('alumno',   '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 3, 'Estudiante de Ejemplo',      'alumno@universidad.edu',   TRUE)
ON CONFLICT (usuario) DO NOTHING;

-- =============================================================================
-- VERIFICACIÓN — ejecuta esto al final para confirmar que todo está bien:
-- =============================================================================
-- SELECT b.cve_bien, b.nombre AS bien,
--        TRIM(CONCAT(p.nombre,' ',p.apellido_paterno,' ',p.apellido_materno)) AS encargado,
--        e.nombre AS edificio, a.nombre AS aula
-- FROM bienes b
-- LEFT JOIN aula a      ON b.cve_aula     = a.cve_aula
-- LEFT JOIN edificio e  ON a.cve_edificio = e.cve_edificio
-- LEFT JOIN profesor pr ON a.cve_profesor  = pr.cve_profesor
-- LEFT JOIN persona p   ON pr.cve_persona  = p.cve_persona
-- WHERE b.activo = TRUE
-- ORDER BY b.nombre;

-- =============================================================================
-- 10. PRÉSTAMOS Y BITÁCORA (desde main)
-- =============================================================================

-- Prestamos para María Elena (cve_persona = 11) usando bienes existentes
INSERT INTO prestamos (cve_bien, cve_persona_solicita, fecha_solicitud, fecha_devolucion_pactada, estado_prestamo, observaciones)
VALUES 
(14, 11, CURRENT_DATE - INTERVAL '3 days', CURRENT_DATE + INTERVAL '4 days', 'aprobado', 'Préstamo Mesa laboratorio'),
(15, 11, CURRENT_DATE - INTERVAL '5 days', CURRENT_DATE + INTERVAL '2 days', 'aprobado', 'Préstamo Archivero'),
(16, 11, CURRENT_DATE - INTERVAL '7 days', CURRENT_DATE, 'aprobado', 'Préstamo Escritorio'),
(19, 11, CURRENT_DATE - INTERVAL '2 days', CURRENT_DATE + INTERVAL '5 days', 'pendiente', 'Solicitud Laptop');

