<?php

namespace App\Lib;

use Flight;

/**
 * Middleware del módulo profesor: JWT válido + rol "Profesor".
 *
 * Usar después de definir authMiddleware() en routes/routes.php.
 * Ver docs/MODULO_PROFESOR_API.md y docs/WORKFLOW.md.
 */
class ProfesorMiddleware
{
    public static function requireProfesorRole(): bool
    {
        if (!authMiddleware()) {
            return false;
        }

        $user = Flight::get('user');
        if (($user->rol ?? '') !== 'Profesor') {
            Flight::json(ResponseFormatter::forbidden('Solo el rol Profesor puede acceder a este módulo'), 403);
            return false;
        }

        return true;
    }
}
