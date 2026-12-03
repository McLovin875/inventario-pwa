<?php

declare(strict_types=1);

namespace app\controllers;

use App\Lib\Logger;
use App\Lib\ResponseFormatter;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Flight;
use PDO;

/**
 * Operaciones de gestión que faltaban en el backend: préstamos, incidencias,
 * usuarios, catálogos y estado del sistema.
 */
class GestionController
{
    private static function getDb(): PDO
    {
        require_once __DIR__ . '/../../config/database.php';
        return getPgInventarioConnection();
    }

    /** @return object|null Usuario autenticado (JWT decodificado). */
    private static function usuario(): ?object
    {
        $usuario = Flight::get('user');
        if ($usuario instanceof object) {
            return $usuario;
        }

        $cabecera = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if (preg_match('/^Bearer\s+(.+)$/', $cabecera, $coincidencia)) {
            try {
                $secreto = $_ENV['API_KEY'] ?? 'clave_secreta_para_desarrollo_32chars';
                return JWT::decode($coincidencia[1], new Key($secreto, 'HS256'));
            } catch (\Throwable) {
                return null;
            }
        }
        return null;
    }

    private static function cuerpo(): array
    {
        $datos = json_decode(file_get_contents('php://input'), true);
        return is_array($datos) ? $datos : [];
    }

    private static function esAdmin(): bool
    {
        $usuario = self::usuario();
        if ($usuario === null) {
            return false;
        }
        $roles = $usuario->roles ?? null;
        return ($usuario->rol ?? '') === 'Administrador'
            || (is_array($roles) && in_array('Administrador', $roles, true));
    }

    /** El Profesor solo puede operar sobre bienes de sus aulas o a su cargo. */
    private static function esProfesorDelBien(int $cveBien): bool
    {
        $persona = (int) (self::usuario()?->cve_persona ?? 0);
        if ($persona < 1) {
            return false;
        }

        $pdo = self::getDb();
        $stmt = $pdo->prepare("
            SELECT 1
            FROM bienes b
            LEFT JOIN aula a ON a.cve_aula = b.cve_aula
            LEFT JOIN profesor p ON p.cve_profesor = a.cve_profesor
            WHERE b.cve_bien = :id
              AND (p.cve_persona = :persona OR b.cve_encargado = :persona)
            LIMIT 1
        ");
        $stmt->execute([':id' => $cveBien, ':persona' => $persona]);

        return (bool) $stmt->fetchColumn();
    }

    /** GET permite Admin/Director y al Profesor dueño; POST no permite Director. */
    private static function autorizarIncidencias(int $cveBien, bool $escritura): bool
    {
        $rol = (string) (self::usuario()?->rol ?? '');
        $permitidos = $escritura
            ? ['Administrador', 'Profesor']
            : ['Administrador', 'Director', 'Profesor'];

        if (!in_array($rol, $permitidos, true)) {
            Flight::json(ResponseFormatter::forbidden('No tienes permisos para esta acción'), 403);
            return false;
        }
        if ($rol === 'Profesor' && !self::esProfesorDelBien($cveBien)) {
            Flight::json(ResponseFormatter::forbidden('El bien no pertenece a tus aulas'), 403);
            return false;
        }

        return true;
    }

    public static function cancelarSolicitud(int $id): void
    {
        try {
            $pdo = self::getDb();
            $stmt = $pdo->prepare("SELECT p.estado_prestamo, p.cve_persona_solicita FROM prestamos p WHERE p.cve_prestamo = :id");
            $stmt->execute([':id' => $id]);
            $prestamo = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$prestamo) {
                Flight::json(ResponseFormatter::notFound('Préstamo'), 404);
                return;
            }
            if ($prestamo['estado_prestamo'] !== 'pendiente') {
                Flight::json(ResponseFormatter::error('Solo se puede cancelar una solicitud pendiente'), 409);
                return;
            }

            $persona = self::usuario()?->cve_persona ?? null;
            if (!self::esAdmin() && (int) $prestamo['cve_persona_solicita'] !== (int) $persona) {
                Flight::json(ResponseFormatter::forbidden('No puedes cancelar la solicitud de otra persona'), 403);
                return;
            }

            $pdo->prepare("UPDATE prestamos SET estado_prestamo = 'cancelado' WHERE cve_prestamo = :id")
                ->execute([':id' => $id]);

            Logger::info('Solicitud cancelada', ['cve_prestamo' => $id]);
            Flight::json(ResponseFormatter::success(['cve_prestamo' => $id, 'estado' => 'cancelado']));

        } catch (\Throwable $e) {
            Logger::error('Cancelar solicitud', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error('No se pudo cancelar la solicitud'), 500);
        }
    }

