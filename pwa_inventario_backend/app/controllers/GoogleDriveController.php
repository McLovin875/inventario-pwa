<?php

declare(strict_types=1);

namespace app\controllers;

use Flight;
use PDO;
use App\Lib\ResponseFormatter;
use App\Lib\Logger;
use App\Lib\AuditLog;
use App\Lib\GoogleDriveService;

/**
 * GoogleDriveController - Subir y eliminar fotos de bienes en Google Drive
 * 
 * Endpoints disponibles:
 * - POST /api/v1/bienes/@id/foto     -> Subir foto a Google Drive
 * - DELETE /api/v1/bienes/@id/foto/@drive_id -> Eliminar foto de Google Drive
 */
class GoogleDriveController
{
    private const MAX_FILE_SIZE = 5 * 1024 * 1024; // 5MB
    private const ALLOWED_TYPES = ['image/jpeg', 'image/png', 'image/jpg', 'image/webp'];

    /**
     * Obtiene conexión a BD
     */
    private static function getDb(): PDO
    {
        require_once __DIR__ . '/../../config/database.php';
        return getPgInventarioConnection();
    }

    /**
     * POST /api/v1/bienes/@id/foto
     * 
     * Sube una foto del bien a Google Drive y guarda el link en BD.
     * 
     * Request: multipart/form-data
     *   - foto: archivo (requerido)
     */
    public static function subirFoto(int $id): void
    {
        try {
            // 1. Validar que existe el bien
            $pdo = self::getDb();
            $stmt = $pdo->prepare("SELECT cve_bien, nombre FROM bienes WHERE cve_bien = :id AND activo = true");
            $stmt->execute([':id' => $id]);
            $bien = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$bien) {
                Flight::json(ResponseFormatter::error("Bien no encontrado", 'NOT_FOUND'), 404);
                return;
            }

            // Idempotencia: si el cliente reenvía la misma operación, devolver el resultado previo.
            $clientOpId = trim((string) ($_SERVER['HTTP_X_CLIENT_OP_ID'] ?? ''));
            if ($clientOpId !== '') {
                $previo = self::resultadoFotoDuplicada($pdo, $clientOpId);
                if ($previo !== null) {
                    Flight::json(ResponseFormatter::success($previo + ['duplicada' => true]), 200);
                    return;
                }
            }

            // 2. Obtener archivo del request
            $request = Flight::request();
            $files = $request->files;
            
            if (empty($files['foto'])) {
                Flight::json(ResponseFormatter::error("No se recibió archivo", 'FILE_REQUIRED'), 400);
                return;
            }

            $file = $files['foto'];
            
            // Validaciones del archivo
            if ($file['error'] !== UPLOAD_ERR_OK) {
                Flight::json(ResponseFormatter::error("Error al subir archivo", 'UPLOAD_ERROR'), 400);
                return;
            }

            if ($file['size'] > self::MAX_FILE_SIZE) {
                Flight::json(ResponseFormatter::error("El archivo excede 5MB", 'FILE_TOO_LARGE'), 400);
                return;
            }

            $mimeType = self::detectarMime($file['tmp_name']);
            if (!in_array($mimeType, self::ALLOWED_TYPES, true)) {
                Flight::json(ResponseFormatter::error("Formato no permitido. Use JPG, PNG o WEBP", 'INVALID_MIME'), 400);
                return;
            }

            // 3. Leer contenido del archivo
            $tmpPath = $file['tmp_name'];
            $originalName = $file['name'];
            $binaryData = file_get_contents($tmpPath);

            // 4. Generar nombre único: bien_{id}_{timestamp}.ext
            $ext = self::extensionPorMime($mimeType);
            $filename = "bien_{$id}_" . time() . ".{$ext}";

            // 5. Subir a Google Drive (error controlado si no está configurado)
            if (empty($_ENV['GOOGLE_CLIENT_ID']) || empty($_ENV['GOOGLE_CLIENT_SECRET'])) {
                Flight::json(ResponseFormatter::error('Google Drive no está configurado', 'GOOGLE_DRIVE_NO_CONFIGURADO'), 503);
                return;
            }
            $drive = new GoogleDriveService();
            $result = $drive->uploadBinary($binaryData, $filename);

            // 6. Guardar en BD
            $webViewLink = $result['web_view_link'];
            $fileId = $result['file_id'];

            // Si ya tenía foto anterior, la conservamos (puede avere varias fotos)
            // Opcional: actualizar con la última foto
            $updateStmt = $pdo->prepare("
                UPDATE bienes 
                SET foto_url = :foto_url, 
                    foto_drive_id = :foto_drive_id 
                WHERE cve_bien = :id
            ");
            $updateStmt->execute([
                ':foto_url' => $webViewLink,
                ':foto_drive_id' => $fileId,
                ':id' => $id
            ]);

            if ($clientOpId !== '') {
                $pdo->prepare("
                    INSERT INTO sync_operaciones
                        (client_op_id, cve_usuario, tipo, payload, estado, resultado)
                    VALUES
                        (:id, :usuario, 'bien.foto', CAST(:payload AS jsonb), 'aplicada', CAST(:resultado AS jsonb))
                ")->execute([
                    ':id' => $clientOpId,
                    ':usuario' => (int) (Flight::get('user_id') ?? 0),
                    ':payload' => json_encode(['cve_bien' => $id], JSON_UNESCAPED_UNICODE),
                    ':resultado' => json_encode([
                        'cve_bien' => $id,
                        'foto_url' => $webViewLink,
                        'foto_drive_id' => $fileId,
                    ], JSON_UNESCAPED_UNICODE),
                ]);
            }

            // 7. Log de auditoría
            AuditLog::update('bienes', $id, ['foto_url' => 'old'], ['foto_url' => $webViewLink]);

            // 8. Responder
            Flight::json(ResponseFormatter::success([
                'foto_url' => $webViewLink,
                'foto_drive_id' => $fileId,
                'nombre_original' => $originalName
            ]), 200);

        } catch (\Exception $e) {
            Logger::error("GoogleDriveController::subirFoto", ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error('Error al subir foto', 'FOTO_ERROR'), 500);
        }
    }

    /**
     * DELETE /api/v1/bienes/@id/foto/@drive_id
     * 
     * Elimina una foto del bien de Google Drive.
     */
    public static function eliminarFoto(int $id, string $driveId): void
    {
        try {
            $pdo = self::getDb();

            // 1. Verificar que el bien tiene esa foto asociada
            $stmt = $pdo->prepare("SELECT foto_drive_id, nombre FROM bienes WHERE cve_bien = :id");
            $stmt->execute([':id' => $id]);
            $bien = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$bien) {
                Flight::json(ResponseFormatter::error("Bien no encontrado", 'NOT_FOUND'), 404);
                return;
            }

            if ($bien['foto_drive_id'] !== $driveId) {
                Flight::json(ResponseFormatter::error("Foto no asociada a este bien", 'FOTO_NOT_ASSOCIATED'), 400);
                return;
            }

            // 2. Eliminar de Google Drive
            $drive = new GoogleDriveService();
            $drive->delete($driveId);

            // 3. Limpiar en BD
            $updateStmt = $pdo->prepare("
                UPDATE bienes 
                SET foto_url = NULL, 
                    foto_drive_id = NULL 
                WHERE cve_bien = :id
            ");
            $updateStmt->execute([':id' => $id]);

            // 4. Log
            AuditLog::update('bienes', $id, ['foto_drive_id' => $driveId], ['foto_drive_id' => null]);

            Flight::json(ResponseFormatter::success([
                'message' => 'Foto eliminada correctamente'
            ]), 200);

        } catch (\Exception $e) {
            Logger::error("GoogleDriveController::eliminarFoto", $e->getMessage());
            Flight::json(ResponseFormatter::error("Error al eliminar foto: " . $e->getMessage(), 'FOTO_DELETE_ERROR'), 500);
        }
    }

    /**
     * GET /api/v1/bienes/@id/foto
     * 
     * Ver datos de la foto del bien (NO el archivo, solo metadata).
     */
    public static function verFoto(int $id): void
    {
        try {
            $pdo = self::getDb();
            
            $stmt = $pdo->prepare("
                SELECT b.foto_url, b.foto_drive_id, b.nombre 
                FROM bienes b 
                WHERE b.cve_bien = :id
            ");
            $stmt->execute([':id' => $id]);
            $bien = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$bien) {
                Flight::json(ResponseFormatter::error("Bien no encontrado", 'NOT_FOUND'), 404);
                return;
            }

            Flight::json(ResponseFormatter::success([
                'bien' => $bien['nombre'],
                'foto_url' => $bien['foto_url'],
                'foto_drive_id' => $bien['foto_drive_id']
            ]), 200);

        } catch (\Exception $e) {
            Logger::error("GoogleDriveController::verFoto", $e->getMessage());
            Flight::json(ResponseFormatter::error("Error al obtener foto", 'FOTO_GET_ERROR'), 500);
        }
    }

    /**
     * GET /api/v1/google-auth
     * 
     * Redirige al usuario a la pantalla de consentimiento de Google para generar el token.
     */
    public static function getAuthUrl(): void
    {
        try {
            $drive = new GoogleDriveService();
            $authUrl = $drive->getAuthUrl();
            // Redirigir al usuario
            Flight::redirect($authUrl);
        } catch (\Exception $e) {
            Flight::json(ResponseFormatter::error("Error al generar URL de Auth", 'GOOGLE_AUTH_ERROR'), 500);
        }
    }

    /**
     * GET /api/v1/google-callback
     * 
     * Recibe el código de Google y guarda el token.json.
     */
    public static function handleCallback(): void
    {
        $request = Flight::request();
        // Intentar obtener el código de Flight, o directo de $_GET por si falla el enrutador
        $code = $request->query->code ?? $_GET['code'] ?? null;

        $error = $request->query->error ?? $_GET['error'] ?? null;

        if (!empty($error)) {
            Flight::json(ResponseFormatter::error("Google retornó un error: $error", 'GOOGLE_OAUTH_ERROR'), 400);
            return;
        }

        if (empty($code)) {
            Flight::json(ResponseFormatter::error("No se recibió código de autorización (el parámetro 'code' está vacío)", 'GOOGLE_OAUTH_CODE_REQUIRED'), 400);
            return;
        }

        try {
            $drive = new GoogleDriveService();
            $drive->saveToken($code);
            
            // Éxito
            echo "<h1>¡Éxito!</h1>";
            echo "<p>El archivo <b>token.json</b> se ha generado correctamente.</p>";
            echo "<p>Ya puedes cerrar esta pestaña y usar la subida de imágenes en tu frontend.</p>";
        } catch (\Exception $e) {
            Flight::json(ResponseFormatter::error("Error al guardar el token", 'GOOGLE_TOKEN_SAVE_ERROR'), 500);
        }
    }

    private static function resultadoFotoDuplicada(PDO $pdo, string $clientOpId): ?array
    {
        $stmt = $pdo->prepare("
            SELECT resultado
            FROM sync_operaciones
            WHERE client_op_id = :id AND tipo = 'bien.foto'
        ");
        $stmt->execute([':id' => $clientOpId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $resultado = json_decode((string) $row['resultado'], true);
        return is_array($resultado) ? $resultado : null;
    }

    private static function detectarMime(string $path): string
    {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($path);
        return is_string($mime) ? $mime : '';
    }

    private static function extensionPorMime(string $mime): string
    {
        return match ($mime) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'jpg',
        };
    }
}