<?php

namespace App\Lib;

use Flight;

/**
 * Middleware del módulo alumno: JWT válido + rol "Estudiante" (tabla public.roles).
 *
 * En el sandbox el usuario de prueba `alumno` tiene rol Estudiante; el JWT incluye ese nombre.
 * Ver docs/ALUMNO_ENDPOINTS.md.
 */
class AlumnoMiddleware
{
    public static function requireAlumnoRole(): bool
    {
        if (!authMiddleware()) {
            return false;
        }

        $user = Flight::get('user');
        if (($user->rol ?? '') !== 'Estudiante') {
            Flight::json(
                ResponseFormatter::forbidden('Solo el rol Estudiante puede acceder al módulo alumno'),
                403
            );
            return false;
        }

        return true;
    }
}
