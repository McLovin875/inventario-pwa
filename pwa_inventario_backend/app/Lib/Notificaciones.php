<?php

declare(strict_types=1);

namespace app\Lib;

use PDO;

/**
 * Notificaciones internas del flujo de préstamos.
 *
 * Se guardan en la tabla notificaciones y el frontend las consulta por persona.
 * Un fallo al notificar nunca debe tumbar la operación principal.
 */
class Notificaciones
{
    public static function crear(
        PDO $pdo,
        int $cvePersona,
        string $titulo,
        string $mensaje,
        string $tipo = 'info',
        ?int $cvePrestamo = null
    ): void {
        if ($cvePersona < 1) {
            return;
        }

        try {
            $stmt = $pdo->prepare("
                INSERT INTO notificaciones (cve_persona, titulo, mensaje, tipo, cve_prestamo)
                VALUES (:persona, :titulo, :mensaje, :tipo, :prestamo)
            ");
            $stmt->execute([
                ':persona' => $cvePersona,
                ':titulo' => mb_substr($titulo, 0, 120),
                ':mensaje' => $mensaje,
                ':tipo' => $tipo,
                ':prestamo' => $cvePrestamo,
            ]);
        } catch (\Throwable $e) {
            error_log('No se pudo crear la notificación: ' . $e->getMessage());
        }
    }
}
