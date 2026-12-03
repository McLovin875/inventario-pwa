<?php

namespace app\controllers;

use Flight;
use PDO;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use App\Lib\ResponseFormatter;
use App\Lib\Logger;
use App\Lib\Notificaciones;
use App\Lib\NotFoundException;
use App\Lib\UnauthorizedException;
use App\Lib\ValidationException;

class PrestamosController{

    private static function getDb(): PDO
    {
        require_once __DIR__ . '/../../config/database.php';
        return getPgInventarioConnection();
    }

    /**
     * Carga el préstamo con los datos necesarios para validar permisos.
     */
    private static function prestamoParaGestion(PDO $pdo, int $id): ?array
    {
        $stmt = $pdo->prepare("
            SELECT p.cve_prestamo, p.cve_bien, p.cve_persona_solicita, p.estado_prestamo,
                   b.cve_encargado,
                   prof.cve_persona AS cve_persona_encargado
            FROM prestamos p
            JOIN bienes b ON p.cve_bien = b.cve_bien
            LEFT JOIN aula a ON b.cve_aula = a.cve_aula
            LEFT JOIN profesor prof ON a.cve_profesor = prof.cve_profesor
            WHERE p.cve_prestamo = :id
        ");
        $stmt->execute([':id' => $id]);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);
        return $fila ?: null;
    }

    private static function esAdminODirector(object $user): bool
    {
        return in_array($user->rol ?? '', ['Administrador', 'Director'], true);
    }

    /**
     * Encargado directo del bien o profesor asignado al aula del bien.
     */
    private static function esEncargadoDelPrestamo(array $prestamo, object $user): bool
    {
        $cvePersona = (int) ($user->cve_persona ?? 0);
        if ($cvePersona < 1) {
            return false;
        }
        return (int) ($prestamo['cve_encargado'] ?? 0) === $cvePersona
            || (int) ($prestamo['cve_persona_encargado'] ?? 0) === $cvePersona;
    }

    private static function esSolicitanteDelPrestamo(array $prestamo, object $user): bool
    {
        return (int) ($prestamo['cve_persona_solicita'] ?? 0) === (int) ($user->cve_persona ?? 0);
    }

