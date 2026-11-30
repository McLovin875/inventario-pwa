<?php
/**
 * Entry Point - SIEstSandboxBackend
 */

require_once __DIR__ . '/vendor/autoload.php';

if (file_exists(__DIR__ . '/.env')) {
    Dotenv\Dotenv::createImmutable(__DIR__)->safeLoad();
}

// =============================================================================
// CORS: orígenes permitidos desde FRONTEND_URL (lista separada por comas)
// =============================================================================
$origenes = array_filter(array_map('trim', explode(',', (string) ($_ENV['FRONTEND_URL'] ?? 'http://localhost:4200'))));
$origen = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origen !== '' && in_array($origen, $origenes, true)) {
    header('Access-Control-Allow-Origin: ' . $origen);
    header('Access-Control-Allow-Credentials: true');
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, X-Client-Op-Id, X-Device-Id');
header('Access-Control-Max-Age: 86400');

// Cabeceras de seguridad básicas
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/routes/routes.php';
