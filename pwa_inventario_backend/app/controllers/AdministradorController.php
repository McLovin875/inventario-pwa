<?php

namespace app\controllers;

use Flight;
use PDO;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use App\Lib\ResponseFormatter;
use App\Lib\Logger;
use App\Lib\NotFoundException;
use App\Lib\UnauthorizedException;
use App\Lib\ValidationException;

/**
 * AdministradorController - Módulo de Administración de Inventario
 *
 * Endpoints disponibles:
 * - GET  /api/v1/administrador/inventario  -> Retorna todos los bienes (protegido)
 * - POST /api/v1/administrador/inventario         -> Registrar un bien (protegido)
 * - POST /api/v1/administrador/aulas              -> Registrar un aula (protegido)
 * - GET  /api/v1/administrador/prestamos          -> Ver préstamos realizados (protegido)
 * - GET  /api/v1/administrador/prestamos/no-devueltos -> Ver préstamos vencidos (protegido)
 * - GET  /api/v1/administrador/inventario/mantenimiento -> Ver bienes en reparación (protegido)
 * - GET  /api/v1/administrador/inventario/bajas           -> Ver bienes dados de baja (protegido)
 * - GET  /api/v1/administrador/inventario/por-aula        -> Ver bienes por aula (protegido)
 * - POST /api/v1/administrador/prestamos/solicitar -> Solicitar préstamo (protegido)
 * - GET  /api/v1/administrador/estadisticas/estado-fisico -> Contar bienes por estado físico (protegido)
 * - POST /api/v1/administrador/auditorias          -> Registrar nueva auditoría (protegido)
 * - GET  /api/v1/administrador/auditorias          -> Ver auditorías realizadas (protegido)
 */
class AdministradorController
{
    // =========================================================================
    // CONEXIÓN A BASE DE DATOS
    // =========================================================================

    /**
     * Retorna una instancia PDO reutilizable.
     * Centraliza el require y la llamada a getPgConnection()
     * para no repetir código en cada método.
     */
    private static function getDb(): \PDO
    {
        require_once __DIR__ . '/../../config/database.php';
        return getPgInventarioConnection();
    }