    public static function solicitarPrestamo(): void
    {
        try {
            $data = json_decode(file_get_contents('php://input'), true);

            // Extraer cve_persona_solicita del JWT (seguridad: no confiar en el body)
            $user = Flight::get('user');
            $cvePersona = $user->cve_persona ?? null;
            if (!$cvePersona) {
                Flight::json(ResponseFormatter::unauthorized('No se pudo identificar al usuario'), 401);
                return;
            }

            // -----------------------------------------------------------------
            // Validación
            // -----------------------------------------------------------------
            $errors = [];

            if (empty($data['cve_bien'])) {
                $errors[] = ['field' => 'cve_bien', 'message' => 'El bien a prestar es requerido'];
            }
            if (empty($data['fecha_devolucion_pactada'])) {
                $errors[] = ['field' => 'fecha_devolucion_pactada', 'message' => 'La fecha de devolución pactada es requerida'];
            }

            if (!empty($errors)) {
                Flight::json(ResponseFormatter::validationError($errors), 400);
                return;
            }

            // -----------------------------------------------------------------
            // Conexión e inserción con transacción
            // -----------------------------------------------------------------
            $pdo = self::getDb();
            $pdo->beginTransaction();

            // Verificar si el bien existe y está disponible
            $stmtCheck = $pdo->prepare("SELECT estado_prestamo, activo FROM bienes WHERE cve_bien = :cve_bien FOR UPDATE");
            $stmtCheck->execute([':cve_bien' => $data['cve_bien']]);
            $bien = $stmtCheck->fetch();

            if (!$bien) {
                $pdo->rollBack();
                Flight::json(ResponseFormatter::error("El bien especificado no existe"), 404);
                return;
            }
            if (!$bien['activo']) {
                $pdo->rollBack();
                Flight::json(ResponseFormatter::error("El bien especificado está inactivo"), 400);
                return;
            }
            if ($bien['estado_prestamo'] !== 'disponible') {
                $pdo->rollBack();
                Flight::json(ResponseFormatter::error("El bien no está disponible para préstamo actual (estado: {$bien['estado_prestamo']})"), 400);
                return;
            }

            // Insertar el préstamo
            $stmt = $pdo->prepare("
                INSERT INTO prestamos (
                    cve_bien, 
                    cve_persona_solicita, 
                    fecha_solicitud, 
                    fecha_devolucion_pactada, 
                    estado_prestamo,
                    observaciones
                ) VALUES (
                    :cve_bien, 
                    :cve_persona_solicita, 
                    CURRENT_TIMESTAMP, 
                    :fecha_devolucion_pactada, 
                    'pendiente',
                    :observaciones
                ) RETURNING cve_prestamo
            ");

            $stmt->execute([
                ':cve_bien'                 => $data['cve_bien'],
                ':cve_persona_solicita'     => $cvePersona,
                ':fecha_devolucion_pactada' => $data['fecha_devolucion_pactada'],
                ':observaciones'            => $data['observaciones'] ?? null
            ]);

            $nuevoCvePrestamo = $stmt->fetch()['cve_prestamo'];
            $pdo->commit();

            // -----------------------------------------------------------------
            // Auditoría y logging
            // -----------------------------------------------------------------
            Logger::info("Préstamo solicitado", ['cve_prestamo' => $nuevoCvePrestamo, 'cve_bien' => $data['cve_bien']]);

            $stmtEncargado = $pdo->prepare("
                SELECT b.cve_encargado, prof.cve_persona AS persona_profesor
                FROM bienes b
                LEFT JOIN aula a ON a.cve_aula = b.cve_aula
                LEFT JOIN profesor prof ON prof.cve_profesor = a.cve_profesor
                WHERE b.cve_bien = :bien
            ");
            $stmtEncargado->execute([':bien' => $data['cve_bien']]);
            $encargado = $stmtEncargado->fetch(PDO::FETCH_ASSOC) ?: [];
            $cveEncargado = (int) ($encargado['cve_encargado'] ?? 0) ?: (int) ($encargado['persona_profesor'] ?? 0);
            Notificaciones::crear(
                $pdo,
                $cveEncargado,
                'Nueva solicitud de préstamo',
                'El préstamo #' . $nuevoCvePrestamo . ' está pendiente de aprobación.',
                'prestamo',
                (int) $nuevoCvePrestamo
            );

            Flight::json(ResponseFormatter::created(['cve_prestamo' => $nuevoCvePrestamo, 'estado' => 'pendiente']), 201);

        } catch (\Exception $e) {
            if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
            Logger::error("Error al solicitar préstamo", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    /**
     * PUT /api/v1/administrador/prestamos/aceptar/{id}
     * Acepta (aprueba) un préstamo pendiente
     */
    public static function aceptarPrestamo(int $id): void
    {
        try {
            $pdo = self::getDb();
            $user = Flight::get('user');
            $prestamoActual = self::prestamoParaGestion($pdo, $id);

            if (!$prestamoActual) {
                Flight::json(ResponseFormatter::error("No se encontró un préstamo pendiente con ese ID."), 404);
                return;
            }
            if (!self::esAdminODirector($user) && !self::esEncargadoDelPrestamo($prestamoActual, $user)) {
                Flight::json(ResponseFormatter::forbidden('No puedes aceptar un préstamo de un bien que no tienes a cargo'), 403);
                return;
            }

            $stmt = $pdo->prepare("
                UPDATE prestamos
                SET estado_prestamo = 'aprobado'
                WHERE cve_prestamo = :id
                AND estado_prestamo = 'pendiente'
                RETURNING cve_prestamo, cve_bien
            ");
            $stmt->execute([':id' => $id]);
            $prestamo = $stmt->fetch();

            if (!$prestamo) {
                Flight::json(ResponseFormatter::error("No se encontró un préstamo pendiente con ese ID."), 404);
                return;
            }

            // Actualizar estado del bien
            $pdo->prepare("UPDATE bienes SET estado_prestamo = 'prestado' WHERE cve_bien = :id")
                ->execute([':id' => $prestamo['cve_bien']]);

            Notificaciones::crear(
                $pdo,
                (int) $prestamoActual['cve_persona_solicita'],
                'Préstamo aprobado',
                'Tu solicitud del préstamo #' . $id . ' fue aprobada.',
                'prestamo',
                $id
            );

            Logger::info("Préstamo aprobado (aceptado)", ['cve_prestamo' => $id]);

            Flight::json(ResponseFormatter::success(['message' => "Préstamo aceptado correctamente"]));

        } catch (\Exception $e) {
            Logger::error("Error al aceptar préstamo", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    public static function solicitarPrestamoAdministrador(): void
    {
        try {
            $data = json_decode(file_get_contents('php://input'), true);

            // -----------------------------------------------------------------
            // Validación
            // -----------------------------------------------------------------
            $errors = [];

            if (empty($data['cve_bien'])) {
                $errors[] = ['field' => 'cve_bien', 'message' => 'El bien a prestar es requerido'];
            }
            if (empty($data['cve_persona_solicita'])) {
                $errors[] = ['field' => 'cve_persona_solicita', 'message' => 'La persona solicitante es requerida'];
            }
            if (empty($data['fecha_devolucion_pactada'])) {
                $errors[] = ['field' => 'fecha_devolucion_pactada', 'message' => 'La fecha de devolución pactada es requerida'];
            }

            if (!empty($errors)) {
                Flight::json(ResponseFormatter::validationError($errors), 400);
                return;
            }

            // Determinar estado según aprobación directa
            $estadoPrestamo = ($data['aprobacion_directa'] ?? false) ? 'aprobado' : 'pendiente';

            // -----------------------------------------------------------------
            // Conexión e inserción con transacción
            // -----------------------------------------------------------------
            $pdo = self::getDb();
            $pdo->beginTransaction();

            // Verificar si el bien existe
            $stmtCheck = $pdo->prepare("SELECT estado_prestamo, activo FROM bienes WHERE cve_bien = :cve_bien FOR UPDATE");
            $stmtCheck->execute([':cve_bien' => $data['cve_bien']]);
            $bien = $stmtCheck->fetch();

            if (!$bien) {
                $pdo->rollBack();
                Flight::json(ResponseFormatter::error("El bien especificado no existe"), 404);
                return;
            }
            if (!$bien['activo']) {
                $pdo->rollBack();
                Flight::json(ResponseFormatter::error("El bien especificado está inactivo"), 400);
                return;
            }

            // Si el bien no está disponible, verificar si tiene préstamos huérfanos
            if ($bien['estado_prestamo'] !== 'disponible') {
                $aprobacionDirecta = $data['aprobacion_directa'] ?? false;

                // Buscar préstamos activos de este bien
                $stmtActive = $pdo->prepare("
                    SELECT cve_prestamo, estado_prestamo 
                    FROM prestamos 
                    WHERE cve_bien = :cve_bien 
                    AND fecha_devolucion_real IS NULL 
                    AND estado_prestamo IN ('pendiente', 'aprobado', 'por_devolver')
                    ORDER BY fecha_solicitud ASC
                ");
                $stmtActive->execute([':cve_bien' => $data['cve_bien']]);
                $prestamosActivos = $stmtActive->fetchAll();

                if (count($prestamosActivos) > 0) {
                    // Si es aprobación directa, auto-devolver préstamos huérfanos
                    if ($aprobacionDirecta) {
                        $ids = array_column($prestamosActivos, 'cve_prestamo');
                        if (!empty($ids)) {
                            $stmtBatch = $pdo->prepare("
                                UPDATE prestamos 
                                SET estado_prestamo = 'devuelto', fecha_devolucion_real = CURRENT_TIMESTAMP 
                                WHERE cve_prestamo = ANY(:ids)
                            ");
                            $stmtBatch->execute([':ids' => '{' . implode(',', $ids) . '}']);
                            Logger::info("Préstamos huérfanos auto-devueltos", [
                                'cve_prestamos' => $ids,
                                'total' => count($ids)
                            ]);
                        }
                    } else {
                        $pdo->rollBack();
                        Flight::json(ResponseFormatter::error(
                            "El bien no está disponible (estado: {$bien['estado_prestamo']}). " .
                            "Tiene " . count($prestamosActivos) . " préstamo(s) activo(s)."
                        ), 400);
                        return;
                    }
                }

                // Resetear estado del bien
                $stmtReset = $pdo->prepare("UPDATE bienes SET estado_prestamo = 'disponible' WHERE cve_bien = :id");
                $stmtReset->execute([':id' => $data['cve_bien']]);
            }

            // Insertar el préstamo
            $stmt = $pdo->prepare("
                INSERT INTO prestamos (
                    cve_bien, 
                    cve_persona_solicita, 
                    fecha_solicitud, 
                    fecha_devolucion_pactada, 
                    estado_prestamo,
                    observaciones
                ) VALUES (
                    :cve_bien, 
                    :cve_persona_solicita, 
                    CURRENT_TIMESTAMP, 
                    :fecha_devolucion_pactada, 
                    :estado_prestamo,
                    :observaciones
                ) RETURNING cve_prestamo
            ");

            $stmt->execute([
                ':cve_bien'                 => $data['cve_bien'],
                ':cve_persona_solicita'     => $data['cve_persona_solicita'],
                ':fecha_devolucion_pactada' => $data['fecha_devolucion_pactada'],
                ':estado_prestamo'          => $estadoPrestamo,
                ':observaciones'            => $data['observaciones'] ?? null
            ]);

            $nuevoCvePrestamo = $stmt->fetch()['cve_prestamo'];

            // Si es aprobación directa, marcar el bien como prestado
            // (el trigger trg_actualizar_estado_prestamo es AFTER UPDATE, no AFTER INSERT)
            if ($estadoPrestamo === 'aprobado') {
                $stmtBien = $pdo->prepare("UPDATE bienes SET estado_prestamo = 'prestado' WHERE cve_bien = :id");
                $stmtBien->execute([':id' => $data['cve_bien']]);
            }

            $pdo->commit();

            // -----------------------------------------------------------------
            // Auditoría y logging
            // -----------------------------------------------------------------
            Logger::info("Préstamo solicitado por admin", [
                'cve_prestamo' => $nuevoCvePrestamo, 
                'cve_bien' => $data['cve_bien'],
                'estado' => $estadoPrestamo,
                'aprobacion_directa' => $data['aprobacion_directa'] ?? false
            ]);

            Flight::json(ResponseFormatter::created(['cve_prestamo' => $nuevoCvePrestamo, 'estado' => $estadoPrestamo]), 201);

        } catch (\Exception $e) {
            if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
            Logger::error("Error al solicitar préstamo por admin", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    /**
     * PUT /api/v1/administrador/prestamos/{id}/rechazar
     * Rechaza un préstamo pendiente
     */
    public static function rechazarPrestamo(int $id): void
    {
        try {
            $pdo = self::getDb();
            $user = Flight::get('user');
            $prestamoActual = self::prestamoParaGestion($pdo, $id);

            if (!$prestamoActual) {
                Flight::json(ResponseFormatter::error("No se encontró un préstamo pendiente con ese ID o ya no está en estado pendiente."), 404);
                return;
            }
            if (!self::esAdminODirector($user) && !self::esEncargadoDelPrestamo($prestamoActual, $user)) {
                Flight::json(ResponseFormatter::forbidden('No puedes rechazar un préstamo de un bien que no tienes a cargo'), 403);
                return;
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                UPDATE prestamos
                SET estado_prestamo = 'rechazado'
                WHERE cve_prestamo = :id
                AND estado_prestamo = 'pendiente'
                RETURNING cve_prestamo
            ");
            $stmt->execute([':id' => $id]);
            $prestamo = $stmt->fetch();

            if (!$prestamo) {
                $pdo->rollBack();
                Flight::json(ResponseFormatter::error("No se encontró un préstamo pendiente con ese ID o ya no está en estado pendiente."), 404);
                return;
            }

            // Actualizar estado del bien a disponible
            $pdo->prepare("UPDATE bienes SET estado_prestamo = 'disponible' WHERE cve_bien = (
                SELECT cve_bien FROM prestamos WHERE cve_prestamo = :id
            )")->execute([':id' => $id]);

            $pdo->commit();

            Notificaciones::crear(
                $pdo,
                (int) $prestamoActual['cve_persona_solicita'],
                'Préstamo rechazado',
                'Tu solicitud del préstamo #' . $id . ' fue rechazada.',
                'prestamo',
                $id
            );

            Logger::info("Préstamo rechazado", ['cve_prestamo' => $id]);

            Flight::json(ResponseFormatter::success(['message' => "Préstamo rechazado correctamente"]));

        } catch (\Exception $e) {
            if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
            Logger::error("Error al rechazar préstamo", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    public static function devolverPrestamo(int $id): void
    {
        try {
            $pdo = self::getDb();
            $user = Flight::get('user');
            $prestamoActual = self::prestamoParaGestion($pdo, $id);

            if (!$prestamoActual) {
                Flight::json(ResponseFormatter::error("No se encontró un préstamo aprobado con ese ID."), 404);
                return;
            }

            $isAdmin = self::esAdminODirector($user);
            if (!$isAdmin && !self::esSolicitanteDelPrestamo($prestamoActual, $user)) {
                Flight::json(ResponseFormatter::forbidden('No puedes devolver un préstamo de otra persona'), 403);
                return;
            }

            $nuevoEstado = $isAdmin ? 'devuelto' : 'por_devolver';
            $sqlFecha = $isAdmin ? ", fecha_devolucion_real = CURRENT_TIMESTAMP" : "";
            $estadosPermitidos = $isAdmin ? "('aprobado', 'por_devolver')" : "('aprobado')";

            $stmt = $pdo->prepare("
                UPDATE prestamos
                SET estado_prestamo = :nuevo_estado
                $sqlFecha
                WHERE cve_prestamo = :id
                AND estado_prestamo IN $estadosPermitidos
                RETURNING cve_prestamo
            ");
            
            $stmt->execute([
                ':id' => $id,
                ':nuevo_estado' => $nuevoEstado
            ]);
            $prestamo = $stmt->fetch();

            if (!$prestamo) {
                Flight::json(ResponseFormatter::error("No se encontró un préstamo aprobado con ese ID."), 404);
                return;
            }

            // Si es admin/director, el bien vuelve a disponible
            if ($isAdmin) {
                $pdo->prepare("UPDATE bienes SET estado_prestamo = 'disponible' WHERE cve_bien = (
                    SELECT cve_bien FROM prestamos WHERE cve_prestamo = :id
                )")->execute([':id' => $id]);
            }

            $solicitante = (int) $prestamoActual['cve_persona_solicita'];
            $encargado = (int) ($prestamoActual['cve_persona_encargado'] ?? 0)
                ?: (int) ($prestamoActual['cve_encargado'] ?? 0);
            Notificaciones::crear(
                $pdo,
                $solicitante,
                $isAdmin ? 'Préstamo devuelto' : 'Devolución registrada',
                $isAdmin
                    ? 'El préstamo #' . $id . ' quedó devuelto.'
                    : 'Tu devolución del préstamo #' . $id . ' está pendiente de aceptación.',
                'prestamo',
                $id
            );
            if ($encargado > 0 && $encargado !== $solicitante) {
                Notificaciones::crear(
                    $pdo,
                    $encargado,
                    $isAdmin ? 'Préstamo devuelto' : 'Devolución pendiente',
                    $isAdmin
                        ? 'El préstamo #' . $id . ' quedó devuelto.'
                        : 'El préstamo #' . $id . ' tiene una devolución pendiente de aceptar.',
                    'prestamo',
                    $id
                );
            }

            Logger::info("Préstamo marcado como $nuevoEstado", ['cve_prestamo' => $id, 'admin' => $isAdmin]);

            $mensaje = $isAdmin ? "Préstamo devuelto correctamente" : "Solicitud de devolución registrada, pendiente de aceptación";
            Flight::json(ResponseFormatter::success(['message' => $mensaje]));

        } catch (\Exception $e) {
            Logger::error("Error al devolver préstamo", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    /**
     * PUT /api/v1/prestamos/aceptar-devolucion/{id}
     * Acepta la devolución de un bien
     */
    public static function aceptarDevolucion(int $id): void
    {
        try {
            $pdo = self::getDb();
            $user = Flight::get('user');
            $prestamoActual = self::prestamoParaGestion($pdo, $id);

            if (!$prestamoActual) {
                Flight::json(ResponseFormatter::error("No se encontró una devolución pendiente con ese ID."), 404);
                return;
            }
            if (!self::esAdminODirector($user) && !self::esEncargadoDelPrestamo($prestamoActual, $user)) {
                Flight::json(ResponseFormatter::forbidden('No puedes aceptar una devolución de un bien que no tienes a cargo'), 403);
                return;
            }

            $stmt = $pdo->prepare("
                UPDATE prestamos
                SET estado_prestamo = 'devuelto',
                    fecha_devolucion_real = CURRENT_TIMESTAMP
                WHERE cve_prestamo = :id
                AND estado_prestamo = 'por_devolver'
                RETURNING cve_prestamo
            ");
            $stmt->execute([':id' => $id]);
            $prestamo = $stmt->fetch();

            if (!$prestamo) {
                Flight::json(ResponseFormatter::error("No se encontró una devolución pendiente con ese ID."), 404);
                return;
            }

            // Actualizar estado del bien a disponible
            $pdo->prepare("UPDATE bienes SET estado_prestamo = 'disponible' WHERE cve_bien = (
                SELECT cve_bien FROM prestamos WHERE cve_prestamo = :id
            )")->execute([':id' => $id]);

            Notificaciones::crear(
                $pdo,
                (int) $prestamoActual['cve_persona_solicita'],
                'Devolución aceptada',
                'La devolución del préstamo #' . $id . ' fue aceptada.',
                'prestamo',
                $id
            );

            Logger::info("Devolución aceptada", ['cve_prestamo' => $id]);

            Flight::json(ResponseFormatter::success(['message' => "Devolución aceptada correctamente"]));

        } catch (\Exception $e) {
            Logger::error("Error al aceptar devolución", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    /**
     * PUT /api/v1/prestamos/rechazar-devolucion/{id}
     * Rechaza la devolución de un bien
     */
    public static function rechazarDevolucion(int $id): void
    {
        try {
            $pdo = self::getDb();
            $user = Flight::get('user');
            $prestamoActual = self::prestamoParaGestion($pdo, $id);

            if (!$prestamoActual) {
                Flight::json(ResponseFormatter::error("No se encontró una devolución pendiente con ese ID."), 404);
                return;
            }
            if (!self::esAdminODirector($user) && !self::esEncargadoDelPrestamo($prestamoActual, $user)) {
                Flight::json(ResponseFormatter::forbidden('No puedes rechazar una devolución de un bien que no tienes a cargo'), 403);
                return;
            }

            $stmt = $pdo->prepare("
                UPDATE prestamos
                SET estado_prestamo = 'aprobado'
                WHERE cve_prestamo = :id
                AND estado_prestamo = 'por_devolver'
                RETURNING cve_prestamo
            ");
            $stmt->execute([':id' => $id]);
            $prestamo = $stmt->fetch();

            if (!$prestamo) {
                Flight::json(ResponseFormatter::error("No se encontró una devolución pendiente con ese ID."), 404);
                return;
            }

            Notificaciones::crear(
                $pdo,
                (int) $prestamoActual['cve_persona_solicita'],
                'Devolución rechazada',
                'La devolución del préstamo #' . $id . ' fue rechazada; el bien sigue prestado.',
                'prestamo',
                $id
            );

            Logger::info("Devolución rechazada", ['cve_prestamo' => $id]);

            Flight::json(ResponseFormatter::success(['message' => "Devolución rechazada, el bien sigue en estado prestado"]));

        } catch (\Exception $e) {
            Logger::error("Error al rechazar devolución", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }



    public static function listarPrestamos(): void
    {
        try {
            $pdo = self::getDb();

            $user = Flight::get('user');
            $cvePersona = (int)($user->cve_persona ?? 0);
            $rol = $user->rol ?? '';
            $vista = strtolower(trim((string)($_GET['vista'] ?? '')));

            if ($cvePersona < 1) {
                Flight::json(ResponseFormatter::unauthorized('No se pudo identificar al usuario'), 401);
                return;
            }

            if ($vista === 'general') {
                if ($rol !== 'Administrador') {
                    Flight::json(ResponseFormatter::forbidden('Solo administradores pueden ver todos los préstamos'), 403);
                    return;
                }
                $where = '1=1';
                $params = [];
            } elseif ($vista === 'recibidos') {
                if (!in_array($rol, ['Administrador', 'Director', 'Profesor'], true)) {
                    Flight::json(ResponseFormatter::forbidden('No tienes permisos para ver préstamos recibidos'), 403);
                    return;
                }
                // Préstamos sobre bienes a mi cargo: encargado directo o aulas
                // cuyo profesor es la persona autenticada.
                $where = '(b.cve_encargado = :persona_enc OR a.cve_profesor IN (SELECT cve_profesor FROM profesor WHERE cve_persona = :persona_prof))';
                $params = [':persona_enc' => $cvePersona, ':persona_prof' => $cvePersona];
            } else {
                // Vista por defecto: solo las solicitudes propias.
                $where = 'p.cve_persona_solicita = :persona';
                $params = [':persona' => $cvePersona];
            }

            $page = max(1, (int)($_GET['page'] ?? 1));
            $limit = min(100, max(1, (int)($_GET['limit'] ?? 50)));
            $offset = ($page - 1) * $limit;

            $stmtCount = $pdo->prepare("
                SELECT COUNT(*)
                FROM prestamos p
                LEFT JOIN bienes b ON p.cve_bien = b.cve_bien
                LEFT JOIN aula a ON b.cve_aula = a.cve_aula
                WHERE $where
            ");
            $stmtCount->execute($params);
            $total = (int) $stmtCount->fetchColumn();

            $stmt = $pdo->prepare("
                SELECT 
                    p.cve_prestamo,
                    p.cve_bien,
                    p.fecha_solicitud,
                    p.fecha_devolucion_pactada,
                    p.fecha_devolucion_real,
                    p.estado_prestamo,
                    p.observaciones,
                    b.nombre as nombre_bien,
                    b.foto_drive_id,
                    b.foto_url,
                    p.cve_persona_solicita,
                    pe.nombre || ' ' || pe.apellido_paterno || ' ' || COALESCE(pe.apellido_materno, '') AS solicitante,
                    pe.nombre as persona_nombre,
                    pe.apellido_paterno,
                    pe.apellido_materno,
                    a.nombre as nombre_aula,
                    e.nombre as nombre_edificio,
                    enc_p.nombre as encargado_nombre,
                    enc_p.apellido_paterno as encargado_apellido
                FROM prestamos p
                LEFT JOIN bienes b ON p.cve_bien = b.cve_bien
                LEFT JOIN persona pe ON p.cve_persona_solicita = pe.cve_persona
                LEFT JOIN aula a ON b.cve_aula = a.cve_aula
                LEFT JOIN edificio e ON a.cve_edificio = e.cve_edificio
                LEFT JOIN persona enc_p ON b.cve_encargado = enc_p.cve_persona
                WHERE $where
                ORDER BY p.fecha_solicitud DESC
                LIMIT :limit OFFSET :offset
            ");
            $stmt->execute(array_merge($params, [':limit' => $limit, ':offset' => $offset]));
            
            $prestamos = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Logger::info("Listado de préstamos consultado", ['total' => $total, 'page' => $page, 'limit' => $limit]);

            Flight::json(ResponseFormatter::paginated($prestamos, $page, $limit, $total));

        } catch (\Exception $e) {
            Logger::error("Error al listar préstamos", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }
    public static function listarPrestamosNoDevueltos(): void
    {
        try {
            $pdo = self::getDb();

            $page = max(1, (int)($_GET['page'] ?? 1));
            $limit = min(100, max(1, (int)($_GET['limit'] ?? 50)));
            $offset = ($page - 1) * $limit;

            $stmtCount = $pdo->prepare("
                SELECT COUNT(*) FROM prestamos p
                WHERE p.fecha_devolucion_real IS NULL
                AND p.estado_prestamo = 'aprobado'
            ");
            $stmtCount->execute();
            $total = (int) $stmtCount->fetchColumn();

            $stmt = $pdo->prepare("
                SELECT 
                    p.cve_prestamo,
                    p.cve_bien,
                    p.fecha_solicitud,
                    p.fecha_devolucion_pactada,
                    p.fecha_devolucion_real,
                    p.estado_prestamo,
                    p.observaciones,
                    b.nombre as nombre_bien,
                    b.foto_drive_id,
                    b.foto_url,
                    p.cve_persona_solicita,
                    pe.nombre || ' ' || pe.apellido_paterno || ' ' || COALESCE(pe.apellido_materno, '') AS solicitante,
                    pe.nombre as persona_nombre,
                    pe.apellido_paterno,
                    pe.apellido_materno,
                    a.nombre as nombre_aula,
                    e.nombre as nombre_edificio,
                    enc_p.nombre as encargado_nombre,
                    enc_p.apellido_paterno as encargado_apellido
                FROM prestamos p
                LEFT JOIN bienes b ON p.cve_bien = b.cve_bien
                LEFT JOIN persona pe ON p.cve_persona_solicita = pe.cve_persona
                LEFT JOIN aula a ON b.cve_aula = a.cve_aula
                LEFT JOIN edificio e ON a.cve_edificio = e.cve_edificio
                LEFT JOIN persona enc_p ON b.cve_encargado = enc_p.cve_persona
                WHERE p.fecha_devolucion_real IS NULL
                AND p.estado_prestamo = 'aprobado'
                ORDER BY p.fecha_devolucion_pactada ASC
                LIMIT :limit OFFSET :offset
            ");
            $stmt->execute([':limit' => $limit, ':offset' => $offset]);
            
            $prestamos = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Logger::info("Listado de préstamos no devueltos consultado", ['total' => $total, 'page' => $page, 'limit' => $limit]);

            Flight::json(ResponseFormatter::paginated($prestamos, $page, $limit, $total));

        } catch (\Exception $e) {
            Logger::error("Error al listar préstamos no devueltos", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    /**
     * GET /api/v1/prestamos/detalle/@id
     * Obtiene toda la información de un préstamo por su ID.
     */
    public static function getDetallePrestamo(int $id): void
    {
        try {
            $pdo = self::getDb();

            $stmt = $pdo->prepare("
                SELECT 
                    p.cve_prestamo,
                    p.cve_bien,
                    p.fecha_solicitud,
                    p.fecha_devolucion_pactada,
                    p.fecha_devolucion_real,
                    p.estado_prestamo AS estado,
                    p.cve_persona_solicita,
                    b.nombre AS nombre_bien,
                    b.no_serie,
                    b.codigo_barras,
                    b.foto_url,
                    b.foto_drive_id,
                    b.cve_aula,
                    b.cve_encargado,
                    pe_sol.nombre || ' ' || pe_sol.apellido_paterno || ' ' || COALESCE(pe_sol.apellido_materno, '') AS solicitante,
                    pe_sol.nombre as persona_nombre,
                    pe_sol.apellido_paterno,
                    pe_sol.apellido_materno,
                    pe_enc.nombre as encargado_nombre,
                    pe_enc.apellido_paterno as encargado_apellido,
                    prof.cve_persona as cve_persona_encargado,
                    a.nombre AS nombre_aula,
                    a.cve_adscripcion,
                    e.nombre AS nombre_edificio
                FROM prestamos p
                JOIN bienes b ON p.cve_bien = b.cve_bien
                JOIN persona pe_sol ON p.cve_persona_solicita = pe_sol.cve_persona
                LEFT JOIN aula a ON b.cve_aula = a.cve_aula
                LEFT JOIN edificio e ON a.cve_edificio = e.cve_edificio
                LEFT JOIN profesor prof ON a.cve_profesor = prof.cve_profesor
                LEFT JOIN persona pe_enc ON prof.cve_persona = pe_enc.cve_persona
                WHERE p.cve_prestamo = :id
            ");
            $stmt->execute([':id' => $id]);
            $detalle = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$detalle) {
                Flight::json(ResponseFormatter::error("No se encontró el préstamo con ID: $id", 404), 404);
                return;
            }

            $user = Flight::get('user');
            $cvePersona = (int)($user->cve_persona ?? 0);
            $rol = $user->rol ?? '';

            if ($cvePersona < 1) {
                Flight::json(ResponseFormatter::unauthorized('No se pudo identificar al usuario'), 401);
                return;
            }

            $esSolicitante = (int)$detalle['cve_persona_solicita'] === $cvePersona;
            $esEncargado =
                (int)($detalle['cve_encargado'] ?? 0) === $cvePersona
                || (int)($detalle['cve_persona_encargado'] ?? 0) === $cvePersona;

            $autorizado = in_array($rol, ['Administrador', 'Director'], true)
                || $esSolicitante
                || ($rol === 'Profesor' && $esEncargado);

            if (!$autorizado) {
                Flight::json(ResponseFormatter::forbidden('No tienes acceso a este préstamo'), 403);
                return;
            }

            Flight::json(ResponseFormatter::success($detalle));

        } catch (\Exception $e) {
            Logger::error("Error al obtener detalle del préstamo", ['id' => $id, 'error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    public static function prestamosNoDevueltosPorPersona(int $id_persona): void
    {
        $user = Flight::get('user');
        if (!self::esAdminODirector($user) && (int)($user->cve_persona ?? 0) !== $id_persona) {
            Flight::json(ResponseFormatter::forbidden('Solo puedes consultar tus propios préstamos'), 403);
            return;
        }

        try {
            $pdo = self::getDb();

            $stmt = $pdo->prepare("
                SELECT 
                    p.cve_prestamo,
                    p.cve_bien,
                    p.fecha_solicitud,
                    p.fecha_devolucion_pactada,
                    p.fecha_devolucion_real,
                    p.estado_prestamo,
                    p.observaciones,
                    b.nombre as nombre_bien,
                    b.foto_drive_id,
                    b.foto_url,
                    p.cve_persona_solicita,
                    pe.nombre || ' ' || pe.apellido_paterno || ' ' || COALESCE(pe.apellido_materno, '') AS solicitante,
                    pe.nombre as persona_nombre,
                    pe.apellido_paterno,
                    pe.apellido_materno,
                    a.nombre as nombre_aula,
                    e.nombre as nombre_edificio,
                    enc_p.nombre as encargado_nombre,
                    enc_p.apellido_paterno as encargado_apellido
                FROM prestamos p
                JOIN bienes b ON p.cve_bien = b.cve_bien
                JOIN persona pe ON p.cve_persona_solicita = pe.cve_persona
                LEFT JOIN aula a ON b.cve_aula = a.cve_aula
                LEFT JOIN edificio e ON a.cve_edificio = e.cve_edificio
                LEFT JOIN persona enc_p ON b.cve_encargado = enc_p.cve_persona
                WHERE p.fecha_devolucion_real IS NULL
                AND p.estado_prestamo = 'aprobado'
                AND p.cve_persona_solicita = :id_persona
                ORDER BY p.fecha_solicitud DESC
            ");
            $stmt->execute([':id_persona' => $id_persona]);
            
            $prestamos = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Logger::info("Listado de préstamos no devueltos por persona", ['id_persona' => $id_persona, 'total' => count($prestamos)]);

            Flight::json(ResponseFormatter::success($prestamos));

        } catch (\Exception $e) {
            Logger::error("Error al listar préstamos no devueltos", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    public static function listarPrestamosPendientesPorEncargado(int $id_profesor): void
    {
        $user = Flight::get('user');
        if (!self::esAdminODirector($user) && (int)($user->cve_persona ?? 0) !== $id_profesor) {
            Flight::json(ResponseFormatter::forbidden('Solo puedes consultar préstamos de tus bienes'), 403);
            return;
        }

        try {
            $pdo = self::getDb();

            $stmt = $pdo->prepare("
                SELECT 
                    p.cve_prestamo,
                    p.cve_bien,
                    p.fecha_solicitud,
                    p.fecha_devolucion_pactada,
                    p.fecha_devolucion_real,
                    p.estado_prestamo,
                    p.observaciones,
                    b.nombre as nombre_bien,
                    b.foto_drive_id,
                    b.foto_url,
                    p.cve_persona_solicita,
                    pe.nombre || ' ' || pe.apellido_paterno || ' ' || COALESCE(pe.apellido_materno, '') AS solicitante,
                    pe.nombre as persona_nombre,
                    pe.apellido_paterno,
                    pe.apellido_materno,
                    a.nombre as nombre_aula,
                    e.nombre as nombre_edificio,
                    enc_p.nombre as encargado_nombre,
                    enc_p.apellido_paterno as encargado_apellido
                FROM prestamos p
                JOIN bienes b ON p.cve_bien = b.cve_bien
                LEFT JOIN aula a ON b.cve_aula = a.cve_aula
                LEFT JOIN profesor prof ON a.cve_profesor = prof.cve_profesor
                JOIN persona pe ON p.cve_persona_solicita = pe.cve_persona
                LEFT JOIN edificio e ON a.cve_edificio = e.cve_edificio
                LEFT JOIN persona enc_p ON b.cve_encargado = enc_p.cve_persona
                WHERE (prof.cve_persona = :id_profesor OR b.cve_encargado = :id_profesor_enc)
                AND p.estado_prestamo = 'pendiente'
                ORDER BY p.fecha_solicitud DESC
            ");
            $stmt->execute([
                ':id_profesor' => $id_profesor,
                ':id_profesor_enc' => $id_profesor
            ]);
            
            $prestamos = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Logger::info("Listado de préstamos pendientes por encargado", ['id_profesor' => $id_profesor, 'total' => count($prestamos)]);

            Flight::json(ResponseFormatter::success($prestamos));

        } catch (\Exception $e) {
            Logger::error("Error al listar préstamos pendientes por encargado", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }
    public static function listarTodosLosPrestamosPendientes(): void
    {
        try {
            $pdo = self::getDb();

            $page = max(1, (int)($_GET['page'] ?? 1));
            $limit = min(100, max(1, (int)($_GET['limit'] ?? 50)));
            $offset = ($page - 1) * $limit;

            $stmtCount = $pdo->prepare("
                SELECT COUNT(*) FROM prestamos p
                WHERE p.estado_prestamo = 'pendiente'
            ");
            $stmtCount->execute();
            $total = (int) $stmtCount->fetchColumn();

            $stmt = $pdo->prepare("
                SELECT 
                    p.cve_prestamo,
                    p.cve_bien,
                    b.nombre as nombre_bien,
                    b.foto_drive_id,
                    b.foto_url,
                    pe.nombre || ' ' || COALESCE(pe.apellido_paterno, '') || ' ' || COALESCE(pe.apellido_materno, '') as nombre_solicitante,
                    p.fecha_solicitud,
                    p.fecha_devolucion_pactada,
                    p.estado_prestamo,
                    p.observaciones,
                    enc_p.nombre as encargado_nombre,
                    enc_p.apellido_paterno as encargado_apellido
                FROM prestamos p
                JOIN bienes b ON p.cve_bien = b.cve_bien
                JOIN persona pe ON p.cve_persona_solicita = pe.cve_persona
                LEFT JOIN persona enc_p ON b.cve_encargado = enc_p.cve_persona
                WHERE p.estado_prestamo = 'pendiente'
                ORDER BY p.fecha_solicitud DESC
                LIMIT :limit OFFSET :offset
            ");
            $stmt->execute([':limit' => $limit, ':offset' => $offset]);
            
            $prestamos = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Logger::info("Listado simplificado general de préstamos pendientes", ['total' => $total, 'page' => $page, 'limit' => $limit]);

            Flight::json(ResponseFormatter::paginated($prestamos, $page, $limit, $total));

        } catch (\Exception $e) {
            Logger::error("Error al listar todos los préstamos pendientes", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    public static function listarPrestamosPendientesPorPersona(int $id_persona): void
    {
        $user = Flight::get('user');
        if (!self::esAdminODirector($user) && (int)($user->cve_persona ?? 0) !== $id_persona) {
            Flight::json(ResponseFormatter::forbidden('Solo puedes consultar tus propios préstamos'), 403);
            return;
        }

        try {
            $pdo = self::getDb();

            $stmt = $pdo->prepare("
                SELECT 
                    p.cve_prestamo,
                    p.cve_bien,
                    b.nombre as nombre_bien,
                    b.foto_drive_id,
                    b.foto_url,
                    pe.nombre || ' ' || COALESCE(pe.apellido_paterno, '') || ' ' || COALESCE(pe.apellido_materno, '') as nombre_solicitante,
                    p.fecha_solicitud,
                    p.fecha_devolucion_pactada,
                    p.estado_prestamo,
                    p.observaciones,
                    enc_p.nombre as encargado_nombre,
                    enc_p.apellido_paterno as encargado_apellido
                FROM prestamos p
                JOIN bienes b ON p.cve_bien = b.cve_bien
                JOIN persona pe ON p.cve_persona_solicita = pe.cve_persona
                LEFT JOIN persona enc_p ON b.cve_encargado = enc_p.cve_persona
                WHERE p.cve_persona_solicita = :id_persona
                AND p.estado_prestamo = 'pendiente'
                ORDER BY p.fecha_solicitud DESC
            ");
            $stmt->execute([':id_persona' => $id_persona]);
            
            $prestamos = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Logger::info("Listado simplificado de préstamos pendientes por persona", ['id_persona' => $id_persona]);

            Flight::json(ResponseFormatter::success($prestamos));

        } catch (\Exception $e) {
            Logger::error("Error al listar préstamos pendientes por persona", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }
    public static function listarPrestamosAceptados(): void
    {
        try {
            $pdo = self::getDb();

            $page = max(1, (int)($_GET['page'] ?? 1));
            $limit = min(100, max(1, (int)($_GET['limit'] ?? 50)));
            $offset = ($page - 1) * $limit;

            $stmtCount = $pdo->prepare("
                SELECT COUNT(*) FROM prestamos p
                WHERE p.estado_prestamo = 'aprobado'
            ");
            $stmtCount->execute();
            $total = (int) $stmtCount->fetchColumn();

            $stmt = $pdo->prepare("
                SELECT 
                    p.cve_prestamo,
                    p.cve_bien,
                    b.nombre as nombre_bien,
                    b.foto_drive_id,
                    b.foto_url,
                    pe.nombre || ' ' || pe.apellido_paterno || ' ' || COALESCE(pe.apellido_materno, '') AS solicitante,
                    pe.nombre as persona_nombre,
                    pe.apellido_paterno,
                    pe.apellido_materno,
                    p.fecha_solicitud,
                    p.fecha_devolucion_pactada,
                    p.fecha_devolucion_real,
                    p.estado_prestamo,
                    p.observaciones,
                    enc_p.nombre as encargado_nombre,
                    enc_p.apellido_paterno as encargado_apellido
                FROM prestamos p
                JOIN bienes b ON p.cve_bien = b.cve_bien
                JOIN persona pe ON p.cve_persona_solicita = pe.cve_persona
                LEFT JOIN persona enc_p ON b.cve_encargado = enc_p.cve_persona
                WHERE p.estado_prestamo = 'aprobado'
                ORDER BY p.fecha_solicitud DESC
                LIMIT :limit OFFSET :offset
            ");
            $stmt->execute([':limit' => $limit, ':offset' => $offset]);
            
            $prestamos = $stmt->fetchAll(PDO::FETCH_ASSOC);
            Logger::info("Listado simplificado de préstamos aceptados consultado", ['total' => $total, 'page' => $page, 'limit' => $limit]);
            Flight::json(ResponseFormatter::paginated($prestamos, $page, $limit, $total));
        } catch (\Exception $e) {
            Logger::error("Error al listar préstamos aceptados", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    public static function listarPrestamosAceptadosPorPersona(int $id_persona): void
    {
        $user = Flight::get('user');
        if (!self::esAdminODirector($user) && (int)($user->cve_persona ?? 0) !== $id_persona) {
            Flight::json(ResponseFormatter::forbidden('Solo puedes consultar tus propios préstamos'), 403);
            return;
        }

        try {
            $pdo = self::getDb();
            $stmt = $pdo->prepare("
                SELECT 
                    p.cve_prestamo,
                    p.cve_bien,
                    b.nombre as nombre_bien,
                    b.foto_drive_id,
                    b.foto_url,
                    pe.nombre || ' ' || pe.apellido_paterno || ' ' || COALESCE(pe.apellido_materno, '') AS solicitante,
                    pe.nombre as persona_nombre,
                    pe.apellido_paterno,
                    pe.apellido_materno,
                    p.fecha_solicitud,
                    p.fecha_devolucion_pactada,
                    p.fecha_devolucion_real,
                    p.estado_prestamo,
                    p.observaciones,
                    enc_p.nombre as encargado_nombre,
                    enc_p.apellido_paterno as encargado_apellido
                FROM prestamos p
                JOIN bienes b ON p.cve_bien = b.cve_bien
                JOIN persona pe ON p.cve_persona_solicita = pe.cve_persona
                LEFT JOIN persona enc_p ON b.cve_encargado = enc_p.cve_persona
                WHERE p.estado_prestamo = 'aprobado'
                AND p.cve_persona_solicita = :id_persona
                ORDER BY p.fecha_solicitud DESC
            ");
            $stmt->execute([':id_persona' => $id_persona]);
            
            $prestamos = $stmt->fetchAll(PDO::FETCH_ASSOC);
            Logger::info("Listado simplificado de préstamos aceptados por persona", ['id_persona' => $id_persona]);
            Flight::json(ResponseFormatter::success($prestamos));
        } catch (\Exception $e) {
            Logger::error("Error al listar préstamos aceptados por persona", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    public static function listarDevolucionesPendientesPorEncargado(int $id_profesor): void
    {
        $user = Flight::get('user');
        if (!self::esAdminODirector($user) && (int)($user->cve_persona ?? 0) !== $id_profesor) {
            Flight::json(ResponseFormatter::forbidden('Solo puedes consultar devoluciones de tus bienes'), 403);
            return;
        }

        try {
            $pdo = self::getDb();

            $stmt = $pdo->prepare("
                SELECT 
                    p.cve_prestamo,
                    p.cve_bien,
                    b.nombre as nombre_bien,
                    b.foto_drive_id,
                    b.foto_url,
                    pe.nombre || ' ' || COALESCE(pe.apellido_paterno, '') || ' ' || COALESCE(pe.apellido_materno, '') as nombre_solicitante,
                    p.fecha_solicitud,
                    p.fecha_devolucion_pactada,
                    p.estado_prestamo,
                    p.observaciones,
                    enc_p.nombre as encargado_nombre,
                    enc_p.apellido_paterno as encargado_apellido
                FROM prestamos p
                JOIN bienes b ON p.cve_bien = b.cve_bien
                LEFT JOIN aula a ON b.cve_aula = a.cve_aula
                LEFT JOIN profesor prof ON a.cve_profesor = prof.cve_profesor
                JOIN persona pe ON p.cve_persona_solicita = pe.cve_persona
                LEFT JOIN persona enc_p ON b.cve_encargado = enc_p.cve_persona
                WHERE (prof.cve_persona = :id_profesor OR b.cve_encargado = :id_profesor_enc)
                AND p.estado_prestamo = 'por_devolver'
                ORDER BY p.fecha_solicitud DESC
            ");
            $stmt->execute([
                ':id_profesor' => $id_profesor,
                ':id_profesor_enc' => $id_profesor
            ]);
            
            $prestamos = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Logger::info("Listado de devoluciones pendientes por encargado", ['id_profesor' => $id_profesor]);

            Flight::json(ResponseFormatter::success($prestamos));

        } catch (\Exception $e) {
            Logger::error("Error al listar devoluciones pendientes por encargado", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    public static function listarTodasLasDevolucionesPendientes(): void
    {
        try {
            $pdo = self::getDb();

            $page = max(1, (int)($_GET['page'] ?? 1));
            $limit = min(100, max(1, (int)($_GET['limit'] ?? 50)));
            $offset = ($page - 1) * $limit;

            $stmtCount = $pdo->prepare("
                SELECT COUNT(*) FROM prestamos p
                WHERE p.estado_prestamo = 'por_devolver'
            ");
            $stmtCount->execute();
            $total = (int) $stmtCount->fetchColumn();

            $stmt = $pdo->prepare("
                SELECT 
                    p.cve_prestamo,
                    p.cve_bien,
                    b.nombre as nombre_bien,
                    b.foto_drive_id,
                    b.foto_url,
                    pe.nombre || ' ' || COALESCE(pe.apellido_paterno, '') || ' ' || COALESCE(pe.apellido_materno, '') as nombre_solicitante,
                    p.fecha_devolucion_pactada,
                    p.estado_prestamo,
                    p.observaciones,
                    enc_p.nombre as encargado_nombre,
                    enc_p.apellido_paterno as encargado_apellido
                FROM prestamos p
                JOIN bienes b ON p.cve_bien = b.cve_bien
                JOIN persona pe ON p.cve_persona_solicita = pe.cve_persona
                LEFT JOIN persona enc_p ON b.cve_encargado = enc_p.cve_persona
                WHERE p.estado_prestamo = 'por_devolver'
                ORDER BY p.fecha_solicitud DESC
                LIMIT :limit OFFSET :offset
            ");
            $stmt->execute([':limit' => $limit, ':offset' => $offset]);
            
            $prestamos = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Logger::info("Listado general de devoluciones pendientes", ['total' => $total, 'page' => $page, 'limit' => $limit]);

            Flight::json(ResponseFormatter::paginated($prestamos, $page, $limit, $total));

        } catch (\Exception $e) {
            Logger::error("Error al listar todas las devoluciones pendientes", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }
}
