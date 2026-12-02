<?php

namespace app\controllers;

use Flight;
use PDO;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use app\Lib\ResponseFormatter;
use app\Lib\Logger;
use app\Lib\AuditLog;
use app\Lib\NotFoundException;
use app\Lib\UnauthorizedException;
use app\Lib\ValidationException;
use Dompdf\Dompdf;

class ReportesController
{
    private static function getDb(): \PDO
    {
        require_once __DIR__ . '/../../config/database.php';
        return getPgInventarioConnection();
    }

    /**
     * Un Profesor solo puede ver reportes de bienes de sus aulas o a su cargo.
     * Administrador y Director no se restringen aquí (el rol ya se validó en la ruta).
     */
    private static function profesorPuedeVerBien(PDO $pdo, int $idBien): bool
    {
        $user = Flight::get('user');
        if (($user->rol ?? '') !== 'Profesor') {
            return true;
        }
        $cvePersona = (int)($user->cve_persona ?? 0);
        if ($cvePersona < 1) {
            return false;
        }
        $stmt = $pdo->prepare("
            SELECT 1
            FROM bienes b
            LEFT JOIN aula a ON b.cve_aula = a.cve_aula
            LEFT JOIN profesor p_aula ON a.cve_profesor = p_aula.cve_profesor
            WHERE b.cve_bien = :id AND b.activo = true
              AND (p_aula.cve_persona = :persona OR b.cve_encargado = :persona)
        ");
        $stmt->execute([':id' => $idBien, ':persona' => $cvePersona]);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * Un Profesor solo puede ver movimientos de préstamos propios o de bienes
     * a su cargo. Administrador y Director no se restringen aquí.
     */
    private static function profesorPuedeVerPrestamo(PDO $pdo, int $idPrestamo): bool
    {
        $user = Flight::get('user');
        if (($user->rol ?? '') !== 'Profesor') {
            return true;
        }
        $cvePersona = (int)($user->cve_persona ?? 0);
        if ($cvePersona < 1) {
            return false;
        }
        $stmt = $pdo->prepare("
            SELECT 1
            FROM prestamos p
            JOIN bienes b ON p.cve_bien = b.cve_bien
            LEFT JOIN aula a ON b.cve_aula = a.cve_aula
            LEFT JOIN profesor p_aula ON a.cve_profesor = p_aula.cve_profesor
            WHERE p.cve_prestamo = :id
              AND (p.cve_persona_solicita = :persona
                   OR b.cve_encargado = :persona
                   OR p_aula.cve_persona = :persona)
        ");
        $stmt->execute([':id' => $idPrestamo, ':persona' => $cvePersona]);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * GET /api/v1/reportes/resguardo-individual/@id_persona
     * Obtiene la lista de bienes asignados a una persona específica
     * Soporta filtro opcional por id_aula
     */
    public static function getResguardoIndividual(int $id_persona, ?int $id_aula = null): void
    {
        try {
            $pdo = self::getDb();

            // Consultar bienes por dos vías:
            // 1. Bienes en aulas donde la persona es profesor encargado (si aplica)
            // 2. Bienes que la persona tiene bajo préstamo aprobado
            $params = [':id_persona' => $id_persona];
            $filtroAula = "";
            if ($id_aula) {
                $filtroAula = "AND au.cve_aula = :id_aula";
                $params[':id_aula'] = $id_aula;
            }

            $sql = "
                SELECT DISTINCT
                    b.cve_bien,
                    b.nombre AS descripcion_bien,
                    m.nombre_modelo,
                    ma.nombre_marca,
                    b.no_serie,
                    b.costo_unitario,
                    b.no_factura,
                    b.codigo_barras AS no_inventario,
                    b.estado_fisico,
                    au.cve_aula,
                    au.nombre AS nombre_aula
                FROM bienes b
                LEFT JOIN modelos m ON b.cve_modelo = m.cve_modelo
                LEFT JOIN marcas ma ON m.cve_marca = ma.cve_marca
                LEFT JOIN aula au ON b.cve_aula = au.cve_aula
                -- Unión con aulas asignadas al profesor
                LEFT JOIN profesor pf ON au.cve_profesor = pf.cve_profesor
                -- Unión con préstamos vigentes
                LEFT JOIN prestamos pres ON b.cve_bien = pres.cve_bien AND pres.estado_prestamo = 'aprobado' AND pres.fecha_devolucion_real IS NULL
                WHERE (
                    (pf.cve_persona = :id_persona $filtroAula)
                    OR 
                    (pres.cve_persona_solicita = :id_persona)
                )
                AND b.activo = true
                ORDER BY nombre_aula, descripcion_bien ASC
            ";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            $bienes = $stmt->fetchAll();

            if (empty($bienes)) {
                Logger::info("No se encontraron bienes para el resguardo", ['id_persona' => $id_persona, 'id_aula' => $id_aula]);
                Flight::json(ResponseFormatter::success([]), 200);
                return;
            }

            Logger::info("Resguardo individual consultado", [
                'id_persona' => $id_persona, 
                'id_aula' => $id_aula,
                'total_bienes' => count($bienes)
            ]);

            Flight::json(ResponseFormatter::success($bienes));

        } catch (\Exception $e) {
            Logger::error("Error al obtener resguardo individual", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

       /**
     * Obtiene exclusivamente los datos dinámicos del encabezado para un reporte.
     * Basado en la relación de persona, adscripción y su área académica/administrativa.
     */
    public static function getEncabezadoReporte(int $id_persona): void
    {
        try {
            $pdo = self::getDb();

            $stmt = $pdo->prepare("
                SELECT 
                    p.nombre,
                    p.apellido_paterno,
                    p.apellido_materno,
                    p.cve_persona,
                    COALESCE(tp.nombre, 'Personal') AS puesto,
                    COALESCE(ar.nombre, 'N/A') AS area_departamento,
                    COALESCE(ar.abreviatura, 'N/A') AS area_abreviatura,
                    COALESCE(ads.clave_adscripcion, 'N/A') AS clave_adscripcion,
                    COALESCE(ads.nombre_adscripcion, 'N/A') AS adscripcion,
                    COALESCE(fs.clave_siia, 'N/A') AS siia,
                    COALESCE(nr.no_resguardo, 'N/A') AS numero_resguardo,
                    CURRENT_TIMESTAMP AS fecha_generacion
                FROM persona p
                LEFT JOIN area ar ON p.cve_carrera = ar.cve_area
                LEFT JOIN profesor prof ON p.cve_persona = prof.cve_persona
                LEFT JOIN tipo_profesor tp ON prof.cve_tipo_profesor = tp.cve_tipo_profesor
                LEFT JOIN adscripcion_persona ap ON p.cve_persona = ap.cve_persona AND ap.activo = TRUE
                LEFT JOIN adscripcion ads ON ap.cve_adscripcion = ads.cve_adscripcion
                LEFT JOIN folio_siia fs ON p.cve_persona = fs.cve_persona AND fs.estado = TRUE
                LEFT JOIN numero_resguardo nr ON p.cve_persona = nr.cve_persona AND nr.estado = TRUE
                WHERE p.cve_persona = :id
            ");

            $stmt->execute([':id' => $id_persona]);
            $datos = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$datos) {
                // Si no se encuentra como persona laboral, al menos traer datos básicos de persona
                $stmtBasico = $pdo->prepare("SELECT nombre, apellido_paterno, apellido_materno FROM persona WHERE cve_persona = :id");
                $stmtBasico->execute([':id' => $id_persona]);
                $datos = $stmtBasico->fetch(PDO::FETCH_ASSOC);
                
                if (!$datos) {
                    Flight::json(ResponseFormatter::error("Persona no encontrada"), 404);
                    return;
                }
                // Rellenar campos faltantes para evitar errores en frontend
                $datos['area_departamento'] = 'N/A';
                $datos['puesto'] = 'Personal';
            }

            // Retornamos únicamente la data cruda de la DB
            Flight::json(ResponseFormatter::success($datos));

        } catch (\Exception $e) {
            Logger::error("Error al obtener encabezado dinámico", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    /**
     * GET /api/v1/reportes/encabezado-direccion/@id_persona
     * 
     * Obtiene exclusivamente el nombre de la carrera (desde tabla area)
     * y la adscripción para los reportes de dirección.
     */
    public static function getEncabezadoDireccion(int $id_persona): void
    {
        try {
            $pdo = self::getDb();

            $stmt = $pdo->prepare("
                SELECT 
                    COALESCE(ar.nombre, 'N/A') AS nombre_area,
                    COALESCE(ar.abreviatura, 'N/A') AS abreviatura
                FROM persona p
                LEFT JOIN area ar ON p.cve_carrera = ar.cve_area
                WHERE p.cve_persona = :id
            ");

            $stmt->execute([':id' => $id_persona]);
            $datos = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$datos) {
                Flight::json(ResponseFormatter::error("Persona no encontrada o sin datos de carrera/adscripción"), 404);
                return;
            }

            Flight::json(ResponseFormatter::success($datos));

        } catch (\Exception $e) {
            Logger::error("Error al obtener encabezado de dirección", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    /**
     * GET /api/v1/reportes/movimiento-interno-tabla/@id_prestamo
     * Obtiene la lista de bienes que integran el movimiento interno.
     */
    /**
     * GET /api/v1/reportes/movimiento-interno-completo/@id_prestamo
     * Obtiene toda la información dinámica para el formato de Movimientos Internos.
     */
    /**
     * GET /api/v1/reportes/movimiento-interno/@id_prestamo
     * 
     * Obtiene la información completa para el formato de Movimiento Interno,
     * incluyendo datos de Baja (quien entrega), Alta (quien recibe) y la lista de bienes.
     */
    public static function getMovimientoInterno(int $id_prestamo): void
    {
try {
            $pdo = self::getDb();

            if (!self::profesorPuedeVerPrestamo($pdo, $id_prestamo)) {
                Flight::json(ResponseFormatter::forbidden('No tienes permisos para consultar este movimiento'), 403);
                return;
            }

            // 1. Obtener datos del encabezado (Responsables y Datos del Movimiento)
            $stmtEncabezado = $pdo->prepare("
                SELECT 
                    -- RESPONSABLE - BAJA (Quien entrega)
                    COALESCE(p_baja.nombre, '') || ' ' || COALESCE(p_baja.apellido_paterno, '') || ' ' || COALESCE(p_baja.apellido_materno, '') AS nombre_baja,
                    COALESCE(ar_baja.nombre, 'N/A') AS area_baja,
                    COALESCE(ads_baja.nombre_adscripcion, 'N/A') AS adscripcion_baja,
                    COALESCE(fs_baja.clave_siia, 'N/A') AS siia_baja,
                    COALESCE(nr_baja.no_resguardo, 'N/A') AS resguardo_baja,
                    
                    -- RESPONSABLE - ALTA (Quien recibe)
                    COALESCE(p_alta.nombre, '') || ' ' || COALESCE(p_alta.apellido_paterno, '') || ' ' || COALESCE(p_alta.apellido_materno, '') AS nombre_alta,
                    COALESCE(ar_alta.nombre, 'N/A') AS area_alta,
                    COALESCE(ads_alta.nombre_adscripcion, 'N/A') AS adscripcion_alta,
                    COALESCE(fs_alta.clave_siia, 'N/A') AS siia_alta,
                    COALESCE(nr_alta.no_resguardo, 'N/A') AS resguardo_alta,
  
                    -- DATOS DEL MOVIMIENTO
                    pres.cve_prestamo AS no_resguardo_movimiento,
                    pres.estado_prestamo AS motivo_movimiento,
                    COALESCE(pres.observaciones, 'N/A') AS observaciones_movimiento,
                    TO_CHAR(pres.fecha_solicitud, 'DD/MM/YYYY') AS fecha_emision
                FROM prestamos pres
                JOIN bienes b ON pres.cve_bien = b.cve_bien
                JOIN aula au ON b.cve_aula = au.cve_aula
                
                -- Datos de quien recibe (Alta) - El solicitante del préstamo
                LEFT JOIN persona p_alta ON pres.cve_persona_solicita = p_alta.cve_persona
                LEFT JOIN adscripcion_persona ap_alta ON p_alta.cve_persona = ap_alta.cve_persona AND ap_alta.activo = TRUE
                LEFT JOIN adscripcion ads_alta ON ap_alta.cve_adscripcion = ads_alta.cve_adscripcion
                LEFT JOIN profesor prof_alta ON p_alta.cve_persona = prof_alta.cve_persona
                LEFT JOIN area ar_alta ON prof_alta.cve_area = ar_alta.cve_area
                LEFT JOIN folio_siia fs_alta ON p_alta.cve_persona = fs_alta.cve_persona AND fs_alta.estado = TRUE
                LEFT JOIN numero_resguardo nr_alta ON p_alta.cve_persona = nr_alta.cve_persona AND nr_alta.estado = TRUE
                
                -- Datos de quien entrega (Baja) - Resolución resiliente del dueño
                -- Intentar por cve_encargado del bien, y si no, por el profesor del aula
                LEFT JOIN profesor prof_aula ON au.cve_profesor = prof_aula.cve_profesor
                LEFT JOIN persona p_baja ON p_baja.cve_persona = COALESCE(b.cve_encargado, prof_aula.cve_persona)
                
                LEFT JOIN adscripcion_persona ap_baja ON p_baja.cve_persona = ap_baja.cve_persona AND ap_baja.activo = TRUE
                LEFT JOIN adscripcion ads_baja ON ap_baja.cve_adscripcion = ads_baja.cve_adscripcion
                LEFT JOIN profesor prof_baja ON p_baja.cve_persona = prof_baja.cve_persona
                LEFT JOIN area ar_baja ON prof_baja.cve_area = ar_baja.cve_area
                LEFT JOIN folio_siia fs_baja ON p_baja.cve_persona = fs_baja.cve_persona AND fs_baja.estado = TRUE
                LEFT JOIN numero_resguardo nr_baja ON p_baja.cve_persona = nr_baja.cve_persona AND nr_baja.estado = TRUE
                
                WHERE pres.cve_prestamo = :id_p
            ");

            $stmtEncabezado->execute([':id_p' => $id_prestamo]);
            $encabezado = $stmtEncabezado->fetch(PDO::FETCH_ASSOC);

            if (!$encabezado) {
                Flight::json(ResponseFormatter::error("Movimiento no encontrado"), 404);
                return;
            }

            // 2. Obtener la tabla de bienes relacionados con ubicación completa
            $stmtBienes = $pdo->prepare("
                SELECT 
                    b.cve_bien AS no_inventario,
                    b.nombre AS descripcion,
                    m.nombre_modelo AS modelo,
                    b.no_serie,
                    ma.nombre_marca AS marca,
                    b.costo_unitario AS costo,
                    b.no_factura AS factura,
                    ed.nombre || ' - ' || au.nombre AS ubicacion
                FROM prestamos p
                INNER JOIN bienes b ON p.cve_bien = b.cve_bien
                LEFT JOIN modelos m ON b.cve_modelo = m.cve_modelo
                LEFT JOIN marcas ma ON m.cve_marca = ma.cve_marca
                LEFT JOIN aula au ON b.cve_aula = au.cve_aula
                LEFT JOIN edificio ed ON au.cve_edificio = ed.cve_edificio
                WHERE p.cve_prestamo = :id_p
            ");

            $stmtBienes->execute([':id_p' => $id_prestamo]);
            $bienes = $stmtBienes->fetchAll(PDO::FETCH_ASSOC);

            // 3. Respuesta unificada
            Flight::json(ResponseFormatter::success([
                "encabezado" => $encabezado,
                "relacion_bienes" => $bienes
            ]));

        } catch (\Exception $e) {
            Logger::error("Error en reporte de movimientos", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    
    /**
     * GET /api/v1/administrador/inventario/bajas
     *
     * Retorna los bienes que han sido dados de baja (activo = false/0).
     * Filtra por cve_adscripcion del usuario.
     */
    public static function listarBienesDadosDeBaja(): void
    {
        try {
            $pdo = self::getDb();

            // Obtener cve_adscripcion del usuario logueado
            $user = Flight::get('user');
            $cve_persona = $user->cve_persona ?? null;
            $cve_adscripcion = null;
            $filtroAdscripcion = "";
            $params = [];

            if ($cve_persona) {
                $stmtAds = $pdo->prepare("
                    SELECT ap.cve_adscripcion
                    FROM adscripcion_persona ap
                    WHERE ap.cve_persona = :cve_persona AND ap.activo = TRUE
                ");
                $stmtAds->execute([':cve_persona' => $cve_persona]);
                $cve_adscripcion = $stmtAds->fetchColumn();

                if ($cve_adscripcion) {
                    $filtroAdscripcion = "AND au.cve_adscripcion = :cve_adscripcion";
                    $params[':cve_adscripcion'] = $cve_adscripcion;
                }
            }

            $stmt = $pdo->prepare("
                SELECT 
                    b.cve_bien,
                    b.nombre AS descripcion_bien,
                    mo.nombre_modelo,
                    ma.nombre_marca,
                    b.no_serie,
                    b.estado_fisico,
                    au.nombre AS ultima_ubicacion,
                    b.fecha_registro AS fecha_alta,
                    b.descripcion AS observaciones_baja
                FROM bienes b
                LEFT JOIN modelos mo ON b.cve_modelo = mo.cve_modelo
                LEFT JOIN marcas ma ON mo.cve_marca = ma.cve_marca
                LEFT JOIN aula au ON b.cve_aula = au.cve_aula
                WHERE b.activo = false
                $filtroAdscripcion
                ORDER BY b.nombre ASC
            ");
            $stmt->execute($params);
            
            $bienes_dados_baja = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Logger::info("Reporte de bienes dados de baja consultado", ['total' => count($bienes_dados_baja), 'cve_adscripcion' => $cve_adscripcion]);

            Flight::json(ResponseFormatter::success($bienes_dados_baja));

        } catch (\Exception $e) {
            Logger::error("Error al obtener reporte de bajas", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    public static function listarBienesEnMantenimiento(): void
    {
        try {
            $pdo = self::getDb();

            // Obtener cve_adscripcion del usuario logueado
            $user = Flight::get('user');
            $cve_persona = $user->cve_persona ?? null;
            $cve_adscripcion = null;
            $filtroAdscripcion = "";
            $params = [];

            if ($cve_persona) {
                $stmtAds = $pdo->prepare("
                    SELECT ap.cve_adscripcion
                    FROM adscripcion_persona ap
                    WHERE ap.cve_persona = :cve_persona AND ap.activo = TRUE
                ");
                $stmtAds->execute([':cve_persona' => $cve_persona]);
                $cve_adscripcion = $stmtAds->fetchColumn();

                if ($cve_adscripcion) {
                    $filtroAdscripcion = "AND au.cve_adscripcion = :cve_adscripcion";
                    $params[':cve_adscripcion'] = $cve_adscripcion;
                }
            }

            $stmt = $pdo->prepare("
                SELECT 
                    b.cve_bien,
                    b.nombre AS descripcion_bien,
                    mo.nombre_modelo,
                    ma.nombre_marca,
                    b.no_serie,
                    b.estado_fisico,
                    au.nombre AS ubicacion_actual,
                    b.fecha_registro AS fecha_alta,
                    b.descripcion AS observaciones_mantenimiento
                FROM bienes b
                LEFT JOIN modelos mo ON b.cve_modelo = mo.cve_modelo
                LEFT JOIN marcas ma ON mo.cve_marca = ma.cve_marca
                LEFT JOIN aula au ON b.cve_aula = au.cve_aula
                WHERE b.estado_fisico = 'reparacion'
                AND b.activo = true
                $filtroAdscripcion
                ORDER BY b.nombre ASC
            ");
            $stmt->execute($params);
            
            $bienes_mantenimiento = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Logger::info("Reporte de bienes en mantenimiento consultado", ['total' => count($bienes_mantenimiento), 'cve_adscripcion' => $cve_adscripcion]);

            Flight::json(ResponseFormatter::success($bienes_mantenimiento));

        } catch (\Exception $e) {
            Logger::error("Error al obtener reporte de mantenimiento", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    /**
     * GET /api/v1/reportes/trazabilidad/@id_bien
     * 
     * Obtiene el historial completo de movimientos, préstamos y cambios de un bien.
     */
    public static function getTrazabilidadBien(int $id_bien): void
    {
        try {
            $pdo = self::getDb();

            if (!self::profesorPuedeVerBien($pdo, $id_bien)) {
                Flight::json(ResponseFormatter::forbidden('No tienes permisos para consultar este bien'), 403);
                return;
            }

            // 1. Obtener información básica del bien para el encabezado
            $stmtBien = $pdo->prepare("
                SELECT b.nombre, b.no_serie, a.nombre as aula_actual, b.estado_fisico
                FROM bienes b
                LEFT JOIN aula a ON b.cve_aula = a.cve_aula
                WHERE b.cve_bien = :id
            ");
            $stmtBien->execute([':id' => $id_bien]);
            $bien = $stmtBien->fetch();

            if (!$bien) {
                Flight::json(ResponseFormatter::error("Bien no encontrado"), 404);
                return;
            }

            // 2. Obtener historial unificado (Préstamos + Devoluciones)
            $sql = "
                SELECT 
                    fecha,
                    tipo_movimiento,
                    responsable,
                    observaciones
                FROM (
                    -- 2.1 Registro de Préstamos (Salidas)
                    SELECT 
                        pr.fecha_solicitud AS fecha,
                        'Préstamo (' || pr.estado_prestamo || ')' AS tipo_movimiento,
                        p.nombre || ' ' || COALESCE(p.apellido_paterno, '') AS responsable,
                        'El bien fue solicitado para préstamo externo/interno.' AS observaciones
                    FROM prestamos pr
                    JOIN persona p ON pr.cve_persona_solicita = p.cve_persona
                    WHERE pr.cve_bien = :id1

                    UNION ALL

                    -- 2.2 Registro de Devoluciones (Retornos)
                    SELECT 
                        pr.fecha_devolucion_real AS fecha,
                        'Devolución Confirmada' AS tipo_movimiento,
                        p.nombre || ' ' || COALESCE(p.apellido_paterno, '') AS responsable,
                        'El bien ha sido devuelto y reintegrado al inventario.' AS observaciones
                    FROM prestamos pr
                    JOIN persona p ON pr.cve_persona_solicita = p.cve_persona
                    WHERE pr.cve_bien = :id2 AND pr.fecha_devolucion_real IS NOT NULL
                ) historia
                ORDER BY fecha DESC
            ";

            $stmtHistorial = $pdo->prepare($sql);
            $stmtHistorial->execute([
                ':id1' => $id_bien,
                ':id2' => $id_bien
            ]);
            $movimientos = $stmtHistorial->fetchAll();

            // 3. Respuesta estructurada
            Flight::json(ResponseFormatter::success([
                'bien' => $bien,
                'total_movimientos' => count($movimientos),
                'historial' => $movimientos
            ]));

        } catch (\Exception $e) {
            Logger::error("Error al obtener trazabilidad", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
    }
    }

    /**
     * GET /api/v1/reportes/estadisticas/valor-por-aula
     * 
     * Obtiene el acumulado del valor monetario de los bienes agrupados por cada aula.
     * Filtra por cve_adscripcion del usuario.
     */
    public static function getValorMonetarioPorAula(): void
    {
        try {
            $pdo = self::getDb();

            // Obtener cve_adscripcion del usuario logueado
            $user = Flight::get('user');
            $cve_persona = $user->cve_persona ?? null;
            $cve_adscripcion = null;
            $filtroAdscripcion = "";
            $params = [];

            if ($cve_persona) {
                $stmtAds = $pdo->prepare("
                    SELECT ap.cve_adscripcion
                    FROM adscripcion_persona ap
                    WHERE ap.cve_persona = :cve_persona AND ap.activo = TRUE
                ");
                $stmtAds->execute([':cve_persona' => $cve_persona]);
                $cve_adscripcion = $stmtAds->fetchColumn();

                if ($cve_adscripcion) {
                    $filtroAdscripcion = "AND a.cve_adscripcion = :cve_adscripcion";
                    $params[':cve_adscripcion'] = $cve_adscripcion;
                }
            }

            $stmt = $pdo->prepare("
                SELECT 
                    a.cve_aula,
                    a.nombre AS nombre_aula, 
                    COUNT(b.cve_bien) AS total_bienes,
                    CAST(SUM(COALESCE(b.costo_unitario, 0)) AS FLOAT) AS valor_total
                FROM bienes b
                JOIN aula a ON b.cve_aula = a.cve_aula
                WHERE b.activo = true
                $filtroAdscripcion
                GROUP BY a.cve_aula, a.nombre
                ORDER BY valor_total DESC
            ");

            $stmt->execute($params);
            $resultado = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Logger::info("Reporte valor monetario por aula consultado", ['total' => count($resultado), 'cve_adscripcion' => $cve_adscripcion]);

            Flight::json(ResponseFormatter::success($resultado));

        } catch (\Exception $e) {
            Logger::error("Error al obtener valor monetario por aula", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    /**
     * GET /api/v1/reportes/prestamos/no-devueltos
     *
     * Retorna los préstamos que no han sido devueltos para el módulo de reportes.
     * Filtra por cve_adscripcion del usuario.
     */
    public static function listarPrestamosNoDevueltos(): void
    {
        try {
            $pdo = self::getDb();

            // Obtener cve_adscripcion del usuario logueado
            $user = Flight::get('user');
            $cve_persona = $user->cve_persona ?? null;
            $cve_adscripcion = null;
            $filtroAdscripcion = "";
            $params = [];

            if ($cve_persona) {
                $stmtAds = $pdo->prepare("
                    SELECT ap.cve_adscripcion
                    FROM adscripcion_persona ap
                    WHERE ap.cve_persona = :cve_persona AND ap.activo = TRUE
                ");
                $stmtAds->execute([':cve_persona' => $cve_persona]);
                $cve_adscripcion = $stmtAds->fetchColumn();

                if ($cve_adscripcion) {
                    $filtroAdscripcion = "AND a.cve_adscripcion = :cve_adscripcion";
                    $params[':cve_adscripcion'] = $cve_adscripcion;
                }
            }

            $stmt = $pdo->prepare("
                SELECT 
                    p.cve_prestamo,
                    p.fecha_solicitud,
                    p.fecha_devolucion_pactada,
                    p.estado_prestamo,
                    b.cve_bien,
                    b.nombre as nombre_bien,
                    b.no_serie,
                    pe.nombre as persona_nombre,
                    pe.apellido_paterno,
                    pe.apellido_materno,
                    a.nombre as nombre_aula,
                    e.nombre as nombre_edificio
                FROM prestamos p
                JOIN bienes b ON p.cve_bien = b.cve_bien
                JOIN persona pe ON p.cve_persona_solicita = pe.cve_persona
                LEFT JOIN aula a ON b.cve_aula = a.cve_aula
                LEFT JOIN edificio e ON a.cve_edificio = e.cve_edificio
                WHERE p.fecha_devolucion_real IS NULL
                AND p.estado_prestamo = 'aprobado'
                $filtroAdscripcion
                ORDER BY p.fecha_devolucion_pactada ASC
            ");
            $stmt->execute($params);
            
            $prestamos_pendientes = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Logger::info("Reporte de préstamos no devueltos consultado", ['total' => count($prestamos_pendientes), 'cve_adscripcion' => $cve_adscripcion]);

            Flight::json(ResponseFormatter::success($prestamos_pendientes));

        } catch (\Exception $e) {
            Logger::error("Error al obtener reporte de préstamos no devueltos", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    /**
     * GET /api/v1/reportes/estadisticas/estado-fisico
     * 
     * Obtiene el conteo de bienes agrupados por estado físico.
     * Filtra por cve_adscripcion del usuario.
     */
    public static function getConteoPorEstadoFisico(): void
    {
        try {
            $pdo = self::getDb();

            // Obtener cve_adscripcion del usuario logueado
            $user = Flight::get('user');
            $cve_persona = $user->cve_persona ?? null;
            $cve_adscripcion = null;
            $filtroAdscripcion = "";
            $params = [];

            if ($cve_persona) {
                $stmtAds = $pdo->prepare("
                    SELECT ap.cve_adscripcion
                    FROM adscripcion_persona ap
                    WHERE ap.cve_persona = :cve_persona AND ap.activo = TRUE
                ");
                $stmtAds->execute([':cve_persona' => $cve_persona]);
                $cve_adscripcion = $stmtAds->fetchColumn();

                if ($cve_adscripcion) {
                    $filtroAdscripcion = "AND (a.cve_adscripcion = :cve_adscripcion OR a.cve_adscripcion IS NULL)";
                    $params[':cve_adscripcion'] = $cve_adscripcion;
                }
            }

            $stmt = $pdo->prepare("
                SELECT 
                    b.estado_fisico, 
                    COUNT(*) as total
                FROM bienes b
                LEFT JOIN aula a ON b.cve_aula = a.cve_aula
                WHERE b.activo = true
                $filtroAdscripcion
                GROUP BY b.estado_fisico
                ORDER BY total DESC
            ");

            $stmt->execute($params);
            $resultado = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Logger::info("Reporte estado físico consultado", ['total' => count($resultado), 'cve_adscripcion' => $cve_adscripcion]);

            Flight::json(ResponseFormatter::success($resultado));

        } catch (\Throwable $e) {
            error_log('REPORT_ESTADO_FISICO_ERROR: ' . $e->getMessage());
            Logger::error("Error al obtener conteo por estado físico", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    /**
     * GET /api/v1/reportes/estadisticas/estado-prestamo
     * 
     * Obtiene el conteo de bienes agrupados por estado de préstamo.
     * Filtra por cve_adscripcion del usuario.
     */
    public static function getConteoPorEstadoPrestamo(): void
    {
        try {
            $pdo = self::getDb();

            // Obtener cve_adscripcion del usuario logueado
            $user = Flight::get('user');
            $cve_persona = $user->cve_persona ?? null;
            $cve_adscripcion = null;
            $filtroAdscripcion = "";
            $params = [];

            if ($cve_persona) {
                $stmtAds = $pdo->prepare("
                    SELECT ap.cve_adscripcion
                    FROM adscripcion_persona ap
                    WHERE ap.cve_persona = :cve_persona AND ap.activo = TRUE
                ");
                $stmtAds->execute([':cve_persona' => $cve_persona]);
                $cve_adscripcion = $stmtAds->fetchColumn();

                if ($cve_adscripcion) {
                    $filtroAdscripcion = "AND (a.cve_adscripcion = :cve_adscripcion OR a.cve_adscripcion IS NULL)";
                    $params[':cve_adscripcion'] = $cve_adscripcion;
                }
            }

            $stmt = $pdo->prepare("
                SELECT 
                    b.estado_prestamo, 
                    COUNT(*) as total
                FROM bienes b
                LEFT JOIN aula a ON b.cve_aula = a.cve_aula
                WHERE b.activo = true
                $filtroAdscripcion
                GROUP BY b.estado_prestamo
                ORDER BY total DESC
            ");

            $stmt->execute($params);
            $resultado = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Logger::info("Reporte estado préstamo consultado", ['total' => count($resultado), 'cve_adscripcion' => $cve_adscripcion]);

            Flight::json(ResponseFormatter::success($resultado));

        } catch (\Exception $e) {
            Logger::error("Error al obtener conteo por estado de préstamo", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    /**
     * POST /api/v1/reportes/pdf
     * Genera un PDF a partir de los datos ya consultados por la UI.
     * El contenido se escapa antes de meterlo en HTML: viene del cliente.
     */
    public static function generarPdf(): void
    {
        try {
            $data = json_decode(file_get_contents('php://input'), true);
            $data = is_array($data) ? $data : [];

            $titulo = mb_substr(trim((string) ($data['titulo'] ?? 'Reporte')), 0, 120);
            $columnas = $data['columnas'] ?? [];
            $filas = $data['filas'] ?? [];

            if (!is_array($columnas) || count($columnas) < 1 || count($columnas) > 12
                || !is_array($filas) || count($filas) > 500) {
                Flight::json(ResponseFormatter::validationError([
                    ['field' => 'columnas', 'message' => 'Se requieren entre 1 y 12 columnas y hasta 500 filas'],
                ]), 400);
                return;
            }

            foreach ($columnas as $columna) {
                if (!is_array($columna)) {
                    Flight::json(ResponseFormatter::validationError([
                        ['field' => 'columnas', 'message' => 'Cada columna debe ser un objeto'],
                    ]), 400);
                    return;
                }
            }

            $esc = static fn(mixed $valor): string => htmlspecialchars(
                mb_substr((string) ($valor ?? ''), 0, 300),
                ENT_QUOTES | ENT_SUBSTITUTE,
                'UTF-8',
            );

            $encabezados = '';
            foreach ($columnas as $columna) {
                $encabezados .= '<th>' . $esc($columna['etiqueta'] ?? $columna['clave'] ?? '') . '</th>';
            }

            $cuerpo = '';
            foreach ($filas as $fila) {
                $fila = is_array($fila) ? $fila : [];
                $celdas = '';
                foreach ($columnas as $columna) {
                    $clave = (string) ($columna['clave'] ?? '');
                    $celdas .= '<td>' . $esc($fila[$clave] ?? '') . '</td>';
                }
                $cuerpo .= '<tr>' . $celdas . '</tr>';
            }

            $html = '<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8">'
                . '<style>body{font-family:Helvetica,Arial,sans-serif;font-size:9px;color:#1e293b;margin:18px}'
                . 'h1{font-size:16px;margin:0 0 4px}p{font-size:9px;color:#64748b;margin:0 0 12px}'
                . 'table{width:100%;border-collapse:collapse}th,td{border:1px solid #cbd5e1;padding:4px 6px;text-align:left;vertical-align:top}'
                . 'th{background:#f1f5f9;font-size:9px}</style></head><body>'
                . '<h1>' . $esc($titulo) . '</h1>'
                . '<p>Generado el ' . date('Y-m-d H:i:s') . ' - SIEst Inventario</p>'
                . '<table><thead><tr>' . $encabezados . '</tr></thead><tbody>' . $cuerpo . '</tbody></table>'
                . '</body></html>';

            $dompdf = new Dompdf();
            $dompdf->setPaper('A4', 'landscape');
            $dompdf->loadHtml($html, 'UTF-8');
            $dompdf->render();
            $pdf = $dompdf->output();

            Logger::info('Reporte PDF generado', ['titulo' => $titulo, 'filas' => count($filas)]);

            Flight::response()->header('Content-Type', 'application/pdf');
            Flight::response()->header('Content-Disposition', 'attachment; filename="reporte-inventario.pdf"');
            Flight::response()->header('Cache-Control', 'no-store');
            Flight::response()->status(200);
            Flight::response()->write($pdf, true);

        } catch (\Throwable $e) {
            Logger::error('Error al generar reporte PDF', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error('No se pudo generar el PDF'), 500);
        }
    }
}