    /**
     * GET /api/v1/administrador/inventario/detalle/@id
     *
     * Obtiene los detalles completos de un bien específico por su ID.
     */
    public static function getBienDetalle(int $id): void
    {
        try {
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
                    CONCAT(pe.nombre, ' ', pe.apellido_paterno, ' ', pe.apellido_materno) as nombre_encargado
                FROM bienes b
                LEFT JOIN modelos m ON b.cve_modelo = m.cve_modelo
                LEFT JOIN marcas mar ON m.cve_marca = mar.cve_marca
                LEFT JOIN aula a ON b.cve_aula = a.cve_aula
                LEFT JOIN edificio e ON a.cve_edificio = e.cve_edificio
                LEFT JOIN articulos art ON b.cve_articulo = art.cve_articulo
                LEFT JOIN familias_articulos fam ON art.cve_familia = fam.cve_familia
                LEFT JOIN tipos_bien tb ON fam.cve_tipo = tb.cve_tipo
                LEFT JOIN profesor pr ON a.cve_profesor = pr.cve_profesor
                LEFT JOIN persona pe ON pr.cve_persona = pe.cve_persona
                WHERE b.cve_bien = :id
            ");
            $stmt->execute([':id' => $id]);
 
            $bien = $stmt->fetch(PDO::FETCH_ASSOC);
 
            if (!$bien) {
                Flight::json(ResponseFormatter::error("No se encontró ningún bien con el ID: $id", 404), 404);
                return;
            }
 
            Logger::info("Detalle de bien consultado", ['cve_bien' => $id]);
 
            Flight::json(ResponseFormatter::success($bien));
 
        } catch (\Exception $e) {
            Logger::error("Error al obtener detalle del bien", ['cve_bien' => $id, 'error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    public static function inventarioGeneral(): void
    {
        try {
            $pdo = self::getDb();

            $page = max(1, (int)($_GET['page'] ?? 1));
            $limit = min(100, max(1, (int)($_GET['limit'] ?? 50)));
            $offset = ($page - 1) * $limit;

            //Obtener cve_persona del token JWT
            $cve_persona = self::getPersonaFromToken();

            //Si es Admin, filtrar por suAdscripción
            $filtroAdscripcion = '';
            $params = [];

            if ($cve_persona) {
                //Buscar laAdscripción del usuario
                $stmtAds = $pdo->prepare("
                    SELECT ap.cve_adscripcion
                    FROM adscripcion_persona ap
                    WHERE ap.cve_persona = :cve_persona AND ap.activo = TRUE
                ");
                $stmtAds->execute([':cve_persona' => $cve_persona]);
                $cve_adscripcion = $stmtAds->fetchColumn();

                if ($cve_adscripcion) {
                    //Filtrar bienes por las aulas de esaAdscripción
                    $filtroAdscripcion = "AND a.cve_adscripcion = :cve_adscripcion";
                    $params[':cve_adscripcion'] = $cve_adscripcion;
                }
            }

            $sqlCount = "
                SELECT COUNT(*)
                FROM bienes b
                LEFT JOIN aula a ON b.cve_aula = a.cve_aula
                WHERE b.activo = true
                $filtroAdscripcion
            ";
            $stmtCount = $pdo->prepare($sqlCount);
            $stmtCount->execute($params);
            $total = (int) $stmtCount->fetchColumn();

            $params[':limit'] = $limit;
            $params[':offset'] = $offset;

            $sql = "
                SELECT
                    b.cve_bien,
                    b.nombre,
                    b.codigo_barras,
                    b.nfc,
                    b.codigo_qr,
                    b.no_serie,
                    b.no_factura,
                    b.descripcion,
                    b.cve_modelo,
                    b.cve_articulo,
                    b.costo_unitario,
                    b.cve_aula,
                    a.nombre as nombre_aula,
                    b.estado_fisico,
                    b.estado_prestamo,
                    b.activo,
                    b.fecha_registro,
                    b.foto_url,
                    b.foto_drive_id,
                    e.nombre as nombre_edificio,
                    m.nombre_modelo AS modelo,
                    mar.nombre_marca AS marca,
                    CONCAT(pe.nombre, ' ', COALESCE(pe.apellido_paterno, ''), ' ', COALESCE(pe.apellido_materno, '')) AS nombre_encargado
                FROM bienes b
                LEFT JOIN aula a ON b.cve_aula = a.cve_aula
                LEFT JOIN edificio e ON a.cve_edificio = e.cve_edificio
                LEFT JOIN modelos m ON b.cve_modelo = m.cve_modelo
                LEFT JOIN marcas mar ON m.cve_marca = mar.cve_marca
                LEFT JOIN persona pe ON b.cve_encargado = pe.cve_persona
                WHERE b.activo = true
                $filtroAdscripcion
                ORDER BY b.nombre ASC
                LIMIT :limit OFFSET :offset
            ";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            $bienes = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Logger::info("Inventario general consultado", ['total' => $total, 'page' => $page, 'limit' => $limit, 'cve_persona' => $cve_persona]);

            Flight::json(ResponseFormatter::paginated($bienes, $page, $limit, $total));
        } catch (\Exception $e) {
            Logger::error("Error al obtener inventario general", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    /**
     * GET /api/v1/administrador/aulas
     * 
     * Retorna las aulas de la adscripción del administrador logueado,
     * con la misma estructura que listarAulas() del profesor
     * (nombre_edificio, tipo_aula, capacidad, total_bienes).
     */
    public static function listarAulas(): void
    {
        try {
            $user = Flight::get('user');
            $cvePersona = $user->cve_persona ?? null;

            if (!$cvePersona) {
                Flight::json(ResponseFormatter::unauthorized('No se pudo identificar al usuario'), 401);
                return;
            }

            $pdo = self::getDb();

            // Obtener la adscripción del administrador
            $stmtAds = $pdo->prepare("
                SELECT ap.cve_adscripcion
                FROM adscripcion_persona ap
                WHERE ap.cve_persona = :cve_persona AND ap.activo = TRUE
            ");
            $stmtAds->execute([':cve_persona' => $cvePersona]);
            $cveAdscripcion = $stmtAds->fetchColumn();

            // Si tiene adscripción, filtrar aulas por ella; si no, traer todas
            $filtro = $cveAdscripcion ? 'WHERE a.cve_adscripcion = :cve_adscripcion' : '';
            $params = $cveAdscripcion ? [':cve_adscripcion' => $cveAdscripcion] : [];

            $stmt = $pdo->prepare("
                SELECT
                    a.cve_aula,
                    a.nombre AS nombre_aula,
                    a.capacidad,
                    e.nombre AS nombre_edificio,
                    ta.nombre AS tipo_aula,
                    CONCAT(pe.nombre, ' ', pe.apellido_paterno) AS nombre_encargado,
                    COUNT(b.cve_bien) AS total_bienes
                FROM aula a
                LEFT JOIN edificio e ON a.cve_edificio = e.cve_edificio
                LEFT JOIN tipo_aula ta ON a.cve_tipo_aula = ta.cve_tipo_aula
                LEFT JOIN profesor pr ON a.cve_profesor = pr.cve_profesor
                LEFT JOIN persona pe ON pr.cve_persona = pe.cve_persona
                LEFT JOIN bienes b ON b.cve_aula = a.cve_aula AND b.activo = true
                $filtro
                GROUP BY a.cve_aula, a.nombre, a.capacidad, e.nombre, ta.nombre, pe.nombre, pe.apellido_paterno
                ORDER BY e.nombre ASC, a.nombre ASC
            ");
            $stmt->execute($params);
            $aulas = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Logger::info('Admin listarAulas', ['cve_persona' => $cvePersona, 'total' => count($aulas)]);
            Flight::json(ResponseFormatter::success($aulas));

        } catch (\Exception $e) {
            Logger::error('Admin listarAulas', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    /**
     * GET /api/v1/administrador/inventario-individual
     * 
     * Retorna los bienes asignados a las aulas de la adscripción del administrador.
     */
    public static function inventarioIndividual(): void
    {
        try {
            $pdo = self::getDb();
            $user = Flight::get('user');
            $idPersona = $user->cve_persona ?? null;

            if (!$idPersona) {
                Flight::json(ResponseFormatter::error("No se pudo identificar la persona del usuario logueado"), 401);
                return;
            }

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
                    b.cve_aula,
                    a.nombre as nombre_aula,
                    b.estado_fisico,
                    b.estado_prestamo,
                    b.activo,
                    b.fecha_registro,
                    b.foto_url,
                    b.foto_drive_id,
                    m.nombre_modelo AS modelo,
                    mar.nombre_marca AS marca,
                    CONCAT(pe.nombre, ' ', COALESCE(pe.apellido_paterno, ''), ' ', COALESCE(pe.apellido_materno, '')) AS nombre_encargado
                FROM bienes b
                JOIN aula a ON b.cve_aula = a.cve_aula
                JOIN profesor pr ON a.cve_profesor = pr.cve_profesor
                LEFT JOIN modelos m ON b.cve_modelo = m.cve_modelo
                LEFT JOIN marcas mar ON m.cve_marca = mar.cve_marca
                LEFT JOIN persona pe ON b.cve_encargado = pe.cve_persona
                WHERE pr.cve_persona = :id_persona
                AND b.activo = true
                ORDER BY b.nombre ASC
            ");
            $stmt->execute([':id_persona' => $idPersona]);

            $bienes = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Logger::info("Inventario individual consultado", ['id_persona' => $idPersona, 'total' => count($bienes)]);

            Flight::json(ResponseFormatter::success($bienes));
        } catch (\Exception $e) {
            Logger::error("Error al obtener inventario individual", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    /**
     * Obtiene el cve_persona del token JWT
     */
    private static function getPersonaFromToken(): ?int
    {
        try {
            $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
            if (preg_match('/^Bearer\s+(.+)$/', $authHeader, $matches)) {
                $token = $matches[1];
                $secret = $_ENV['API_KEY'] ?? 'clave_secreta_para_desarrollo_32chars';
                $decoded = JWT::decode($token, new Key($secret, 'HS256'));
                return $decoded->cve_persona ?? null;
            }
        } catch (\Exception $e) {
            //Token inválido o no presente
        }
        return null;
    }

    public static function registrarBien(): void
    {
        try {
            $data = json_decode(file_get_contents('php://input'), true);

            // -----------------------------------------------------------------
            // VALIDACIÓN
            // -----------------------------------------------------------------
            $errors = [];

            if (empty($data['nombre'])) {
                $errors[] = ['field' => 'nombre', 'message' => 'El nombre del bien es obligatorio'];
            }
            
            $codigo_barras_final = $data['codigo_barras'] ?? null;

            if (empty($codigo_barras_final)) {
                if (empty($data['cve_tipo'])) {
                    $errors[] = ['field' => 'cve_tipo', 'message' => 'El tipo de bien (cve_tipo) es obligatorio para el código de barras'];
                }
                if (empty($data['cve_familia'])) {
                    $errors[] = ['field' => 'cve_familia', 'message' => 'La familia (cve_familia) es obligatoria para el código de barras'];
                }
                if (empty($data['cve_articulo'])) {
                    $errors[] = ['field' => 'cve_articulo', 'message' => 'El artículo (cve_articulo) es obligatorio'];
                }
                if (empty($data['identificador'])) {
                    $errors[] = ['field' => 'identificador', 'message' => 'El identificador es obligatorio para generar el código de barras'];
                }
            }

            if (!empty($errors)) {
                Flight::json(ResponseFormatter::validationError($errors), 400);
                return;
            }

            // -----------------------------------------------------------------
            // GENERACIÓN DEL CÓDIGO DE BARRAS (si no se envió uno manual)
            // -----------------------------------------------------------------
            if (empty($codigo_barras_final)) {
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
            $pdo = self::getDb();
            $pdo->beginTransaction();

            $cveModelo = !empty($data['cve_modelo']) ? (int)$data['cve_modelo'] : null;

            // 1. Procesar Marca dinámicamente si se envía nombre_marca
            $cveMarca = null;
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

            // 2. Procesar Modelo dinámicamente si se envía nombre_modelo
            if (!empty($data['nombre_modelo'])) {
                // Necesitamos una marca para el modelo. Si no se envió nombre_marca, pero sí cve_modelo,
                // tal vez no deberíamos hacer nada dinámico. Pero si se envía nombre_modelo,
                // intentamos asociarlo a la cveMarca detectada arriba.
                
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

            // -----------------------------------------------------------------
            // GENERAR CÓDIGO DE BARRAS (si no se envió uno manual)
            // -----------------------------------------------------------------
            $codigo_barras_final = $data['codigo_barras'] ?? $data['nfc'] ?? null;

            if (empty($codigo_barras_final) && !empty($data['cve_tipo']) && !empty($data['cve_familia']) && !empty($data['cve_articulo']) && !empty($data['identificador'])) {
                $codigo_barras_final = \app\controllers\BarcodeController::generarCodigoBarrasInterno(
                    (int)$data['cve_tipo'],
                    (int)$data['cve_familia'],
                    (int)$data['cve_articulo'],
                    (string)$data['identificador']
                );
            }

            if (empty($codigo_barras_final)) {
                $errors[] = ['field' => 'codigo_barras', 'message' => 'El código de barras o los datos para generarlo son obligatorios'];
            }

            if (!empty($errors)) {
                Flight::json(ResponseFormatter::validationError($errors), 400);
                return;
            }

            // 3. Insertar el Bien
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
                ':codigo_qr'      => $data['codigo_qr']      ?? null,
                ':no_serie'       => $data['no_serie']       ?? null,
                ':no_factura'     => $data['no_factura']     ?? null,
                ':descripcion'    => $data['descripcion']    ?? null,
                ':cve_modelo'     => $cveModelo,
                ':cve_articulo'   => !empty($data['cve_articulo']) ? (int)$data['cve_articulo'] : null,
                ':costo_unitario' => isset($data['costo_unitario']) ? (float)$data['costo_unitario'] : null,
                ':cve_aula'       => !empty($data['cve_aula'])     ? (int)$data['cve_aula']     : null,
                ':cve_encargado'  => !empty($data['cve_encargado']) ? (int)$data['cve_encargado'] : null,
                ':estado_fisico'  => $data['estado_fisico']  ?? 'bueno',
                ':estado_prestamo' => $data['estado_prestamo'] ?? 'disponible',
                ':foto_url'       => $data['foto_url'] ?? null,
                ':foto_drive_id'  => $data['foto_drive_id'] ?? null
            ]);

            $resultado = $stmt->fetch(PDO::FETCH_ASSOC);
            $nuevoCveBien = (int)$resultado['cve_bien'];

            // 4. Generación automática de código QR si no se proporcionó
            $codigoQrFinal = $data['codigo_qr'] ?? null;
            if (empty($codigoQrFinal)) {
                // Formato: URL del frontend para ver el bien
                $codigoQrFinal = "http://localhost:4200/bien/" . $nuevoCveBien;
                $stmtUpdateQr = $pdo->prepare("UPDATE bienes SET codigo_qr = :qr WHERE cve_bien = :id");
                $stmtUpdateQr->execute([':qr' => $codigoQrFinal, ':id' => $nuevoCveBien]);
            }

            $pdo->commit();

            // -----------------------------------------------------------------
            // AUDITORÍA Y RESPUESTA
            // -----------------------------------------------------------------
            Logger::info("Bien registrado", ['cve_bien' => $nuevoCveBien, 'nombre' => $data['nombre']]);

            Flight::json(ResponseFormatter::created([
                'cve_bien'      => $nuevoCveBien,
                'codigo_qr'     => $codigoQrFinal,
                'codigo_barras' => $codigo_barras_final,
                'cve_modelo'    => $cveModelo,
                'cve_marca'     => $cveMarca,
                'cve_tipo'      => $data['cve_tipo'] ?? null,
                'cve_familia'   => $data['cve_familia'] ?? null,
                'cve_articulo'  => $data['cve_articulo'] ?? null,
                'identificador' => $data['identificador'] ?? null
            ]), 201);

        } catch (\Exception $e) {
            if (isset($pdo) && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Logger::error("Error al registrar bien", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    /**
     * PUT /api/v1/administrador/inventario/@id
     * Actualizar los datos de un bien existente (Administrador)
     */
    public static function actualizarBien(int $cve_bien): void
    {
        try {
            $id_persona = (int) self::getPersonaFromToken();
            if ($id_persona < 1) {
                Flight::json(ResponseFormatter::unauthorized(), 401);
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
            if (empty($data['cve_encargado'])) {
                $errors[] = ['field' => 'cve_encargado', 'message' => 'El encargado es obligatorio'];
            }
            if (empty($data['costo_unitario']) && !isset($data['costo_unitario'])) {
                $errors[] = ['field' => 'costo_unitario', 'message' => 'El costo unitario es obligatorio'];
            }

            if (!empty($errors)) {
                Flight::json(ResponseFormatter::validationError($errors), 400);
                return;
            }

            $pdo = self::getDb();

            $stmtCheck = $pdo->prepare("SELECT cve_bien, codigo_barras FROM bienes WHERE cve_bien = :id");
            $stmtCheck->execute([':id' => $cve_bien]);
            $bien_existente = $stmtCheck->fetch();

            if (!$bien_existente) {
                Flight::json(ResponseFormatter::error('El bien especificado no existe o no se encontró', 404), 404);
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
                    cve_encargado = :cve_encargado,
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
                ':cve_encargado'  => (int)$data['cve_encargado'],
                ':estado_fisico'  => $data['estado_fisico'] ?? 'bueno',
                ':estado_prestamo' => $data['estado_prestamo'] ?? 'disponible',
                ':cve_bien'       => $cve_bien
            ]);

            $pdo->commit();

            Logger::info('Administrador actualizó bien', [
                'cve_bien' => $cve_bien,
                'nombre' => $data['nombre'],
                'admin_id' => $id_persona
            ]);

            Flight::json(ResponseFormatter::success([
                'cve_bien' => $cve_bien,
                'mensaje' => 'Bien actualizado correctamente.'
            ]));

        } catch (\Exception $e) {
            if (isset($pdo) && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Logger::error('Administrador actualizarBien', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            Flight::json(ResponseFormatter::error('Error al actualizar el bien: ' . $e->getMessage()), 500);
        }
    }

    public static function registrarAula(): void
    {
        try {
            $data = json_decode(file_get_contents('php://input'), true);

            // -----------------------------------------------------------------
            // Validación
            // -----------------------------------------------------------------
            $errors = [];

            if (empty($data['nombre'])) {
                $errors[] = ['field' => 'nombre', 'message' => 'El nombre del aula es requerido'];
            } elseif (strlen($data['nombre']) > 30) {
                $errors[] = ['field' => 'nombre', 'message' => 'El nombre no puede superar 30 caracteres'];
            }

            if (empty($data['cve_edificio'])) {
                $errors[] = ['field' => 'cve_edificio', 'message' => 'El edificio es requerido (cve_edificio)'];
            }
            if (empty($data['cve_tipo_aula'])) {
                $errors[] = ['field' => 'cve_tipo_aula', 'message' => 'El tipo de aula es requerido (cve_tipo_aula)'];
            }

            if (!empty($errors)) {
                Flight::json(ResponseFormatter::validationError($errors), 400);
                return;
            }

            $pdo = self::getDb();
            $pdo->beginTransaction();

            // Si se envió cve_persona (encargado), buscar su cve_profesor
            $cveProfesor = null;
            if (!empty($data['cve_persona'])) {
                $stmtProf = $pdo->prepare("SELECT cve_profesor FROM profesor WHERE cve_persona = :cve_p");
                $stmtProf->execute([':cve_p' => (int)$data['cve_persona']]);
                $cveProfesor = $stmtProf->fetchColumn() ?: null;
            }

            $stmt = $pdo->prepare("
                INSERT INTO aula (cve_edificio, cve_tipo_aula, cve_profesor, nombre, capacidad)
                VALUES (:cve_edificio, :cve_tipo_aula, :cve_profesor, :nombre, :capacidad)
                RETURNING cve_aula
            ");

            $stmt->execute([
                ':cve_edificio'     => (int)$data['cve_edificio'],
                ':cve_tipo_aula'    => (int)$data['cve_tipo_aula'],
                ':cve_profesor'     => $cveProfesor,
                ':nombre'           => $data['nombre'],
                ':capacidad'        => (!empty($data['capacidad']) || $data['capacidad'] === 0) ? (int)$data['capacidad'] : null
            ]);

            $nuevoCveAula = $stmt->fetch()['cve_aula'];

            $pdo->commit();

            // -----------------------------------------------------------------
            // Logging
            // -----------------------------------------------------------------
            Logger::info("Aula registrada", ['cve_aula' => $nuevoCveAula, 'nombre' => $data['nombre']]);

            Flight::json(ResponseFormatter::created([
                'cve_aula'  => $nuevoCveAula
            ]), 201);

        } catch (\Exception $e) {
            if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
            Logger::error("Error al registrar aula", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    /**
     * GET /api/v1/administrador/contexto
     * Perfil del administrador con contadores de su adscripción.
     */
    public static function contexto(): void
    {
        try {
            $user = Flight::get('user');
            $cvePersona = $user->cve_persona ?? null;
            if (!$cvePersona) {
                Flight::json(ResponseFormatter::unauthorized('No se pudo identificar al usuario'), 401);
                return;
            }

            $pdo = self::getDb();

            // Obtener adscripción del admin
            $stmtAds = $pdo->prepare("
                SELECT ap.cve_adscripcion
                FROM adscripcion_persona ap
                WHERE ap.cve_persona = :cve_persona AND ap.activo = TRUE
            ");
            $stmtAds->execute([':cve_persona' => $cvePersona]);
            $cveAdscripcion = $stmtAds->fetchColumn();

            // Datos del admin
            $stmt = $pdo->prepare("
                SELECT CONCAT(pe.nombre, ' ', pe.apellido_paterno, ' ', pe.apellido_materno) AS nombre_completo,
                       ad.nombre_adscripcion AS carrera
                FROM persona pe
                LEFT JOIN adscripcion_persona ap ON ap.cve_persona = pe.cve_persona AND ap.activo = TRUE
                LEFT JOIN adscripcion ad ON ad.cve_adscripcion = ap.cve_adscripcion
                WHERE pe.cve_persona = :cve_persona
            ");
            $stmt->execute([':cve_persona' => $cvePersona]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$row) {
                Flight::json(ResponseFormatter::notFound('Perfil de administrador'), 404);
                return;
            }

            // Contadores filtrados por adscripción
            $filtroAds = $cveAdscripcion ? "AND a.cve_adscripcion = :cve_adscripcion" : "";
            $params = $cveAdscripcion ? [':cve_adscripcion' => $cveAdscripcion] : [];

            $stmtCount = $pdo->prepare("
                SELECT
                    COUNT(DISTINCT b.cve_bien) AS bienes_total,
                    COUNT(DISTINCT pr.cve_prestamo) FILTER (WHERE pr.estado_prestamo = 'pendiente') AS prestamos_pendientes,
                    COUNT(DISTINCT pr.cve_prestamo) FILTER (WHERE pr.estado_prestamo IN ('aprobado', 'por_devolver')) AS prestamos_activos,
                    COUNT(DISTINCT b.cve_bien) FILTER (WHERE b.estado_fisico IN ('baja', 'Baja')) AS bienes_baja
                FROM bienes b
                LEFT JOIN aula a ON b.cve_aula = a.cve_aula
                LEFT JOIN prestamos pr ON pr.cve_bien = b.cve_bien
                WHERE b.activo = true
                $filtroAds
            ");
            $stmtCount->execute($params);
            $counts = $stmtCount->fetch(PDO::FETCH_ASSOC);

            Flight::json(ResponseFormatter::success(array_merge($row, [
                'cve_adscripcion' => $cveAdscripcion ? (int)$cveAdscripcion : null,
                'bienes_total' => (int)($counts['bienes_total'] ?? 0),
                'prestamos_pendientes' => (int)($counts['prestamos_pendientes'] ?? 0),
                'prestamos_activos' => (int)($counts['prestamos_activos'] ?? 0),
                'bienes_baja' => (int)($counts['bienes_baja'] ?? 0)
            ])));
        } catch (\Exception $e) {
            Logger::error('Administrador contexto', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    // =========================================================================
    // REPORTES Y ESTADÍSTICAS
    // =========================================================================

    public static function contarPorEstadoFisico(): void
    {
        try {
            $pdo = self::getDb();

            $stmt = $pdo->prepare("
                SELECT estado_fisico, COUNT(*) as total 
                FROM bienes 
                WHERE activo = true 
                GROUP BY estado_fisico
                ORDER BY total DESC
            ");
            $stmt->execute();
            
            $resultados = $stmt->fetchAll();

            Logger::info("Conteo de bienes por estado físico consultado");

            Flight::json(ResponseFormatter::success($resultados));

        } catch (\Exception $e) {
            Logger::error("Error al contar bienes por estado físico", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    public static function listarBienesPorAula(): void
    {
        try {
            $pdo = self::getDb();

            // Obtener cve_aula de query params (?cve_aula=X)
            $cve_aula = Flight::request()->query->cve_aula;

            $sql = "
                SELECT 
                    a.nombre as nombre_aula,
                    b.cve_bien,
                    b.nombre,
                    b.nfc,
                    b.codigo_barras,
                    b.no_serie,
                    b.estado_fisico,
                    b.estado_prestamo,
                    m.nombre_modelo as modelo,
                    mar.nombre_marca as marca,
                    b.foto_url,
                    b.foto_drive_id,
                    CONCAT(pe.nombre, ' ', pe.apellido_paterno, ' ', pe.apellido_materno) as nombre_encargado
                FROM bienes b
                JOIN aula a ON b.cve_aula = a.cve_aula
                LEFT JOIN modelos m ON b.cve_modelo = m.cve_modelo
                LEFT JOIN marcas mar ON m.cve_marca = mar.cve_marca
                LEFT JOIN profesor pr ON a.cve_profesor = pr.cve_profesor
                LEFT JOIN persona pe ON pr.cve_persona = pe.cve_persona
                WHERE b.activo = TRUE
            ";

            $params = [];
            if ($cve_aula) {
                $sql .= " AND a.cve_aula = :cve_aula";
                $params[':cve_aula'] = (int)$cve_aula;
            }

            $sql .= " ORDER BY a.nombre ASC, b.nombre ASC";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            
            $bienes_aula = $stmt->fetchAll();

            Logger::info("Listado de bienes por aula consultado", ['total' => count($bienes_aula)]);

            Flight::json(ResponseFormatter::success($bienes_aula));

        } catch (\Exception $e) {
            Logger::error("Error al listar bienes por aula", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }


    /**
     * GET /api/v1/administrador/bitacora-sistema
     *
     * Retorna los registros de la bitácora del sistema (audit_log con triggers).
     * Filtros opcionales: ?modulo=INVENTARIO, ?fecha_desde=YYYY-MM-DD, ?fecha_hasta=YYYY-MM-DD
     */
    public static function listarBitacoraSistema(): void
    {
        try {
            $pdo = self::getDb();

            $modulo = Flight::request()->query->modulo ?? null;
            $fechaDesde = Flight::request()->query->fecha_desde ?? date('Y-m-d', strtotime('-7 days'));
            $fechaHasta = Flight::request()->query->fecha_hasta ?? null;

            $sql = "
                SELECT
                    al.id,
                    al.created_at as fecha,
                    al.accion,
                    al.tabla,
                    al.registro_id,
                    al.modulo,
                    al.descripcion,
                    al.datos_anteriores,
                    al.datos_nuevos,
                    CONCAT(p.nombre, ' ', COALESCE(p.apellido_paterno, '')) as nombre_usuario
                FROM audit_log al
                LEFT JOIN usuarios u ON al.user_id = u.cve_usuario
                LEFT JOIN persona p ON u.cve_persona = p.cve_persona
                WHERE 1=1
            ";

            $params = [];

            if ($modulo) {
                $sql .= " AND al.modulo = :modulo";
                $params[':modulo'] = $modulo;
            }
            if ($fechaDesde) {
                $sql .= " AND al.created_at >= :fecha_desde";
                $params[':fecha_desde'] = $fechaDesde;
            }
            if ($fechaHasta) {
                $sql .= " AND al.created_at <= :fecha_hasta::date + INTERVAL '1 day'";
                $params[':fecha_hasta'] = $fechaHasta;
            }

            $sql .= " ORDER BY al.created_at DESC LIMIT 500";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

            Logger::info("Bitácora del sistema consultada", ['total' => count($rows), 'modulo' => $modulo]);

            Flight::json(ResponseFormatter::success($rows));

        } catch (\Exception $e) {
            Logger::error("Error al listar bitácora del sistema", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    /**
     * GET /api/v1/administrador/bienes
     *
     * Retorna todos los bienes activos con:
     *   - cve_bien
     *   - nombre del bien
     *   - ubicación: edificio + aula donde se encuentra
     *   - encargado: nombre completo del profesor asignado al aula
     */
    public static function listarTodosLosBienes(): void
    {
        try {
            $pdo = self::getDb();

            $page = max(1, (int)($_GET['page'] ?? 1));
            $limit = min(100, max(1, (int)($_GET['limit'] ?? 50)));
            $offset = ($page - 1) * $limit;

            $stmtCount = $pdo->prepare("
                SELECT COUNT(*) FROM bienes b WHERE b.activo = TRUE
            ");
            $stmtCount->execute();
            $total = (int) $stmtCount->fetchColumn();

            $stmt = $pdo->prepare("
                SELECT
                    b.cve_bien,
                    b.nombre                                         AS nombre_bien,
                    e.nombre                                         AS edificio,
                    a.nombre                                         AS aula,
                    TRIM(CONCAT(
                        p.nombre, ' ',
                        COALESCE(p.apellido_paterno, ''), ' ',
                        COALESCE(p.apellido_materno, '')
                    ))                                               AS encargado,
                    b.foto_url,
                    b.foto_drive_id
                FROM bienes b
                LEFT JOIN aula     a  ON b.cve_aula      = a.cve_aula
                LEFT JOIN edificio e  ON a.cve_edificio  = e.cve_edificio
                LEFT JOIN profesor pr ON a.cve_profesor  = pr.cve_profesor
                LEFT JOIN persona  p  ON pr.cve_persona  = p.cve_persona
                WHERE b.activo = TRUE
                ORDER BY b.nombre ASC
                LIMIT :limit OFFSET :offset
            ");
            $stmt->execute([':limit' => $limit, ':offset' => $offset]);

            $bienes = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Logger::info('Listado completo de bienes consultado', ['total' => $total, 'page' => $page, 'limit' => $limit]);

            Flight::json(ResponseFormatter::paginated($bienes, $page, $limit, $total));

        } catch (\Exception $e) {
            Logger::error('Error al listar todos los bienes', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    /**
     * GET /api/v1/administrador/bienes/buscar
     *
     * Busca bienes activos filtrando por uno o varios parámetros (query string):
     *   - encargado    → nombre completo o parcial del profesor encargado
     *   - ubicacion    → nombre parcial del edificio o del aula
     *   - codigo_qr    → URL exacta del código QR del bien
     *   - codigo_barras → código de barras exacto del bien
     *
     * Retorna: cve_bien (interno), nombre_bien, encargado, edificio, aula.
     * Si no se envía ningún filtro responde 400.
     */
    public static function buscarBienes(): void
    {
        try {
            $req = Flight::request()->query;

            $encargado     = $req->encargado     ?? null;
            $ubicacion     = $req->ubicacion     ?? null;
            $codigoQr      = $req->codigo_qr     ?? null;
            $codigoBarras  = $req->codigo_barras ?? null;

            // Al menos un filtro debe estar presente
            if (!$encargado && !$ubicacion && !$codigoQr && !$codigoBarras) {
                Flight::json(ResponseFormatter::error(
                    'Debes enviar al menos un filtro: encargado, ubicacion, codigo_qr o codigo_barras.',
                    'VALIDATION_ERROR'
                ), 400);
                return;
            }

            $pdo = self::getDb();

            // Base del SELECT — siempre la misma
            $sql = "
                SELECT
                    b.cve_bien,
                    b.nombre                                     AS nombre_bien,
                    TRIM(CONCAT(
                        p.nombre, ' ',
                        COALESCE(p.apellido_paterno, ''), ' ',
                        COALESCE(p.apellido_materno, '')
                    ))                                           AS encargado,
                    e.nombre                                     AS edificio,
                    a.nombre                                     AS aula,
                    b.foto_url,
                    b.foto_drive_id
                FROM bienes b
                LEFT JOIN aula     a  ON b.cve_aula      = a.cve_aula
                LEFT JOIN edificio e  ON a.cve_edificio  = e.cve_edificio
                LEFT JOIN profesor pr ON a.cve_profesor  = pr.cve_profesor
                LEFT JOIN persona  p  ON pr.cve_persona  = p.cve_persona
                WHERE b.activo = TRUE
            ";

            $params = [];

            // Filtro por encargado (ILIKE = case-insensitive, búsqueda parcial)
            if ($encargado) {
                $sql .= " AND CONCAT(p.nombre, ' ', COALESCE(p.apellido_paterno,''), ' ', COALESCE(p.apellido_materno,''))
                              ILIKE :encargado";
                $params[':encargado'] = '%' . $encargado . '%';
            }

            // Filtro por ubicación: busca en edificio O en aula (búsqueda parcial)
            if ($ubicacion) {
                $sql .= " AND (e.nombre ILIKE :ubicacion OR a.nombre ILIKE :ubicacion)";
                $params[':ubicacion'] = '%' . $ubicacion . '%';
            }

            // Filtro por URL del QR (exacto)
            if ($codigoQr) {
                $sql .= " AND b.codigo_qr = :codigo_qr";
                $params[':codigo_qr'] = $codigoQr;
            }

            // Filtro por código de barras (exacto)
            if ($codigoBarras) {
                $sql .= " AND b.codigo_barras = :codigo_barras";
                $params[':codigo_barras'] = $codigoBarras;
            }

            $sql .= " ORDER BY b.nombre ASC";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            $bienes = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Logger::info('Búsqueda de bienes realizada', [
                'filtros' => array_filter([
                    'encargado'     => $encargado,
                    'ubicacion'     => $ubicacion,
                    'codigo_qr'     => $codigoQr,
                    'codigo_barras' => $codigoBarras,
                ]),
                'total' => count($bienes),
            ]);

            Flight::json(ResponseFormatter::success($bienes));

        } catch (\Exception $e) {
            Logger::error('Error al buscar bienes', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }
}

