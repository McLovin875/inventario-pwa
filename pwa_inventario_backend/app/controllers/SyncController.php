<?php

declare(strict_types=1);

namespace app\controllers;

use App\Lib\Logger;
use App\Lib\ResponseFormatter;
use App\Lib\SyncConflictException;
use App\Lib\SyncService;
use App\Lib\ValidationException;
use Flight;
use PDO;

class SyncController
{
    private static function db(): PDO
    {
        require_once __DIR__ . '/../../config/database.php';
        return getPgInventarioConnection();
    }

    private static function ctx(): ?array
    {
        $user = Flight::get('user');
        if (!$user || empty($user->sub)) {
            Flight::json(ResponseFormatter::unauthorized('No se pudo identificar al usuario'), 401);
            return null;
        }
        return [
            'usuario' => (int) $user->sub,
            'rol' => (string) ($user->rol ?? ''),
            'persona' => (int) ($user->cve_persona ?? 0),
        ];
    }

    private static function noStore(): void
    {
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('Pragma: no-cache');
    }

    private static function leerCuerpo(): ?array
    {
        $max = (int) ($_ENV['SYNC_MAX_BODY_BYTES'] ?? 2097152);
        $declarado = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($declarado > $max) {
            Flight::json(ResponseFormatter::error('El cuerpo de la solicitud es demasiado grande', 'PAYLOAD_TOO_LARGE'), 413);
            return null;
        }

        $raw = file_get_contents('php://input');
        if ($raw === false || strlen($raw) > $max) {
            Flight::json(ResponseFormatter::error('El cuerpo de la solicitud es demasiado grande', 'PAYLOAD_TOO_LARGE'), 413);
            return null;
        }

        $body = json_decode($raw, true);
        if (!is_array($body)) {
            Flight::json(ResponseFormatter::validationError([['field' => 'body', 'message' => 'JSON inválido']]), 400);
            return null;
        }
        return $body;
    }

    public static function push(): void
    {
        self::noStore();
        try {
            $body = self::leerCuerpo();
            if ($body === null) {
                return;
            }
            $ctx = self::ctx();
            if ($ctx === null) {
                return;
            }
            $resultado = (new SyncService(self::db(), $ctx))->push($body);
            Flight::json(ResponseFormatter::success($resultado), 200);
        } catch (ValidationException $e) {
            Flight::json(ResponseFormatter::validationError([['field' => 'sync', 'message' => $e->getMessage()]]), $e->getCode() ?: 400);
        } catch (SyncConflictException $e) {
            Flight::json(ResponseFormatter::error($e->getMessage(), $e->getCodigoConflicto()), 409);
        } catch (\Throwable $e) {
            Logger::error('SyncController::push', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error('Error interno al sincronizar', 'SYNC_ERROR'), 500);
        }
    }

    public static function pull(): void
    {
        self::noStore();
        try {
            $ctx = self::ctx();
            if ($ctx === null) {
                return;
            }
            $resultado = (new SyncService(self::db(), $ctx))->pull($_GET);
            Flight::json(ResponseFormatter::success($resultado), 200);
        } catch (ValidationException $e) {
            Flight::json(ResponseFormatter::validationError([['field' => 'sync', 'message' => $e->getMessage()]]), $e->getCode() ?: 400);
        } catch (\Throwable $e) {
            Logger::error('SyncController::pull', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error('Error interno al descargar cambios', 'SYNC_ERROR'), 500);
        }
    }

    public static function estado(): void
    {
        self::noStore();
        try {
            $ctx = self::ctx();
            if ($ctx === null) {
                return;
            }
            $resultado = (new SyncService(self::db(), $ctx))->estado();
            Flight::json(ResponseFormatter::success($resultado), 200);
        } catch (\Throwable $e) {
            Logger::error('SyncController::estado', ['error' => $e->getMessage()]);
            Flight::json(ResponseFormatter::error('Error interno al consultar el estado', 'SYNC_ERROR'), 500);
        }
    }
}