    public static function editarSolicitud(int $id): void
    {
        try {
            $data = self::cuerpo();
            $pdo = self::getDb();

            $stmt = $pdo->prepare("SELECT estado_prestamo, cve_persona_solicita FROM prestamos WHERE cve_prestamo = :id");
            $stmt->execute([':id' => $id]);
            $prestamo = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$prestamo) {
                Flight::json(ResponseFormatter::notFound('Préstamo'), 404);
                return;
            }
            if ($prestamo['estado_prestamo'] !== 'pendiente') {
                Flight::json(ResponseFormatter::error('Solo se puede editar una solicitud pendiente'), 409);
                return;
            }

            $persona = self::usuario()?->cve_persona ?? null;
            if (!self::esAdmin() && (int) $prestamo['cve_persona_solicita'] !== (int) $persona) {
                Flight::json(ResponseFormatter::forbidden('No puedes editar la solicitud de otra persona'), 403);
                return;
            }

            $fecha = trim((string) ($data['fecha_devolucion_pactada'] ?? ''));
            if ($fecha === '' || strtotime($fecha) <= time()) {
                Flight::json(ResponseFormatter::validationError([
                    ['field' => 'fecha_devolucion_pactada', 'message' => 'La fecha debe ser futura'],
                ]), 400);
                return;
            }

            $pdo->prepare("UPDATE prestamos SET fecha_devolucion_pactada = :fecha, observaciones = :obs WHERE cve_prestamo = :id")
                ->execute([
                    ':fecha' => (new \DateTimeImmutable($fecha))->format('Y-m-d H:i:s'),
                    ':obs' => $data['observaciones'] ?? null,
                    ':id' => $id,
                ]);

            Flight::json(ResponseFormatter::success(['cve_prestamo' => $id, 'estado' => 'pendiente']));

        } catch (\Throwable $e) {
            Logger::error('Editar solicitud', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error('No se pudo editar la solicitud'), 500);
        }
    }

    public static function confirmarRecepcion(int $id): void
    {
        try {
            $pdo = self::getDb();
            $stmt = $pdo->prepare("SELECT estado_prestamo, cve_persona_solicita, cve_bien FROM prestamos WHERE cve_prestamo = :id");
            $stmt->execute([':id' => $id]);
            $prestamo = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$prestamo) {
                Flight::json(ResponseFormatter::notFound('Préstamo'), 404);
                return;
            }
            if (!in_array($prestamo['estado_prestamo'], ['aprobado', 'activo'], true)) {
                Flight::json(ResponseFormatter::error('El préstamo aún no fue entregado'), 409);
                return;
            }

            $persona = self::usuario()?->cve_persona ?? null;
            if (!self::esAdmin() && (int) $prestamo['cve_persona_solicita'] !== (int) $persona) {
                Flight::json(ResponseFormatter::forbidden('No puedes confirmar la recepción de otro préstamo'), 403);
                return;
            }

            $motivo = (int) $pdo->query("SELECT cve_motivo FROM motivo_de_movimiento WHERE nombre_motivo ILIKE 'Resguardo%' ORDER BY cve_motivo LIMIT 1")->fetchColumn();
            $ins = $pdo->prepare("
                INSERT INTO bitacora_movimientos (cve_bien, cve_motivo, cve_persona_accion, observaciones)
                VALUES (:bien, :motivo, :persona, :obs)
            ");
            $ins->execute([
                ':bien' => $prestamo['cve_bien'],
                ':motivo' => $motivo ?: null,
                ':persona' => $persona,
                ':obs' => 'Recepción confirmada por el solicitante (préstamo #' . $id . ')',
            ]);

            Flight::json(ResponseFormatter::success(['cve_prestamo' => $id, 'recepcion_confirmada' => true]));

        } catch (\Throwable $e) {
            Logger::error('Confirmar recepción', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error('No se pudo confirmar la recepción'), 500);
        }
    }

    public static function registrarIncidencia(int $cveBien): void
    {
        try {
            if (!self::autorizarIncidencias($cveBien, true)) {
                return;
            }

            $data = self::cuerpo();

            if ($cveBien < 1 || trim((string) ($data['observaciones'] ?? '')) === '') {
                Flight::json(ResponseFormatter::validationError([
                    ['field' => 'observaciones', 'message' => 'La descripción de la incidencia es obligatoria'],
                ]), 400);
                return;
            }

            $pdo = self::getDb();
            $stmtBien = $pdo->prepare("SELECT cve_bien, estado_fisico FROM bienes WHERE cve_bien = :id");
            $stmtBien->execute([':id' => $cveBien]);
            $bien = $stmtBien->fetch(PDO::FETCH_ASSOC);
            if (!$bien) {
                Flight::json(ResponseFormatter::notFound('Bien'), 404);
                return;
            }

            $motivo = null;
            if (!empty($data['cve_motivo'])) {
                $stmtMotivo = $pdo->prepare("SELECT cve_motivo FROM motivo_de_movimiento WHERE cve_motivo = :id");
                $stmtMotivo->execute([':id' => (int) $data['cve_motivo']]);
                $motivo = $stmtMotivo->fetchColumn() ? (int) $data['cve_motivo'] : null;
            }
            if ($motivo === null) {
                $motivo = (int) $pdo->query("SELECT cve_motivo FROM motivo_de_movimiento WHERE nombre_motivo ILIKE '%dañ%' OR nombre_motivo ILIKE 'Auditor%' ORDER BY cve_motivo LIMIT 1")->fetchColumn();
            }

            $estado = $data['estado_fisico'] ?? null;
            if ($estado !== null && !in_array($estado, ['bueno', 'regular', 'deteriorado'], true)) {
                Flight::json(ResponseFormatter::validationError([
                    ['field' => 'estado_fisico', 'message' => 'Estado físico no válido'],
                ]), 400);
                return;
            }

            $pdo->beginTransaction();
            $ins = $pdo->prepare("
                INSERT INTO bitacora_movimientos (cve_bien, cve_motivo, cve_persona_accion, observaciones)
                VALUES (:bien, :motivo, :persona, :obs)
                RETURNING cve_movimiento
            ");
            $ins->execute([
                ':bien' => $cveBien,
                ':motivo' => $motivo ?: null,
                ':persona' => self::usuario()?->cve_persona ?? null,
                ':obs' => mb_substr(trim((string) $data['observaciones']), 0, 1000),
            ]);
            $cveMovimiento = (int) $ins->fetchColumn();

            if ($estado !== null && $estado !== $bien['estado_fisico']) {
                $pdo->prepare("UPDATE bienes SET estado_fisico = :estado WHERE cve_bien = :id")
                    ->execute([':estado' => $estado, ':id' => $cveBien]);
            }
            $pdo->commit();

            Flight::json(ResponseFormatter::created(['cve_movimiento' => $cveMovimiento]), 201);

        } catch (\Throwable $e) {
            if (isset($pdo) && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Logger::error('Registrar incidencia', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error('No se pudo registrar la incidencia'), 500);
        }
    }

    public static function listarIncidencias(int $cveBien): void
    {
        try {
            if (!self::autorizarIncidencias($cveBien, false)) {
                return;
            }

            $pdo = self::getDb();
            $stmt = $pdo->prepare("
                SELECT m.cve_movimiento, m.fecha_movimiento, m.observaciones,
                       mo.nombre_motivo,
                       TRIM(CONCAT(pe.nombre, ' ', pe.apellido_paterno, ' ', COALESCE(pe.apellido_materno, ''))) AS responsable
                FROM bitacora_movimientos m
                LEFT JOIN motivo_de_movimiento mo ON mo.cve_motivo = m.cve_motivo
                LEFT JOIN persona pe ON pe.cve_persona = m.cve_persona_accion
                WHERE m.cve_bien = :id
                ORDER BY m.fecha_movimiento DESC
                LIMIT 200
            ");
            $stmt->execute([':id' => $cveBien]);
            Flight::json(ResponseFormatter::success($stmt->fetchAll(PDO::FETCH_ASSOC)));

        } catch (\Throwable $e) {
            Logger::error('Listar incidencias', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error('No se pudieron listar las incidencias'), 500);
        }
    }

    public static function listarUsuarios(): void
    {
        try {
            $pdo = self::getDb();
            $filas = $pdo->query("
                SELECT u.cve_usuario, u.usuario, u.nombre, u.email, u.activo, u.cve_rol,
                       r.nombre AS rol,
                       TRIM(CONCAT(pe.nombre, ' ', pe.apellido_paterno, ' ', COALESCE(pe.apellido_materno, ''))) AS persona_nombre
                FROM usuarios u
                LEFT JOIN roles r ON r.cve_rol = u.cve_rol
                LEFT JOIN persona pe ON pe.cve_persona = u.cve_persona
                ORDER BY u.cve_usuario
            ")->fetchAll(PDO::FETCH_ASSOC);
            Flight::json(ResponseFormatter::success($filas));

        } catch (\Throwable $e) {
            Logger::error('Listar usuarios', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error('No se pudieron listar los usuarios'), 500);
        }
    }

    public static function crearUsuario(): void
    {
        try {
            $data = self::cuerpo();
            $usuario = trim((string) ($data['usuario'] ?? ''));
            $clave = (string) ($data['contrasena'] ?? '');
            $cveRol = (int) ($data['cve_rol'] ?? 0);

            if ($usuario === '' || $clave === '' || $cveRol < 1) {
                Flight::json(ResponseFormatter::validationError([
                    ['field' => 'usuario', 'message' => 'Usuario, contraseña y rol son obligatorios'],
                ]), 400);
                return;
            }

            $pdo = self::getDb();
            $existe = $pdo->prepare("SELECT 1 FROM usuarios WHERE usuario = :u");
            $existe->execute([':u' => $usuario]);
            if ($existe->fetchColumn()) {
                Flight::json(ResponseFormatter::error('El usuario ya existe'), 409);
                return;
            }

            $ins = $pdo->prepare("
                INSERT INTO usuarios (usuario, contrasena_hash, cve_rol, nombre, email, activo, cve_persona)
                VALUES (:u, :hash, :rol, :nombre, :email, TRUE, :persona)
                RETURNING cve_usuario
            ");
            $ins->execute([
                ':u' => $usuario,
                ':hash' => password_hash($clave, PASSWORD_BCRYPT),
                ':rol' => $cveRol,
                ':nombre' => $data['nombre'] ?? null,
                ':email' => $data['email'] ?? null,
                ':persona' => !empty($data['cve_persona']) ? (int) $data['cve_persona'] : null,
            ]);

            Flight::json(ResponseFormatter::created(['cve_usuario' => (int) $ins->fetchColumn()]), 201);

        } catch (\Throwable $e) {
            Logger::error('Crear usuario', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error('No se pudo crear el usuario'), 500);
        }
    }

    public static function actualizarUsuario(int $id): void
    {
        try {
            $data = self::cuerpo();
            $pdo = self::getDb();
            $stmt = $pdo->prepare("SELECT cve_usuario FROM usuarios WHERE cve_usuario = :id");
            $stmt->execute([':id' => $id]);
            if (!$stmt->fetchColumn()) {
                Flight::json(ResponseFormatter::notFound('Usuario'), 404);
                return;
            }

            $pdo->prepare("
                UPDATE usuarios
                SET nombre = COALESCE(:nombre, nombre),
                    email = COALESCE(:email, email),
                    cve_rol = COALESCE(:rol, cve_rol),
                    activo = COALESCE(:activo, activo),
                    cve_persona = COALESCE(:persona, cve_persona),
                    fecha_actualizacion = CURRENT_TIMESTAMP
                WHERE cve_usuario = :id
            ")->execute([
                ':nombre' => $data['nombre'] ?? null,
                ':email' => $data['email'] ?? null,
                ':rol' => !empty($data['cve_rol']) ? (int) $data['cve_rol'] : null,
                ':activo' => isset($data['activo']) ? (!empty($data['activo']) ? 'true' : 'false') : null,
                ':persona' => !empty($data['cve_persona']) ? (int) $data['cve_persona'] : null,
                ':id' => $id,
            ]);

            if (!empty($data['contrasena'])) {
                $pdo->prepare("UPDATE usuarios SET contrasena_hash = :hash WHERE cve_usuario = :id")
                    ->execute([':hash' => password_hash((string) $data['contrasena'], PASSWORD_BCRYPT), ':id' => $id]);
            }

            Flight::json(ResponseFormatter::success(['cve_usuario' => $id]));

        } catch (\Throwable $e) {
            Logger::error('Actualizar usuario', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error('No se pudo actualizar el usuario'), 500);
        }
    }

    public static function listarRoles(): void
    {
        try {
            $pdo = self::getDb();
            Flight::json(ResponseFormatter::success(
                $pdo->query("SELECT cve_rol, nombre, descripcion FROM roles ORDER BY cve_rol")->fetchAll(PDO::FETCH_ASSOC)
            ));
        } catch (\Throwable $e) {
            Flight::json(ResponseFormatter::error('No se pudieron listar los roles'), 500);
        }
    }

    /** Catálogos simples de solo lectura para la pantalla de administración. */
    public static function listarCatalogos(): void
    {
        try {
            $pdo = self::getDb();
            $entidades = [
                'edificios' => 'SELECT cve_edificio, nombre, abreviatura, activo FROM edificio ORDER BY nombre',
                'aulas' => 'SELECT a.cve_aula, a.nombre, e.nombre AS edificio, a.capacidad FROM aula a LEFT JOIN edificio e ON e.cve_edificio = a.cve_edificio ORDER BY a.nombre',
                'tipos_aula' => 'SELECT cve_tipo_aula, nombre FROM tipo_aula ORDER BY nombre',
                'carreras' => 'SELECT cve_carrera, clave, nombre, activo FROM carreras ORDER BY nombre',
                'puestos' => 'SELECT cve_puesto, clave, nombre, descripcion, activo FROM puestos ORDER BY nombre',
                'clasificaciones' => 'SELECT cve_clasificacion, clave, nombre, descripcion, activo FROM clasificaciones ORDER BY nombre',
                'tipos' => 'SELECT cve_tipo, clave, nombre FROM tipos_bien ORDER BY nombre',
                'familias' => 'SELECT f.cve_familia, f.clave, f.nombre, t.nombre AS tipo FROM familias_articulos f LEFT JOIN tipos_bien t ON t.cve_tipo = f.cve_tipo ORDER BY f.nombre',
                'articulos' => 'SELECT ar.cve_articulo, ar.clave, ar.nombre, f.nombre AS familia FROM articulos ar LEFT JOIN familias_articulos f ON f.cve_familia = ar.cve_familia ORDER BY ar.nombre LIMIT 300',
                'marcas' => 'SELECT cve_marca, nombre_marca FROM marcas ORDER BY nombre_marca',
                'modelos' => 'SELECT m.cve_modelo, m.nombre_modelo, ma.nombre_marca FROM modelos m LEFT JOIN marcas ma ON ma.cve_marca = m.cve_marca ORDER BY m.nombre_modelo',
                'motivos' => 'SELECT cve_motivo, nombre_motivo FROM motivo_de_movimiento ORDER BY cve_motivo',
                'tipos_profesor' => 'SELECT cve_tipo_profesor, nombre FROM tipo_profesor ORDER BY nombre',
                'areas' => 'SELECT cve_area, abreviatura, nombre FROM area ORDER BY nombre',
            ];
            $resultado = [];
            foreach ($entidades as $clave => $sql) {
                $resultado[$clave] = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
            }
            Flight::json(ResponseFormatter::success($resultado));

        } catch (\Throwable $e) {
            Logger::error('Listar catálogos', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error('No se pudieron listar los catálogos'), 500);
        }
    }

    /** Alta simple en catálogos con tablas/columnas permitidas. */
    public static function crearCatalogo(): void
    {
        try {
            $data = self::cuerpo();
            $entidad = (string) ($data['entidad'] ?? '');
            $mapa = [
                'edificio' => ['tabla' => 'edificio', 'columnas' => ['nombre', 'abreviatura']],
                'aula' => ['tabla' => 'aula', 'columnas' => ['nombre', 'capacidad', 'cve_edificio', 'cve_tipo_aula']],
                'tipo_aula' => ['tabla' => 'tipo_aula', 'columnas' => ['nombre']],
                'carrera' => ['tabla' => 'carreras', 'columnas' => ['clave', 'nombre']],
                'puesto' => ['tabla' => 'puestos', 'columnas' => ['clave', 'nombre', 'descripcion']],
                'clasificacion' => ['tabla' => 'clasificaciones', 'columnas' => ['clave', 'nombre', 'descripcion']],
                'tipos_bien' => ['tabla' => 'tipos_bien', 'columnas' => ['clave', 'nombre']],
                'familias_articulos' => ['tabla' => 'familias_articulos', 'columnas' => ['clave', 'nombre', 'cve_tipo']],
                'articulos' => ['tabla' => 'articulos', 'columnas' => ['clave', 'nombre', 'cve_familia']],
                'marcas' => ['tabla' => 'marcas', 'columnas' => ['nombre_marca']],
                'modelos' => ['tabla' => 'modelos', 'columnas' => ['nombre_modelo', 'cve_marca', 'descripcion']],
            ];

            if (!isset($mapa[$entidad])) {
                Flight::json(ResponseFormatter::error('Entidad no soportada'), 400);
                return;
            }

            $columnas = [];
            $valores = [];
            foreach ($mapa[$entidad]['columnas'] as $columna) {
                if (!array_key_exists($columna, $data) || $data[$columna] === '') {
                    continue;
                }
                $columnas[] = $columna;
                $valores[':' . $columna] = $data[$columna];
            }
            if (count($columnas) === 0) {
                Flight::json(ResponseFormatter::validationError([
                    ['field' => 'datos', 'message' => 'No se enviaron campos válidos'],
                ]), 400);
                return;
            }

            $pdo = self::getDb();
            $sql = 'INSERT INTO ' . $mapa[$entidad]['tabla'] . ' (' . implode(', ', $columnas) . ') VALUES (' . implode(', ', array_keys($valores)) . ') RETURNING *';
            $stmt = $pdo->prepare($sql);
            $stmt->execute($valores);

            Flight::json(ResponseFormatter::created($stmt->fetch(PDO::FETCH_ASSOC)), 201);

        } catch (\Throwable $e) {
            Logger::error('Crear catálogo', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error('No se pudo crear el catálogo'), 500);
        }
    }

    /** Estado general para el panel de monitoreo (sin datos sensibles). */
    public static function estadoSistema(): void
    {
        try {
            $pdo = self::getDb();
            $totales = [
                'bienes' => (int) $pdo->query('SELECT COUNT(*) FROM bienes')->fetchColumn(),
                'bienes_activos' => (int) $pdo->query('SELECT COUNT(*) FROM bienes WHERE activo = true')->fetchColumn(),
                'usuarios_activos' => (int) $pdo->query('SELECT COUNT(*) FROM usuarios WHERE activo = true')->fetchColumn(),
                'prestamos_pendientes' => (int) $pdo->query("SELECT COUNT(*) FROM prestamos WHERE estado_prestamo = 'pendiente'")->fetchColumn(),
                'devoluciones_pendientes' => (int) $pdo->query("SELECT COUNT(*) FROM prestamos WHERE estado_prestamo = 'por_devolver'")->fetchColumn(),
                'incidencias' => (int) $pdo->query('SELECT COUNT(*) FROM bitacora_movimientos')->fetchColumn(),
            ];
            Flight::json(ResponseFormatter::success([
                'server_time' => gmdate('c'),
                'totales' => $totales,
                'entorno' => 'produccion',
            ]));

        } catch (\Throwable $e) {
            Logger::error('Estado del sistema', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error('No se pudo consultar el estado'), 500);
        }
    }

    /** Personal con puesto, carrera, profesor/alumno y responsables asignados. */
    public static function listarPersonal(): void
    {
        try {
            $pdo = self::getDb();
            $personal = $pdo->query("
                SELECT p.cve_persona, p.nombre, p.apellido_paterno, p.apellido_materno,
                       p.cve_carrera, ca.nombre AS carrera,
                       p.cve_puesto, pu.nombre AS puesto, p.activo,
                       pr.cve_profesor, tp.nombre AS tipo_profesor, pr.cve_area, ar.nombre AS area,
                       al.cve_alumno, al.matricula,
                       (SELECT string_agg(c.nombre, ', ' ORDER BY c.nombre)
                        FROM carrera_personal cp
                        JOIN carreras c ON c.cve_carrera = cp.cve_carrera
                        WHERE cp.cve_persona = p.cve_persona) AS carreras_asignadas
                FROM persona p
                LEFT JOIN carreras ca ON ca.cve_carrera = p.cve_carrera
                LEFT JOIN puestos pu ON pu.cve_puesto = p.cve_puesto
                LEFT JOIN profesor pr ON pr.cve_persona = p.cve_persona
                LEFT JOIN tipo_profesor tp ON tp.cve_tipo_profesor = pr.cve_tipo_profesor
                LEFT JOIN area ar ON ar.cve_area = pr.cve_area
                LEFT JOIN alumnos al ON al.cve_persona = p.cve_persona
                ORDER BY p.cve_persona
            ")->fetchAll(PDO::FETCH_ASSOC);

            $carrerasPersonal = $pdo->query("
                SELECT cp.cve_carrera_personal, cp.cve_persona, cp.cve_carrera,
                       c.nombre AS carrera, cp.fecha_asignacion
                FROM carrera_personal cp
                JOIN carreras c ON c.cve_carrera = cp.cve_carrera
                ORDER BY cp.cve_carrera_personal
            ")->fetchAll(PDO::FETCH_ASSOC);

            $direcciones = $pdo->query("
                SELECT ed.cve_edificio_direccion, ed.cve_edificio, e.nombre AS edificio,
                       ed.cve_persona,
                       TRIM(CONCAT(p.nombre, ' ', p.apellido_paterno, ' ', COALESCE(p.apellido_materno, ''))) AS persona_nombre,
                       ed.fecha_asignacion
                FROM edificio_direccion ed
                JOIN edificio e ON e.cve_edificio = ed.cve_edificio
                JOIN persona p ON p.cve_persona = ed.cve_persona
                ORDER BY e.nombre
            ")->fetchAll(PDO::FETCH_ASSOC);

            $aulas = $pdo->query("
                SELECT a.cve_aula, a.nombre AS aula, e.nombre AS edificio,
                       a.cve_profesor, pr.cve_persona,
                       TRIM(CONCAT(p.nombre, ' ', p.apellido_paterno, ' ', COALESCE(p.apellido_materno, ''))) AS persona_nombre
                FROM aula a
                LEFT JOIN edificio e ON e.cve_edificio = a.cve_edificio
                LEFT JOIN profesor pr ON pr.cve_profesor = a.cve_profesor
                LEFT JOIN persona p ON p.cve_persona = pr.cve_persona
                WHERE a.cve_profesor IS NOT NULL
                ORDER BY a.nombre
            ")->fetchAll(PDO::FETCH_ASSOC);

            Flight::json(ResponseFormatter::success([
                'personal' => $personal,
                'carreras_personal' => $carrerasPersonal,
                'edificio_direccion' => $direcciones,
                'aulas_responsables' => $aulas,
            ]));
        } catch (\Throwable $e) {
            Logger::error('Listar personal', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error('No se pudo listar el personal'), 500);
        }
    }

    /** Alta de persona y, si aplica, su registro de profesor o alumno. */
    public static function crearPersonal(): void
    {
        try {
            $data = self::cuerpo();
            $nombre = trim((string) ($data['nombre'] ?? ''));
            $tipo = strtolower(trim((string) ($data['tipo'] ?? 'administrativo')));
            if ($nombre === '') {
                Flight::json(ResponseFormatter::validationError([
                    ['field' => 'nombre', 'message' => 'El nombre es obligatorio'],
                ]), 400);
                return;
            }
            if (!in_array($tipo, ['administrativo', 'profesor', 'alumno'], true)) {
                Flight::json(ResponseFormatter::validationError([
                    ['field' => 'tipo', 'message' => 'Tipo de personal no válido'],
                ]), 400);
                return;
            }
            if ($tipo === 'profesor' && empty($data['cve_tipo_profesor'])) {
                Flight::json(ResponseFormatter::validationError([
                    ['field' => 'cve_tipo_profesor', 'message' => 'Selecciona el tipo de profesor'],
                ]), 400);
                return;
            }
            if ($tipo === 'alumno' && trim((string) ($data['matricula'] ?? '')) === '') {
                Flight::json(ResponseFormatter::validationError([
                    ['field' => 'matricula', 'message' => 'La matrícula es obligatoria'],
                ]), 400);
                return;
            }

            $matricula = trim((string) ($data['matricula'] ?? ''));
            if ($tipo === 'alumno' && strlen($matricula) > 15) {
                Flight::json(ResponseFormatter::validationError([
                    ['field' => 'matricula', 'message' => 'La matricula no puede superar 15 caracteres'],
                ]), 400);
                return;
            }

            $pdo = self::getDb();
            $pdo->beginTransaction();
            $ins = $pdo->prepare("
                INSERT INTO persona (nombre, apellido_paterno, apellido_materno, cve_carrera, cve_puesto)
                VALUES (:nombre, :paterno, :materno, :carrera, :puesto)
                RETURNING cve_persona
            ");
            $ins->execute([
                ':nombre' => $nombre,
                ':paterno' => self::textoONulo($data['apellido_paterno'] ?? null),
                ':materno' => self::textoONulo($data['apellido_materno'] ?? null),
                ':carrera' => !empty($data['cve_carrera']) ? (int) $data['cve_carrera'] : null,
                ':puesto' => !empty($data['cve_puesto']) ? (int) $data['cve_puesto'] : null,
            ]);
            $cvePersona = (int) $ins->fetchColumn();

            if ($tipo === 'profesor') {
                $pdo->prepare("
                    INSERT INTO profesor (cve_persona, cve_tipo_profesor, cve_area)
                    VALUES (:persona, :tipo, :area)
                ")->execute([
                    ':persona' => $cvePersona,
                    ':tipo' => (int) $data['cve_tipo_profesor'],
                    ':area' => !empty($data['cve_area']) ? (int) $data['cve_area'] : null,
                ]);
            }
            if ($tipo === 'alumno') {
                $pdo->prepare("
                    INSERT INTO alumnos (cve_persona, matricula, fecha_inscrito, inscrito)
                    VALUES (:persona, :matricula, CURRENT_DATE, TRUE)
                ")->execute([
                    ':persona' => $cvePersona,
                    ':matricula' => trim((string) $data['matricula']),
                ]);
            }
            if (!empty($data['cve_carrera'])) {
                $pdo->prepare("
                    INSERT INTO carrera_personal (cve_persona, cve_carrera)
                    VALUES (:persona, :carrera)
                    ON CONFLICT (cve_persona, cve_carrera) DO NOTHING
                ")->execute([
                    ':persona' => $cvePersona,
                    ':carrera' => (int) $data['cve_carrera'],
                ]);
            }
            $pdo->commit();

            Flight::json(ResponseFormatter::created([
                'cve_persona' => $cvePersona,
                'tipo' => $tipo,
            ]), 201);
        } catch (\Throwable $e) {
            if (isset($pdo) && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Logger::error('Crear personal', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error('No se pudo crear el personal'), 500);
        }
    }

    /** Actualiza datos de persona y su estado activo. */
    public static function actualizarPersonal(int $id): void
    {
        try {
            $data = self::cuerpo();
            $pdo = self::getDb();
            $stmt = $pdo->prepare("SELECT 1 FROM persona WHERE cve_persona = :id");
            $stmt->execute([':id' => $id]);
            if (!$stmt->fetchColumn()) {
                Flight::json(ResponseFormatter::notFound('Persona'), 404);
                return;
            }

            $permitidos = ['nombre', 'apellido_paterno', 'apellido_materno', 'cve_carrera', 'cve_puesto', 'activo'];
            $campos = [];
            $valores = [':id' => $id];
            foreach ($permitidos as $campo) {
                if (!array_key_exists($campo, $data)) {
                    continue;
                }
                if ($campo === 'activo') {
                    $valores[':activo'] = !empty($data['activo']) ? 'true' : 'false';
                    $campos[] = 'activo = :activo';
                } elseif (in_array($campo, ['cve_carrera', 'cve_puesto'], true)) {
                    $valores[':' . $campo] = $data[$campo] !== '' && $data[$campo] !== null ? (int) $data[$campo] : null;
                    $campos[] = $campo . ' = :' . $campo;
                } else {
                    $valores[':' . $campo] = self::textoONulo($data[$campo]);
                    $campos[] = $campo . ' = :' . $campo;
                }
            }
            if ($campos === []) {
                Flight::json(ResponseFormatter::validationError([
                    ['field' => 'datos', 'message' => 'No se enviaron campos válidos'],
                ]), 400);
                return;
            }

            $pdo->prepare("UPDATE persona SET " . implode(', ', $campos) . ", fecha_actualizacion = CURRENT_TIMESTAMP WHERE cve_persona = :id")
                ->execute($valores);

            if (!empty($data['cve_carrera'])) {
                $pdo->prepare("
                    INSERT INTO carrera_personal (cve_persona, cve_carrera)
                    VALUES (:persona, :carrera)
                    ON CONFLICT (cve_persona, cve_carrera) DO NOTHING
                ")->execute([':persona' => $id, ':carrera' => (int) $data['cve_carrera']]);
            }

            Flight::json(ResponseFormatter::success(['cve_persona' => $id]));
        } catch (\Throwable $e) {
            Logger::error('Actualizar personal', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error('No se pudo actualizar el personal'), 500);
        }
    }

    public static function asignarCarrera(int $id): void
    {
        try {
            $data = self::cuerpo();
            $cveCarrera = (int) ($data['cve_carrera'] ?? 0);
            if ($cveCarrera < 1) {
                Flight::json(ResponseFormatter::validationError([
                    ['field' => 'cve_carrera', 'message' => 'Selecciona una carrera'],
                ]), 400);
                return;
            }
            $pdo = self::getDb();
            $pdo->prepare("
                INSERT INTO carrera_personal (cve_persona, cve_carrera)
                VALUES (:persona, :carrera)
                ON CONFLICT (cve_persona, cve_carrera) DO NOTHING
            ")->execute([':persona' => $id, ':carrera' => $cveCarrera]);
            $pdo->prepare("UPDATE persona SET cve_carrera = :carrera, fecha_actualizacion = CURRENT_TIMESTAMP WHERE cve_persona = :persona")
                ->execute([':carrera' => $cveCarrera, ':persona' => $id]);

            Flight::json(ResponseFormatter::success(['cve_persona' => $id, 'cve_carrera' => $cveCarrera]));
        } catch (\Throwable $e) {
            Logger::error('Asignar carrera', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error('No se pudo asignar la carrera'), 500);
        }
    }

    public static function quitarCarrera(int $id, int $cveCarrera): void
    {
        try {
            $pdo = self::getDb();
            $pdo->prepare("DELETE FROM carrera_personal WHERE cve_persona = :persona AND cve_carrera = :carrera")
                ->execute([':persona' => $id, ':carrera' => $cveCarrera]);
            $pdo->prepare("UPDATE persona SET cve_carrera = NULL WHERE cve_persona = :persona AND cve_carrera = :carrera")
                ->execute([':persona' => $id, ':carrera' => $cveCarrera]);

            Flight::json(ResponseFormatter::success(['cve_persona' => $id, 'cve_carrera' => $cveCarrera]));
        } catch (\Throwable $e) {
            Logger::error('Quitar carrera', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error('No se pudo quitar la carrera'), 500);
        }
    }

    public static function asignarDirectorEdificio(int $cveEdificio): void
    {
        try {
            $data = self::cuerpo();
            $cvePersona = (int) ($data['cve_persona'] ?? 0);
            if ($cvePersona < 1) {
                Flight::json(ResponseFormatter::validationError([
                    ['field' => 'cve_persona', 'message' => 'Selecciona una persona'],
                ]), 400);
                return;
            }
            $pdo = self::getDb();
            $pdo->prepare("
                INSERT INTO edificio_direccion (cve_edificio, cve_persona)
                VALUES (:edificio, :persona)
                ON CONFLICT (cve_edificio) DO UPDATE
                SET cve_persona = EXCLUDED.cve_persona, fecha_asignacion = CURRENT_TIMESTAMP
            ")->execute([':edificio' => $cveEdificio, ':persona' => $cvePersona]);

            Flight::json(ResponseFormatter::success(['cve_edificio' => $cveEdificio, 'cve_persona' => $cvePersona]));
        } catch (\Throwable $e) {
            Logger::error('Asignar director de edificio', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error('No se pudo asignar el director'), 500);
        }
    }

    public static function quitarDirectorEdificio(int $cveEdificio): void
    {
        try {
            self::getDb()->prepare("DELETE FROM edificio_direccion WHERE cve_edificio = :edificio")
                ->execute([':edificio' => $cveEdificio]);
            Flight::json(ResponseFormatter::success(['cve_edificio' => $cveEdificio]));
        } catch (\Throwable $e) {
            Logger::error('Quitar director de edificio', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error('No se pudo quitar el director'), 500);
        }
    }

    public static function asignarResponsableAula(int $cveAula): void
    {
        try {
            $data = self::cuerpo();
            $cvePersona = (int) ($data['cve_persona'] ?? 0);
            if ($cvePersona < 1) {
                Flight::json(ResponseFormatter::validationError([
                    ['field' => 'cve_persona', 'message' => 'Selecciona una persona'],
                ]), 400);
                return;
            }
            $pdo = self::getDb();
            $stmt = $pdo->prepare("SELECT cve_profesor FROM profesor WHERE cve_persona = :persona");
            $stmt->execute([':persona' => $cvePersona]);
            $cveProfesor = (int) $stmt->fetchColumn();
            if ($cveProfesor < 1) {
                Flight::json(ResponseFormatter::validationError([
                    ['field' => 'cve_persona', 'message' => 'La persona no está registrada como profesor'],
                ]), 400);
                return;
            }
            $pdo->prepare("UPDATE aula SET cve_profesor = :profesor WHERE cve_aula = :aula")
                ->execute([':profesor' => $cveProfesor, ':aula' => $cveAula]);

            Flight::json(ResponseFormatter::success(['cve_aula' => $cveAula, 'cve_persona' => $cvePersona]));
        } catch (\Throwable $e) {
            Logger::error('Asignar responsable de aula', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error('No se pudo asignar el responsable'), 500);
        }
    }

    public static function quitarResponsableAula(int $cveAula): void
    {
        try {
            self::getDb()->prepare("UPDATE aula SET cve_profesor = NULL WHERE cve_aula = :aula")
                ->execute([':aula' => $cveAula]);
            Flight::json(ResponseFormatter::success(['cve_aula' => $cveAula]));
        } catch (\Throwable $e) {
            Logger::error('Quitar responsable de aula', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error('No se pudo quitar el responsable'), 500);
        }
    }

    /** Notificaciones de la persona autenticada. */
    public static function listarNotificaciones(): void
    {
        try {
            $persona = (int) (self::usuario()?->cve_persona ?? 0);
            if ($persona < 1) {
                Flight::json(ResponseFormatter::success([]));
                return;
            }

            $soloNoLeidas = filter_var($_GET['no_leidas'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $limite = min(200, max(1, (int) ($_GET['limit'] ?? 50)));
            $sql = "
                SELECT n.cve_notificacion, n.titulo, n.mensaje, n.tipo, n.cve_prestamo,
                       n.leida, n.fecha_creacion
                FROM notificaciones n
                WHERE n.cve_persona = :persona
            ";
            if ($soloNoLeidas) {
                $sql .= ' AND n.leida = FALSE';
            }
            $sql .= ' ORDER BY n.fecha_creacion DESC LIMIT :limite';

            $stmt = self::getDb()->prepare($sql);
            $stmt->bindValue(':persona', $persona, PDO::PARAM_INT);
            $stmt->bindValue(':limite', $limite, PDO::PARAM_INT);
            $stmt->execute();

            Flight::json(ResponseFormatter::success($stmt->fetchAll(PDO::FETCH_ASSOC)));
        } catch (\Throwable $e) {
            Logger::error('Listar notificaciones', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error('No se pudieron listar las notificaciones'), 500);
        }
    }

    public static function marcarNotificacionLeida(int $id): void
    {
        try {
            $persona = (int) (self::usuario()?->cve_persona ?? 0);
            $stmt = self::getDb()->prepare("
                UPDATE notificaciones SET leida = TRUE
                WHERE cve_notificacion = :id AND cve_persona = :persona
                RETURNING cve_notificacion
            ");
            $stmt->execute([':id' => $id, ':persona' => $persona]);
            if (!$stmt->fetchColumn()) {
                Flight::json(ResponseFormatter::notFound('Notificación'), 404);
                return;
            }
            Flight::json(ResponseFormatter::success(['cve_notificacion' => $id, 'leida' => true]));
        } catch (\Throwable $e) {
            Logger::error('Marcar notificación', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error('No se pudo marcar la notificación'), 500);
        }
    }

    public static function marcarTodasNotificacionesLeidas(): void
    {
        try {
            $persona = (int) (self::usuario()?->cve_persona ?? 0);
            $stmt = self::getDb()->prepare("
                UPDATE notificaciones SET leida = TRUE
                WHERE cve_persona = :persona AND leida = FALSE
            ");
            $stmt->execute([':persona' => $persona]);
            Flight::json(ResponseFormatter::success(['actualizadas' => $stmt->rowCount()]));
        } catch (\Throwable $e) {
            Logger::error('Marcar notificaciones', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error('No se pudieron marcar las notificaciones'), 500);
        }
    }

    public static function listarRespaldos(): void
    {
        try {
            $filas = self::getDb()->query("
                SELECT r.cve_respaldo, r.nombre_archivo, r.tamano_bytes, r.fecha_creacion,
                       u.usuario AS creado_por
                FROM respaldos r
                LEFT JOIN usuarios u ON u.cve_usuario = r.creado_por
                ORDER BY r.fecha_creacion DESC
            ")->fetchAll(PDO::FETCH_ASSOC);
            Flight::json(ResponseFormatter::success($filas));
        } catch (\Throwable $e) {
            Logger::error('Listar respaldos', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error('No se pudieron listar los respaldos'), 500);
        }
    }

    public static function crearRespaldo(): void
    {
        try {
            $pdo = self::getDb();
            $directorio = self::directorioRespaldos();
            $nombre = 'respaldo_' . date('Ymd_His') . '.sql';
            $ruta = $directorio . DIRECTORY_SEPARATOR . $nombre;
            $sufijo = 1;
            while (is_file($ruta)) {
                $nombre = 'respaldo_' . date('Ymd_His') . '_' . $sufijo++ . '.sql';
                $ruta = $directorio . DIRECTORY_SEPARATOR . $nombre;
            }

            $resultado = self::ejecutarBinario('pg_dump', [
                '-h', (string) ($_ENV['PG_HOST'] ?? 'localhost'),
                '-p', (string) ($_ENV['PG_PORT'] ?? '5432'),
                '-U', (string) ($_ENV['PG_USER'] ?? 'postgres'),
                '-d', (string) ($_ENV['PG_NAME'] ?? 'siest_pwa'),
                '-F', 'p',
                '--clean', '--if-exists',
                '--no-owner', '--no-privileges',
                '-f', $ruta,
            ]);
            if (!$resultado['ok'] || !is_file($ruta)) {
                Flight::json(ResponseFormatter::error('No se pudo generar el respaldo: ' . $resultado['stderr']), 500);
                return;
            }

            $stmt = $pdo->prepare("
                INSERT INTO respaldos (nombre_archivo, tamano_bytes, creado_por)
                VALUES (:nombre, :tamano, :usuario)
                RETURNING cve_respaldo
            ");
            $stmt->execute([
                ':nombre' => $nombre,
                ':tamano' => (int) filesize($ruta),
                ':usuario' => (int) (self::usuario()?->sub ?? 0) ?: null,
            ]);
            $cveRespaldo = (int) $stmt->fetchColumn();

            Flight::json(ResponseFormatter::created([
                'cve_respaldo' => $cveRespaldo,
                'nombre_archivo' => $nombre,
                'tamano_bytes' => (int) filesize($ruta),
            ]), 201);
        } catch (\Throwable $e) {
            Logger::error('Crear respaldo', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error('No se pudo crear el respaldo'), 500);
        }
    }

    public static function descargarRespaldo(int $id): void
    {
        try {
            $respaldo = self::buscarRespaldo($id);
            if ($respaldo === null) {
                Flight::json(ResponseFormatter::notFound('Respaldo'), 404);
                return;
            }
            $ruta = self::directorioRespaldos() . DIRECTORY_SEPARATOR . basename((string) $respaldo['nombre_archivo']);
            if (!is_file($ruta)) {
                Flight::json(ResponseFormatter::notFound('Archivo de respaldo'), 404);
                return;
            }

            header('Content-Type: application/sql');
            header('Content-Disposition: attachment; filename="' . basename($ruta) . '"');
            header('Content-Length: ' . filesize($ruta));
            readfile($ruta);
            exit;
        } catch (\Throwable $e) {
            Logger::error('Descargar respaldo', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error('No se pudo descargar el respaldo'), 500);
        }
    }

    public static function restaurarRespaldo(int $id): void
    {
        try {
            $data = self::cuerpo();
            if (empty($data['confirmar'])) {
                Flight::json(ResponseFormatter::validationError([
                    ['field' => 'confirmar', 'message' => 'Confirma que deseas restaurar la base de datos'],
                ]), 400);
                return;
            }
            $respaldo = self::buscarRespaldo($id);
            if ($respaldo === null) {
                Flight::json(ResponseFormatter::notFound('Respaldo'), 404);
                return;
            }
            $ruta = self::directorioRespaldos() . DIRECTORY_SEPARATOR . basename((string) $respaldo['nombre_archivo']);
            if (!is_file($ruta)) {
                Flight::json(ResponseFormatter::notFound('Archivo de respaldo'), 404);
                return;
            }

            $resultado = self::ejecutarBinario('psql', [
                '-h', (string) ($_ENV['PG_HOST'] ?? 'localhost'),
                '-p', (string) ($_ENV['PG_PORT'] ?? '5432'),
                '-U', (string) ($_ENV['PG_USER'] ?? 'postgres'),
                '-d', (string) ($_ENV['PG_NAME'] ?? 'siest_pwa'),
                '-v', 'ON_ERROR_STOP=1',
                '-f', $ruta,
            ]);
            if (!$resultado['ok']) {
                Flight::json(ResponseFormatter::error('No se pudo restaurar el respaldo: ' . $resultado['stderr']), 500);
                return;
            }

            Flight::json(ResponseFormatter::success(['cve_respaldo' => $id, 'restaurado' => true]));
        } catch (\Throwable $e) {
            Logger::error('Restaurar respaldo', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error('No se pudo restaurar el respaldo'), 500);
        }
    }

    private static function textoONulo(mixed $valor): ?string
    {
        $texto = trim((string) ($valor ?? ''));
        return $texto === '' ? null : $texto;
    }

    private static function directorioRespaldos(): string
    {
        $directorio = __DIR__ . '/../../storage/backups';
        if (!is_dir($directorio)) {
            mkdir($directorio, 0775, true);
        }
        return $directorio;
    }

    /** @return array<string, mixed>|null */
    private static function buscarRespaldo(int $id): ?array
    {
        $stmt = self::getDb()->prepare("SELECT * FROM respaldos WHERE cve_respaldo = :id");
        $stmt->execute([':id' => $id]);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);
        return $fila ?: null;
    }

    /** @return array{ok: bool, stdout: string, stderr: string} */
    private static function ejecutarBinario(string $nombre, array $argumentos): array
    {
        $binario = self::rutaBinario($nombre);
        $comando = array_merge([$binario], $argumentos);
        $descriptores = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $entorno = getenv();
        if (!is_array($entorno)) {
            $entorno = [];
        }
        $entorno['PGPASSWORD'] = (string) ($_ENV['PG_PASS'] ?? '');

        $proceso = proc_open($comando, $descriptores, $tuberias, null, $entorno);
        if (!is_resource($proceso)) {
            return ['ok' => false, 'stdout' => '', 'stderr' => 'No se pudo iniciar ' . $nombre];
        }
        $salida = stream_get_contents($tuberias[1]);
        $error = stream_get_contents($tuberias[2]);
        fclose($tuberias[1]);
        fclose($tuberias[2]);
        $codigo = proc_close($proceso);

        return [
            'ok' => $codigo === 0,
            'stdout' => $salida === false ? '' : $salida,
            'stderr' => $error === false ? '' : $error,
        ];
    }

    private static function rutaBinario(string $nombre): string
    {
        $clave = strtoupper($nombre) . '_BIN';
        $configurado = $_ENV[$clave] ?? getenv($clave);
        if (is_string($configurado) && $configurado !== '' && is_file($configurado)) {
            return $configurado;
        }

        $candidatos = [
            'C:\\Program Files\\PostgreSQL\\18\\bin\\' . $nombre . '.exe',
            'C:\\Program Files\\PostgreSQL\\17\\bin\\' . $nombre . '.exe',
            'C:\\Program Files\\PostgreSQL\\16\\bin\\' . $nombre . '.exe',
        ];
        foreach ($candidatos as $candidato) {
            if (is_file($candidato)) {
                return $candidato;
            }
        }
        return $nombre;
    }
}
