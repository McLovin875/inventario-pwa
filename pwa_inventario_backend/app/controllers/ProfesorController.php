<?php

namespace app\controllers;

use app\Lib\ResponseFormatter;
use app\Lib\Logger;
use Flight;
use PDO;

/**
 * Controlador del módulo profesor — conexión API / PostgreSQL.
 */
class ProfesorController
{
    /**
     * Obtiene la conexión a la base de datos de inventario.
     */
    private static function getDb(): \PDO
    {
        require_once __DIR__ . '/../../config/database.php';
        return getPgInventarioConnection();
    }

    /**
     * Obtiene el cve_persona del usuario autenticado o el proporcionado.
     */
    private static function resolvePersonaId($id = null): int
    {
        if ($id !== null && (int)$id > 0) {
            return (int)$id;
        }

        // Si no hay ID, intentamos sacarlo del token JWT (vía Flight set en authMiddleware)
        $user = Flight::get('user');
        if ($user && isset($user->cve_persona)) {
            return (int)$user->cve_persona;
        }

        return 0;
    }

    /**
     * GET /api/v1/profesor/contexto
     * Perfil del profesor autenticado con contadores.
     */
    public static function contexto(): void
    {
        try {
            $id_persona = self::resolvePersonaId();
            if ($id_persona < 1) {
                Flight::json(ResponseFormatter::unauthorized('Usuario no identificado'), 401);
                return;
            }

            $pdo = self::getDb();

            // Datos del profesor
            $stmt = $pdo->prepare("
                SELECT p.cve_persona,
                       CONCAT(pe.nombre, ' ', pe.apellido_paterno, ' ', pe.apellido_materno) AS nombre_completo
                FROM profesor p
                JOIN persona pe ON p.cve_persona = pe.cve_persona
                WHERE p.cve_persona = :id AND p.activo = true
            ");
            $stmt->execute([':id' => $id_persona]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$row) {
                Flight::json(ResponseFormatter::notFound('Perfil de profesor'), 404);
                return;
            }

            // Contadores
            $stmtCount = $pdo->prepare("
                SELECT
                    COUNT(DISTINCT a.cve_aula) AS aulas_encargadas,
                    COUNT(DISTINCT b.cve_bien) AS bienes_a_cargo,
                    COUNT(DISTINCT pr.cve_prestamo) FILTER (WHERE pr.estado_prestamo IN ('pendiente', 'aprobado')) AS prestamos_activos,
                    COUNT(DISTINCT pr.cve_prestamo) FILTER (WHERE pr.estado_prestamo = 'pendiente') AS prestamos_pendientes
                FROM profesor p
                LEFT JOIN aula a ON a.cve_profesor = p.cve_profesor
                LEFT JOIN bienes b ON b.cve_aula = a.cve_aula AND b.activo = true
                LEFT JOIN prestamos pr ON pr.cve_persona_solicita = p.cve_persona
                WHERE p.cve_persona = :id
            ");
            $stmtCount->execute([':id' => $id_persona]);
            $counts = $stmtCount->fetch(PDO::FETCH_ASSOC);

            Flight::json(ResponseFormatter::success(array_merge($row, [
                'aulas_encargadas' => (int)($counts['aulas_encargadas'] ?? 0),
                'bienes_a_cargo' => (int)($counts['bienes_a_cargo'] ?? 0),
                'prestamos_activos' => (int)($counts['prestamos_activos'] ?? 0),
                'prestamos_pendientes' => (int)($counts['prestamos_pendientes'] ?? 0)
            ])));
        } catch (\Exception $e) {
            Logger::error('Profesor contexto', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    /**
     * GET /api/v1/profesor/aulas(/@id)
     * Aulas o espacios asignados a este profesor (responsable / encargado).
     */
    public static function listarAulas($id = null): void
    {
        try {
            $id_persona = self::resolvePersonaId($id);

            if ($id_persona < 1) {
                Flight::json(ResponseFormatter::error("ID de profesor no proporcionado o inválido"), 400);
                return;
            }

            $pdo = self::getDb();

            $stmt = $pdo->prepare("
                SELECT 
                    a.cve_aula, 
                    a.nombre AS nombre_aula, 
                    a.capacidad,
                    a.cve_edificio,
                    e.nombre as nombre_edificio,
                    ta.nombre as tipo_aula,
                    COUNT(b.cve_bien) as total_bienes
                FROM aula a
                LEFT JOIN edificio e ON a.cve_edificio = e.cve_edificio
                LEFT JOIN tipo_aula ta ON a.cve_tipo_aula = ta.cve_tipo_aula
                LEFT JOIN bienes b ON b.cve_aula = a.cve_aula AND b.activo = true
                INNER JOIN profesor p ON a.cve_profesor = p.cve_profesor
                WHERE p.cve_persona = :id_persona
                GROUP BY a.cve_aula, a.nombre, a.capacidad, a.cve_edificio, e.nombre, ta.nombre
                ORDER BY a.nombre ASC
            ");

            $stmt->execute([':id_persona' => $id_persona]);
            $aulas = $stmt->fetchAll(PDO::FETCH_ASSOC);

            error_log("PHP GDS Debug: Aulas encontradas para profesor (ID $id_persona): " . count($aulas));
            Flight::json(ResponseFormatter::success($aulas));

        } catch (\Exception $e) {
            Logger::error('Profesor listarAulas', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    /**
     * GET /api/v1/profesor/prestamos
     * Lista del historial de préstamos solicitados por el profesor.
     */
    public static function listarPrestamos(): void
    {
        try {
            $id_persona = self::resolvePersonaId();
            if ($id_persona < 1) {
                Flight::json(ResponseFormatter::unauthorized(), 401);
                return;
            }

            $pdo = self::getDb();
            $stmt = $pdo->prepare("
                SELECT 
                    p.cve_prestamo,
                    p.cve_bien,
                    p.cve_persona_solicita,
                    p.fecha_solicitud,
                    p.fecha_devolucion_pactada,
                    p.fecha_devolucion_real,
                    p.estado_prestamo,
                    p.observaciones,
                    b.nombre AS nombre_bien,
                    pe.nombre || ' ' || pe.apellido_paterno || ' ' || COALESCE(pe.apellido_materno, '') AS solicitante,
                    pe.nombre AS persona_nombre,
                    pe.apellido_paterno,
                    pe.apellido_materno,
                    a.nombre AS nombre_aula,
                    e.nombre AS nombre_edificio
                FROM prestamos p
                JOIN bienes b ON p.cve_bien = b.cve_bien
                LEFT JOIN aula a ON b.cve_aula = a.cve_aula
                LEFT JOIN edificio e ON a.cve_edificio = e.cve_edificio
                LEFT JOIN persona pe ON p.cve_persona_solicita = pe.cve_persona
                WHERE p.cve_persona_solicita = :id
                ORDER BY p.fecha_solicitud DESC
            ");
            $stmt->execute([':id' => $id_persona]);
            $prestamos = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Flight::json(ResponseFormatter::success($prestamos));
        } catch (\Exception $e) {
            Logger::error('Profesor listarPrestamos', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    /**
     * GET /api/v1/profesor/inventario
     * Bienes vinculados al profesor (por ser responsable de aulas).
     */
    public static function listarInventario(): void
    {
        try {
            $id_persona = self::resolvePersonaId();
            if ($id_persona < 1) {
                Flight::json(ResponseFormatter::unauthorized(), 401);
                return;
            }

            $pdo = self::getDb();
            $stmt = $pdo->prepare("
                SELECT 
                    b.cve_bien,
                    b.nombre,
                    b.codigo_barras,
                    b.nfc,
                    b.no_serie,
                    b.codigo_qr,
                    b.estado_fisico,
                    b.estado_prestamo,
                    b.cve_aula,
                    a.nombre AS nombre_aula,
                    b.fecha_registro,
                    b.foto_url,
                    b.foto_drive_id,
                    m.nombre_modelo AS modelo,
                    mar.nombre_marca AS marca,
                    CONCAT(pe.nombre, ' ', COALESCE(pe.apellido_paterno, ''), ' ', COALESCE(pe.apellido_materno, '')) AS nombre_encargado
                FROM bienes b
                LEFT JOIN aula a ON b.cve_aula = a.cve_aula
                LEFT JOIN profesor p_aula ON a.cve_profesor = p_aula.cve_profesor
                LEFT JOIN modelos m ON b.cve_modelo = m.cve_modelo
                LEFT JOIN marcas mar ON m.cve_marca = mar.cve_marca
                LEFT JOIN persona pe ON b.cve_encargado = pe.cve_persona
                WHERE (p_aula.cve_persona = :id OR b.cve_encargado = :id)
                  AND b.activo = true
                ORDER BY b.nombre ASC
            ");
            $stmt->execute([':id' => $id_persona]);
            $inventario = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Flight::json(ResponseFormatter::success($inventario));
        } catch (\Exception $e) {
            Logger::error('Profesor listarInventario', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }
    /**
     * GET /api/v1/profesor/bien/@id
     * Obtiene los detalles completos de un bien específico por su ID.
     */
    public static function getBienDetalle(int $id): void
    {
        try {
            $id_persona = self::resolvePersonaId();
            if ($id_persona < 1) {
                Flight::json(ResponseFormatter::unauthorized('Usuario no identificado'), 401);
                return;
            }

            $pdo = self::getDb();
 
            $stmt = $pdo->prepare("
                SELECT 
                    b.cve_bien,
                    b.nombre,
                    b.codigo_barras,
                    b.nfc,
                    b.codigo_qr,
                    b.no_serie,
                    b.no_factura,
                    b.descripcion,
                    b.costo_unitario,
                    b.estado_fisico,
                    b.estado_prestamo,
                    b.activo,
                    b.fecha_registro,
                    b.foto_url,
                    b.foto_drive_id,
                    m.cve_modelo,
                    m.nombre_modelo,
                    mar.cve_marca,
                    mar.nombre_marca,
                    b.cve_aula,
                    a.nombre as nombre_aula,
                    e.cve_edificio,
                    e.nombre as nombre_edificio,
                    art.cve_articulo,
                    fam.cve_familia,
                    fam.cve_tipo,
                    fam.nombre as nombre_familia,
                    tb.nombre as nombre_tipo,
                    CONCAT(pe.nombre, ' ', COALESCE(pe.apellido_paterno, ''), ' ', COALESCE(pe.apellido_materno, '')) as nombre_encargado
                FROM bienes b
                LEFT JOIN modelos m ON b.cve_modelo = m.cve_modelo
                LEFT JOIN marcas mar ON m.cve_marca = mar.cve_marca
                LEFT JOIN aula a ON b.cve_aula = a.cve_aula
                LEFT JOIN profesor p_aula ON a.cve_profesor = p_aula.cve_profesor
                LEFT JOIN edificio e ON a.cve_edificio = e.cve_edificio
                LEFT JOIN articulos art ON b.cve_articulo = art.cve_articulo
                LEFT JOIN familias_articulos fam ON art.cve_familia = fam.cve_familia
                LEFT JOIN tipos_bien tb ON fam.cve_tipo = tb.cve_tipo
                LEFT JOIN persona pe ON b.cve_encargado = pe.cve_persona
                WHERE b.cve_bien = :id
                  AND b.activo = true
                  AND (p_aula.cve_persona = :persona OR b.cve_encargado = :persona)
            ");
            $stmt->execute([':id' => $id, ':persona' => $id_persona]);
 
            $bien = $stmt->fetch(PDO::FETCH_ASSOC);
 
            if (!$bien) {
                Flight::json(ResponseFormatter::error("No se encontró ningún bien con el ID: $id", 404), 404);
                return;
            }
 
            Logger::info("Detalle de bien consultado (Profesor)", ['cve_bien' => $id]);
 
            Flight::json(ResponseFormatter::success($bien));
 
        } catch (\Exception $e) {
            Logger::error("Error al obtener detalle del bien", ['cve_bien' => $id, 'error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    /**
     * POST /api/v1/profesor/inventario
     * Registrar un nuevo bien en un aula del profesor.
     * Valida que el aula pertenezca al profesor autenticado.
     */
    public static function registrarBien(): void
    {
        try {
            $id_persona = self::resolvePersonaId();
            if ($id_persona < 1) {
                Flight::json(ResponseFormatter::unauthorized('Usuario no identificado'), 401);
                return;
            }

            $data = json_decode(file_get_contents('php://input'), true);

            // -----------------------------------------------------------------
            // VALIDACIÓN
            // -----------------------------------------------------------------
            $errors = [];

            if (empty($data['nombre'])) {
                $errors[] = ['field' => 'nombre', 'message' => 'El nombre del bien es obligatorio'];
            }
            if (empty($data['cve_aula'])) {
                $errors[] = ['field' => 'cve_aula', 'message' => 'El aula es obligatoria'];
            }
            if (empty($data['no_serie'])) {
                $errors[] = ['field' => 'no_serie', 'message' => 'El número de serie es obligatorio'];
            }
            if (empty($data['cve_articulo'])) {
                $errors[] = ['field' => 'cve_articulo', 'message' => 'El artículo es obligatorio'];
            }
            if (empty($data['costo_unitario']) && $data['costo_unitario'] !== 0) {
                $errors[] = ['field' => 'costo_unitario', 'message' => 'El costo unitario es obligatorio'];
            }

            if (!empty($errors)) {
                Flight::json(ResponseFormatter::validationError($errors), 400);
                return;
            }

            $pdo = self::getDb();



            // -----------------------------------------------------------------
            // GENERAR CÓDIGO DE BARRAS (si no se envió uno manual)
            // -----------------------------------------------------------------
            $codigo_barras_final = $data['codigo_barras'] ?? null;

            if (empty($codigo_barras_final) && !empty($data['cve_tipo']) && !empty($data['cve_familia']) && !empty($data['cve_articulo']) && !empty($data['identificador'])) {
                $codigo_barras_final = \app\controllers\BarcodeController::generarCodigoBarrasInterno(
                    (int)$data['cve_tipo'],
                    (int)$data['cve_familia'],
                    (int)$data['cve_articulo'],
                    (string)$data['identificador']
                );
            }

            // -----------------------------------------------------------------
            // INSERCIÓN EN BASE DE DATOS
            // -----------------------------------------------------------------
            $pdo->beginTransaction();

            $cveModelo = !empty($data['cve_modelo']) ? (int)$data['cve_modelo'] : null;

            $stmt = $pdo->prepare("
                INSERT INTO bienes (
                    nombre,
                    codigo_barras,
                    nfc,
                    codigo_qr,
                    no_serie,
                    no_factura,
                    descripcion,
                    cve_modelo,
                    cve_articulo,
                    costo_unitario,
                    cve_aula,
                    cve_encargado,
                    estado_fisico,
                    estado_prestamo,
                    foto_url,
                    foto_drive_id
                ) VALUES (
                    :nombre,
                    :codigo_barras,
                    :nfc,
                    :codigo_qr,
                    :no_serie,
                    :no_factura,
                    :descripcion,
                    :cve_modelo,
                    :cve_articulo,
                    :costo_unitario,
                    :cve_aula,
                    :cve_encargado,
                    :estado_fisico,
                    :estado_prestamo,
                    :foto_url,
                    :foto_drive_id
                ) RETURNING cve_bien
            ");

            $stmt->execute([
                ':nombre'         => $data['nombre'],
                ':codigo_barras'  => $codigo_barras_final,
                ':nfc'            => $data['nfc'] ?? null,
                ':codigo_qr'      => $data['codigo_qr'] ?? null,
                ':no_serie'       => $data['no_serie'],
                ':no_factura'     => $data['no_factura'],
                ':descripcion'    => $data['descripcion'] ?? null,
                ':cve_modelo'     => $cveModelo,
                ':cve_articulo'   => (int)$data['cve_articulo'],
                ':costo_unitario' => (float)$data['costo_unitario'],
                ':cve_aula'       => (int)$data['cve_aula'],
                ':cve_encargado'  => $id_persona,
                ':estado_fisico'  => $data['estado_fisico'] ?? 'bueno',
                ':estado_prestamo' => $data['estado_prestamo'] ?? 'disponible',
                ':foto_url'       => $data['foto_url'] ?? null,
                ':foto_drive_id'  => $data['foto_drive_id'] ?? null
            ]);

            $resultado = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$resultado) {
                throw new \Exception("Error al recuperar el ID del bien registrado.");
            }
            $nuevoCveBien = (int)$resultado['cve_bien'];

            $pdo->commit();

            Logger::info('Profesor registró bien', [
                'cve_bien' => $nuevoCveBien,
                'nombre' => $data['nombre'],
                'cve_aula' => $data['cve_aula'],
                'id_persona' => $id_persona
            ]);

            Flight::json(ResponseFormatter::success([
                'cve_bien' => $nuevoCveBien,
                'nombre' => $data['nombre']
            ]), 201);

        } catch (\Exception $e) {
            if (isset($pdo) && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Logger::error('Profesor registrarBien', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    /**
     * PUT /api/v1/profesor/inventario/@id
     * Actualizar los datos de un bien existente (Profesor)
     */
    public static function actualizarBien(int $cve_bien): void
    {
        try {
            $id_persona = self::resolvePersonaId();
            if ($id_persona < 1) {
                Flight::json(ResponseFormatter::unauthorized('Usuario no identificado'), 401);
                return;
            }

            $pdo = self::getDb();

            $stmtCheck = $pdo->prepare("
                SELECT b.cve_bien, b.codigo_barras 
                FROM bienes b
                LEFT JOIN aula a ON b.cve_aula = a.cve_aula
                LEFT JOIN profesor p_aula ON a.cve_profesor = p_aula.cve_profesor
                WHERE b.cve_bien = :cve_bien 
                  AND (p_aula.cve_persona = :id_persona OR b.cve_encargado = :id_persona)
            ");
            $stmtCheck->execute([
                ':cve_bien' => $cve_bien,
                ':id_persona' => $id_persona
            ]);
            $bien_existente = $stmtCheck->fetch();

            if (!$bien_existente) {
                Flight::json(ResponseFormatter::error('El bien no existe o no tienes permisos para editarlo', 403), 403);
                return;
            }

            $data = json_decode(file_get_contents('php://input'), true);
            $errors = [];

            if (empty($data['nombre'])) {
                $errors[] = ['field' => 'nombre', 'message' => 'El nombre del bien es obligatorio'];
            }
            if (empty($data['cve_aula'])) {
                $errors[] = ['field' => 'cve_aula', 'message' => 'El aula es obligatoria'];
            }
            if (empty($data['no_serie'])) {
                $errors[] = ['field' => 'no_serie', 'message' => 'El número de serie es obligatorio'];
            }
            if (empty($data['cve_articulo'])) {
                $errors[] = ['field' => 'cve_articulo', 'message' => 'El artículo es obligatorio'];
            }
            if (empty($data['costo_unitario']) && !isset($data['costo_unitario'])) {
                $errors[] = ['field' => 'costo_unitario', 'message' => 'El costo unitario es obligatorio'];
            }

            if (!empty($errors)) {
                Flight::json(ResponseFormatter::validationError($errors), 400);
                return;
            }

            $pdo->beginTransaction();

            $cveMarca = !empty($data['cve_marca']) ? (int)$data['cve_marca'] : null;
            $cveModelo = !empty($data['cve_modelo']) ? (int)$data['cve_modelo'] : null;

            if (!empty($data['nombre_marca'])) {
                $stmtMarca = $pdo->prepare("SELECT cve_marca FROM marcas WHERE nombre_marca = :nombre");
                $stmtMarca->execute([':nombre' => $data['nombre_marca']]);
                $marcaExistente = $stmtMarca->fetch();

                if ($marcaExistente) {
                    $cveMarca = $marcaExistente['cve_marca'];
                } else {
                    $stmtInsMarca = $pdo->prepare("INSERT INTO marcas (nombre_marca) VALUES (:nombre) RETURNING cve_marca");
                    $stmtInsMarca->execute([':nombre' => $data['nombre_marca']]);
                    $cveMarca = $stmtInsMarca->fetch()['cve_marca'];
                }
            }

            if (!empty($data['nombre_modelo'])) {
                $stmtModelo = $pdo->prepare("
                    SELECT cve_modelo FROM modelos 
                    WHERE nombre_modelo = :nombre 
                    AND (cve_marca = :cve_marca OR (:cve_marca IS NULL AND cve_marca IS NULL))
                ");
                $stmtModelo->execute([
                    ':nombre' => $data['nombre_modelo'],
                    ':cve_marca' => $cveMarca
                ]);
                $modeloExistente = $stmtModelo->fetch();

                if ($modeloExistente) {
                    $cveModelo = $modeloExistente['cve_modelo'];
                } else {
                    $stmtInsModelo = $pdo->prepare("
                        INSERT INTO modelos (nombre_modelo, cve_marca, descripcion) 
                        VALUES (:nombre, :cve_marca, :desc) 
                        RETURNING cve_modelo
                    ");
                    $stmtInsModelo->execute([
                        ':nombre' => $data['nombre_modelo'],
                        ':cve_marca' => $cveMarca,
                        ':desc' => $data['descripcion_modelo'] ?? null
                    ]);
                    $cveModelo = $stmtInsModelo->fetch()['cve_modelo'];
                }
            }

            $codigo_barras_final = null;
            if (!empty($data['identificador']) && !empty($data['cve_tipo']) && !empty($data['cve_familia']) && !empty($data['cve_articulo'])) {
                $codigo_barras_final = \app\controllers\BarcodeController::generarCodigoBarrasInterno(
                    (int)$data['cve_tipo'],
                    (int)$data['cve_familia'],
                    (int)$data['cve_articulo'],
                    (string)$data['identificador']
                );
            } else {
                $codigo_barras_final = $data['codigo_barras'] ?? $data['nfc'] ?? null;
            }

            if (empty($codigo_barras_final)) {
                $codigo_barras_final = $bien_existente['codigo_barras'];
            }

            $stmt = $pdo->prepare("
                UPDATE bienes SET
                    nombre = :nombre,
                    codigo_barras = :codigo_barras,
                    nfc = :nfc,
                    codigo_qr = :codigo_qr,
                    no_serie = :no_serie,
                    no_factura = :no_factura,
                    descripcion = :descripcion,
                    cve_modelo = :cve_modelo,
                    cve_articulo = :cve_articulo,
                    costo_unitario = :costo_unitario,
                    cve_aula = :cve_aula,
                    estado_fisico = :estado_fisico,
                    estado_prestamo = :estado_prestamo
                WHERE cve_bien = :cve_bien
            ");

            $stmt->execute([
                ':nombre'         => $data['nombre'],
                ':codigo_barras'  => $codigo_barras_final,
                ':nfc'            => $data['nfc'] ?? null,
                ':codigo_qr'      => $data['codigo_qr'] ?? null,
                ':no_serie'       => $data['no_serie'],
                ':no_factura'     => $data['no_factura'] ?? null,
                ':descripcion'    => $data['descripcion'] ?? null,
                ':cve_modelo'     => $cveModelo,
                ':cve_articulo'   => (int)$data['cve_articulo'],
                ':costo_unitario' => (float)$data['costo_unitario'],
                ':cve_aula'       => (int)$data['cve_aula'],
                ':estado_fisico'  => $data['estado_fisico'] ?? 'bueno',
                ':estado_prestamo' => $data['estado_prestamo'] ?? 'disponible',
                ':cve_bien'       => $cve_bien
            ]);

            $pdo->commit();

            Logger::info('Profesor actualizó bien', [
                'cve_bien' => $cve_bien,
                'nombre' => $data['nombre'],
                'profesor_id' => $id_persona
            ]);

            Flight::json(ResponseFormatter::success([
                'cve_bien' => $cve_bien,
                'mensaje' => 'Bien actualizado correctamente.'
            ]));

        } catch (\Exception $e) {
            if (isset($pdo) && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Logger::error('Profesor actualizarBien', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            Flight::json(ResponseFormatter::error('Error al actualizar el bien: ' . $e->getMessage()), 500);
        }
    }

    /**
     * GET /api/v1/profesor/prestamos/no-devueltos
     * Préstamos activos del profesor que aún no han sido devueltos.
     */
    public static function listarPrestamosNoDevueltos(): void
    {
        try {
            $id_persona = self::resolvePersonaId();
            if ($id_persona < 1) {
                Flight::json(ResponseFormatter::unauthorized(), 401);
                return;
            }

            $pdo = self::getDb();
            $stmt = $pdo->prepare("
                SELECT 
                    p.cve_prestamo,
                    p.fecha_solicitud,
                    p.fecha_devolucion_pactada,
                    p.estado_prestamo,
                    b.nombre AS nombre_bien,
                    a.nombre AS nombre_aula,
                    e.nombre AS nombre_edificio
                FROM prestamos p
                JOIN bienes b ON p.cve_bien = b.cve_bien
                LEFT JOIN aula a ON b.cve_aula = a.cve_aula
                LEFT JOIN edificio e ON a.cve_edificio = e.cve_edificio
                WHERE p.cve_persona_solicita = :id
                  AND p.estado_prestamo IN ('pendiente', 'aprobado', 'por_devolver')
                ORDER BY p.fecha_solicitud DESC
            ");
            $stmt->execute([':id' => $id_persona]);
            $prestamos = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Flight::json(ResponseFormatter::success($prestamos));
        } catch (\Exception $e) {
            Logger::error('Profesor listarPrestamosNoDevueltos', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    /**
     * GET /api/v1/profesor/movimientos
     * Historial de préstamos de bienes en las aulas del profesor.
     */
    public static function listarMovimientos(): void
    {
        try {
            $id_persona = self::resolvePersonaId();
            if ($id_persona < 1) {
                Flight::json(ResponseFormatter::unauthorized(), 401);
                return;
            }

            $pdo = self::getDb();
            $stmt = $pdo->prepare("
                SELECT 
                    NULL AS cve_movimiento,
                    b.cve_bien,
                    p.cve_prestamo,
                    b.nombre AS nombre_bien,
                    b.no_serie,
                    p.fecha_solicitud AS fecha_movimiento,
                    'Préstamo (Formato)' AS nombre_motivo,
                    per.nombre || ' ' || COALESCE(per.apellido_paterno, '') AS persona_accion,
                    p.observaciones,
                    a.nombre AS nombre_aula,
                    ed.nombre AS nombre_edificio
                FROM prestamos p
                JOIN bienes b ON p.cve_bien = b.cve_bien
                JOIN aula a ON b.cve_aula = a.cve_aula
                JOIN profesor pf ON a.cve_profesor = pf.cve_profesor
                JOIN persona per ON p.cve_persona_solicita = per.cve_persona
                LEFT JOIN edificio ed ON a.cve_edificio = ed.cve_edificio
                WHERE pf.cve_persona = :id_persona
                ORDER BY fecha_solicitud DESC
            ");
            $stmt->execute([':id_persona' => $id_persona]);
            $movimientos = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Flight::json(ResponseFormatter::success($movimientos));
        } catch (\Exception $e) {
            Logger::error('Profesor listarMovimientos', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    /**
     * GET /api/v1/profesor/reporte-bienes
     * Reporte completo de bienes en las aulas del profesor.
     */
    public static function listarBienesReporte(): void
    {
        try {
            $id_persona = self::resolvePersonaId();
            if ($id_persona < 1) {
                Flight::json(ResponseFormatter::unauthorized(), 401);
                return;
            }

            $pdo = self::getDb();
            $stmt = $pdo->prepare("
                SELECT 
                    b.cve_bien,
                    b.codigo_barras AS no_inventario,
                    b.nombre AS descripcion,
                    m.nombre_modelo AS modelo,
                    b.no_serie,
                    mar.nombre_marca AS marca,
                    b.costo_unitario,
                    b.no_factura,
                    a.nombre AS nombre_aula,
                    e.nombre AS nombre_edificio,
                    b.estado_fisico,
                    b.estado_prestamo,
                    b.codigo_qr,
                    b.nfc,
                    b.fecha_registro,
                    b.foto_url,
                    b.foto_drive_id
                FROM bienes b
                LEFT JOIN aula a ON b.cve_aula = a.cve_aula
                LEFT JOIN profesor pf ON a.cve_profesor = pf.cve_profesor
                LEFT JOIN modelos m ON b.cve_modelo = m.cve_modelo
                LEFT JOIN marcas mar ON m.cve_marca = mar.cve_marca
                LEFT JOIN edificio e ON a.cve_edificio = e.cve_edificio
                WHERE (pf.cve_persona = :id_persona OR b.cve_encargado = :id_persona) AND b.activo = true
                ORDER BY a.nombre, b.nombre
            ");
            $stmt->execute([':id_persona' => $id_persona]);
            $bienes = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Flight::json(ResponseFormatter::success($bienes));
        } catch (\Exception $e) {
            Logger::error('Profesor listarBienesReporte', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    /**
     * GET /api/v1/profesor/estadisticas/valor-por-aula
     * Valor monetario total del inventario por aula (limitado al profesor).
     */
    public static function getValorPorAula(): void
    {
        try {
            $pdo = self::getDb();
            $user = Flight::get('user');
            $id_persona = $user->cve_persona ?? 0;

            $stmt = $pdo->prepare("
                SELECT 
                    a.cve_aula,
                    a.nombre AS nombre_aula,
                    COUNT(b.cve_bien) AS total_bienes,
                    CAST(SUM(COALESCE(b.costo_unitario, 0)) AS FLOAT) AS valor_total
                FROM bienes b
                JOIN aula a ON b.cve_aula = a.cve_aula
                JOIN profesor pf ON a.cve_profesor = pf.cve_profesor
                WHERE pf.cve_persona = :id_persona AND b.activo = true
                GROUP BY a.cve_aula, a.nombre
                ORDER BY valor_total DESC
            ");
            $stmt->execute([':id_persona' => $id_persona]);
            $resultado = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Flight::json(ResponseFormatter::success($resultado));
        } catch (\Exception $e) {
            Logger::error('Profesor getValorPorAula', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    /**
     * GET /api/v1/profesor/estadisticas/estado-fisico
     * Conteo de bienes por estado fisico (limitado al profesor).
     */
    public static function getEstadoFisico(): void
    {
        try {
            $pdo = self::getDb();
            $user = Flight::get('user');
            $id_persona = $user->cve_persona ?? 0;

            $stmt = $pdo->prepare("
                SELECT b.estado_fisico, COUNT(*) as total
                FROM bienes b
                LEFT JOIN aula a ON b.cve_aula = a.cve_aula
                LEFT JOIN profesor pf ON a.cve_profesor = pf.cve_profesor
                WHERE (pf.cve_persona = :id_persona OR b.cve_encargado = :id_persona)
                  AND b.activo = true
                GROUP BY b.estado_fisico
                ORDER BY total DESC
            ");
            $stmt->execute([':id_persona' => $id_persona]);
            $resultado = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Flight::json(ResponseFormatter::success($resultado));
        } catch (\Exception $e) {
            Logger::error('Profesor getEstadoFisico', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    /**
     * GET /api/v1/profesor/estadisticas/estado-prestamo
     * Conteo de bienes por estado de prestamo (limitado al profesor).
     */
    public static function getEstadoPrestamo(): void
    {
        try {
            $pdo = self::getDb();
            $user = Flight::get('user');
            $id_persona = $user->cve_persona ?? 0;

            $stmt = $pdo->prepare("
                SELECT b.estado_prestamo, COUNT(*) as total
                FROM bienes b
                LEFT JOIN aula a ON b.cve_aula = a.cve_aula
                LEFT JOIN profesor pf ON a.cve_profesor = pf.cve_profesor
                WHERE (pf.cve_persona = :id_persona OR b.cve_encargado = :id_persona)
                  AND b.activo = true
                GROUP BY b.estado_prestamo
                ORDER BY total DESC
            ");
            $stmt->execute([':id_persona' => $id_persona]);
            $resultado = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Flight::json(ResponseFormatter::success($resultado));
        } catch (\Exception $e) {
            Logger::error('Profesor getEstadoPrestamo', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }
}
