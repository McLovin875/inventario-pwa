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
                'tipos' => 'SELECT cve_tipo, clave, nombre FROM tipos_bien ORDER BY nombre',
                'familias' => 'SELECT f.cve_familia, f.clave, f.nombre, t.nombre AS tipo FROM familias_articulos f LEFT JOIN tipos_bien t ON t.cve_tipo = f.cve_tipo ORDER BY f.nombre',
                'articulos' => 'SELECT ar.cve_articulo, ar.clave, ar.nombre, f.nombre AS familia FROM articulos ar LEFT JOIN familias_articulos f ON f.cve_familia = ar.cve_familia ORDER BY ar.nombre LIMIT 300',
                'marcas' => 'SELECT cve_marca, nombre_marca FROM marcas ORDER BY nombre_marca',
                'modelos' => 'SELECT m.cve_modelo, m.nombre_modelo, ma.nombre_marca FROM modelos m LEFT JOIN marcas ma ON ma.cve_marca = m.cve_marca ORDER BY m.nombre_modelo',
                'motivos' => 'SELECT cve_motivo, nombre_motivo FROM motivo_de_movimiento ORDER BY cve_motivo',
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
}
