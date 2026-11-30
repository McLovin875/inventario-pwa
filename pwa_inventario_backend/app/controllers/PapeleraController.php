<?php

namespace app\controllers;

use App\Lib\ResponseFormatter;
use App\Lib\Logger;
use Flight;
use PDO;

/**
 * Controlador para gestionar la Papelera (Bienes Inactivos).
 */
class PapeleraController
{
    private static function getDb(): PDO
    {
        require_once __DIR__ . '/../../config/database.php';
        return getPgInventarioConnection();
    }

    /**
     * GET /api/v1/papelera/bienes
     * Retorna todos los bienes inactivos (activo = false).
     */
    public static function listarBienesInactivos(): void
    {
        try {
            $pdo = self::getDb();

            $stmt = $pdo->prepare("
                SELECT 
                    cve_bien, 
                    no_serie, 
                    nombre, 
                    estado_fisico,
                    foto_url,
                    foto_drive_id
                FROM bienes
                WHERE activo = false
                ORDER BY nombre ASC
            ");
            $stmt->execute();
            
            $bienes = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Logger::info("Listado simplificado de bienes inactivos (Papelera) consultado", ['total' => count($bienes)]);

            Flight::json(ResponseFormatter::success($bienes));

        } catch (\Exception $e) {
            Logger::error("Error al listar bienes inactivos", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    /**
     * PUT /api/v1/papelera/desactivar/@id
     * Desactiva un bien (activo = false), moviéndolo a la papelera.
     */
    public static function desactivarBien(int $id): void
    {
        try {
            $pdo = self::getDb();

            $stmt = $pdo->prepare("
                UPDATE bienes
                SET activo = false
                WHERE cve_bien = :id
                RETURNING nombre
            ");
            $stmt->execute([':id' => $id]);
            $bien = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$bien) {
                Flight::json(ResponseFormatter::error("No se encontró el bien con ID: $id", 404), 404);
                return;
            }

            Logger::info("Bien desactivado (enviado a papelera)", ['cve_bien' => $id, 'nombre' => $bien['nombre']]);

            Flight::json(ResponseFormatter::success(null));

        } catch (\Exception $e) {
            Logger::error("Error al desactivar bien", ['cve_bien' => $id, 'error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    /**
     * PUT /api/v1/papelera/restaurar/@id
     * Restaura un bien (activo = true) de la papelera.
     */
    public static function restaurarBien(int $id): void
    {
        try {
            $pdo = self::getDb();

            $stmt = $pdo->prepare("
                UPDATE bienes
                SET activo = true
                WHERE cve_bien = :id
                RETURNING nombre
            ");
            $stmt->execute([':id' => $id]);
            $bien = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$bien) {
                Flight::json(ResponseFormatter::error("No se encontró el bien inactivo con ID: $id", 404), 404);
                return;
            }

            Logger::info("Bien restaurado de la papelera", ['cve_bien' => $id, 'nombre' => $bien['nombre']]);

            Flight::json(ResponseFormatter::success(null));

        } catch (\Exception $e) {
            Logger::error("Error al restaurar bien", ['cve_bien' => $id, 'error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    /**
     * DELETE /api/v1/papelera/eliminar/@id
     * Elimina permanentemente un bien de la base de datos.
     */
    public static function eliminarBienPermanente(int $id): void
    {
        try {
            $pdo = self::getDb();

            // Primero obtener el nombre para el log
            $stmtName = $pdo->prepare("SELECT nombre FROM bienes WHERE cve_bien = :id");
            $stmtName->execute([':id' => $id]);
            $bien = $stmtName->fetch(PDO::FETCH_ASSOC);

            if (!$bien) {
                Flight::json(ResponseFormatter::error("No se encontró el bien con ID: $id", 404), 404);
                return;
            }

            $pdo->beginTransaction();

            // Eliminar registros dependientes primero
            $pdo->prepare("DELETE FROM auditoria_detalle WHERE cve_bien = :id")->execute([':id' => $id]);
            $pdo->prepare("DELETE FROM prestamos WHERE cve_bien = :id")->execute([':id' => $id]);

            // Eliminar el bien
            $stmt = $pdo->prepare("DELETE FROM bienes WHERE cve_bien = :id");
            $stmt->execute([':id' => $id]);

            $pdo->commit();

            Logger::info("Bien eliminado permanentemente", ['cve_bien' => $id, 'nombre' => $bien['nombre']]);

            Flight::json(ResponseFormatter::success(null));

        } catch (\Exception $e) {
            if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
            Logger::error("Error al eliminar bien permanentemente", ['cve_bien' => $id, 'error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    /**
     * GET /api/v1/papelera/bienes/persona/@cve_persona
     */
    public static function listarBienesInactivosPorPersona(int $cve_persona): void
    {
        try {
            $pdo = self::getDb();

            $stmt = $pdo->prepare("
                SELECT
                    b.cve_bien,
                    b.no_serie,
                    b.nombre,
                    b.estado_fisico,
                    a.nombre AS nombre_aula,
                    b.foto_url,
                    b.foto_drive_id
                FROM bienes b
                LEFT JOIN aula a ON b.cve_aula = a.cve_aula
                LEFT JOIN profesor pr ON a.cve_profesor = pr.cve_profesor
                WHERE b.activo = false
                AND (pr.cve_persona = :cve_persona OR b.cve_encargado = :cve_persona2)
                ORDER BY b.nombre ASC
            ");
            $stmt->execute([
                ':cve_persona' => $cve_persona,
                ':cve_persona2' => $cve_persona
            ]);
            
            $bienes = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Logger::info("Listado simplificado de bienes inactivos por persona consultado", [
                'cve_persona' => $cve_persona,
                'total' => count($bienes)
            ]);

            Flight::json(ResponseFormatter::success($bienes));

        } catch (\Exception $e) {
            Logger::error("Error al listar bienes inactivos por persona", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }

    /**
     * GET /api/v1/papelera/bienes/@id
     * Obtiene el detalle completo de un bien inactivo por su ID.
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
                    m.nombre_modelo,
                    mar.nombre_marca,
                    a.nombre as nombre_aula,
                    e.nombre as nombre_edificio
                FROM bienes b
                LEFT JOIN modelos m ON b.cve_modelo = m.cve_modelo
                LEFT JOIN marcas mar ON m.cve_marca = mar.cve_marca
                LEFT JOIN aula a ON b.cve_aula = a.cve_aula
                LEFT JOIN edificio e ON a.cve_edificio = e.cve_edificio
                WHERE b.cve_bien = :id AND b.activo = false
            ");
            $stmt->execute([':id' => $id]);
            $bien = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$bien) {
                Flight::json(ResponseFormatter::error("No se encontró el bien inactivo con ID: $id", 404), 404);
                return;
            }

            Flight::json(ResponseFormatter::success($bien));

        } catch (\Exception $e) {
            Logger::error("Error al obtener detalle del bien inactivo", ['id' => $id, 'error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error($e->getMessage()), 500);
        }
    }
}