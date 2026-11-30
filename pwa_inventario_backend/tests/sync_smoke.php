<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/database.php';

use App\Lib\SyncService;

function check(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FALLO: {$msg}\n");
        exit(1);
    }
    echo "ok - {$msg}\n";
}

$pdo = getPgInventarioConnection();

function limpiar(PDO $pdo): void
{
    $tombstoneIds = [
        'bienes' => $pdo->query("
            SELECT cve_bien
            FROM bienes
            WHERE nombre IN ('SMOKE bien temporal', 'SMOKE bien tombstone')
            UNION
            SELECT (resultado->>'cve_resultado')::int
            FROM sync_operaciones
            WHERE client_op_id IN ('smoke-temp-bien', 'smoke-tombstone-bien')
              AND resultado IS NOT NULL
        ")->fetchAll(PDO::FETCH_COLUMN),
        'prestamos' => $pdo->query("
            SELECT cve_prestamo FROM prestamos WHERE observaciones LIKE 'SMOKE%'
        ")->fetchAll(PDO::FETCH_COLUMN),
        'auditorias' => $pdo->query("
            SELECT cve_auditoria FROM auditorias WHERE observaciones_generales LIKE 'SMOKE%'
        ")->fetchAll(PDO::FETCH_COLUMN),
        'auditoria_detalle' => $pdo->query("
            SELECT cve_auditoria_det
            FROM auditoria_detalle
            WHERE cve_auditoria IN (
                SELECT cve_auditoria FROM auditorias WHERE observaciones_generales LIKE 'SMOKE%'
            )
        ")->fetchAll(PDO::FETCH_COLUMN),
    ];

    $pdo->exec("DELETE FROM auditoria_detalle WHERE cve_auditoria IN (SELECT cve_auditoria FROM auditorias WHERE observaciones_generales LIKE 'SMOKE%')");
    $pdo->exec("DELETE FROM auditorias WHERE observaciones_generales LIKE 'SMOKE%'");
    $pdo->exec("DELETE FROM prestamos WHERE observaciones LIKE 'SMOKE%'");
    $pdo->exec("DELETE FROM bienes WHERE nombre IN ('SMOKE bien temporal', 'SMOKE bien tombstone')");
    $deleteTombstone = $pdo->prepare('DELETE FROM sync_tombstones WHERE entidad = :entidad AND pk = :pk');
    foreach ($tombstoneIds as $entidad => $ids) {
        foreach ($ids as $id) {
            $deleteTombstone->execute([':entidad' => $entidad, ':pk' => (int) $id]);
        }
    }
    $pdo->exec("DELETE FROM sync_operaciones WHERE client_op_id LIKE 'smoke-%'");
    $pdo->exec("UPDATE bienes SET estado_prestamo = 'disponible' WHERE cve_bien = 5");
}

limpiar($pdo);

$admin = new SyncService($pdo, ['usuario' => 1, 'rol' => 'Administrador', 'persona' => 1]);
$estudiante = new SyncService($pdo, ['usuario' => 4, 'rol' => 'Estudiante', 'persona' => 8]);

// 1. auditoría aplicada
$r = $admin->push([
    'device_id' => 'smoke-device',
    'operaciones' => [[
        'client_op_id' => 'smoke-aud-1',
        'tipo' => 'auditoria.registrar',
        'payload' => [
            'observaciones_generales' => 'SMOKE auditoría',
            'detalles' => [['cve_bien' => 5, 'encontrado' => true, 'estado_encontrado' => 'bueno']],
        ],
    ]],
]);
check($r['resultados'][0]['estado'] === 'aplicada', 'auditoría aplicada');
$cveAuditoria = $r['resultados'][0]['cve_resultado'];

// 2. reintento idempotente
$r = $admin->push([
    'device_id' => 'smoke-device',
    'operaciones' => [[
        'client_op_id' => 'smoke-aud-1',
        'tipo' => 'auditoria.registrar',
        'payload' => ['observaciones_generales' => 'SMOKE auditoría', 'detalles' => []],
    ]],
]);
check($r['resultados'][0]['estado'] === 'duplicada', 'reintento devuelve duplicada');
check((int) $r['resultados'][0]['resultado']['cve_resultado'] === $cveAuditoria, 'duplicada conserva el id original');

// 3. préstamo aplicado + segundo dispositivo en conflicto
$payloadPrestamo = [
    'cve_bien' => 5,
    'fecha_devolucion_pactada' => '2026-12-15T10:00:00Z',
    'observaciones' => 'SMOKE préstamo',
];
$r = $admin->push(['device_id' => 'dev-a', 'operaciones' => [[
    'client_op_id' => 'smoke-pres-1', 'tipo' => 'prestamo.solicitar', 'payload' => $payloadPrestamo,
]]]);
check($r['resultados'][0]['estado'] === 'aplicada', 'préstamo aplicado');

$r = $admin->push(['device_id' => 'dev-b', 'operaciones' => [[
    'client_op_id' => 'smoke-pres-2', 'tipo' => 'prestamo.solicitar', 'payload' => $payloadPrestamo,
]]]);
check($r['resultados'][0]['estado'] === 'conflicto', 'segundo préstamo es conflicto');
check($r['resultados'][0]['codigo'] === 'BIEN_NO_DISPONIBLE', 'código de conflicto correcto');

// 4. conflicto de versión en bien.actualizar
$r = $admin->push(['device_id' => 'dev-a', 'operaciones' => [[
    'client_op_id' => 'smoke-bien-1',
    'tipo' => 'bien.actualizar',
    'payload' => [
        'cve_bien' => 5,
        'nombre' => 'SMOKE bien',
        'cve_aula' => 1,
        'no_serie' => 'SMOKE-SERIE',
        'cve_articulo' => 1,
        'cve_encargado' => 1,
        'costo_unitario' => 100,
        'updated_at_base' => '2000-01-01T00:00:00Z',
    ],
]]]);
check($r['resultados'][0]['estado'] === 'conflicto', 'versión vieja es conflicto');
check($r['resultados'][0]['codigo'] === 'CONFLICTO_VERSION', 'código de versión correcto');

// 5. pull incremental con cursor
$r = $admin->pull(['since' => '2000-01-01T00:00:00Z', 'entidades' => 'bienes,aulas,catalogos', 'limit' => 3]);
check(isset($r['entidades']['bienes']), 'pull devuelve bienes');
check(count($r['entidades']['bienes']) <= 3, 'pull respeta limit');
check($r['next_cursor'] !== null, 'pull entrega next_cursor');

$r2 = $admin->pull(['since' => '2000-01-01T00:00:00Z', 'entidades' => 'bienes,aulas,catalogos', 'limit' => 3, 'cursor' => $r['next_cursor']]);
check(isset($r2['entidades']), 'pull con cursor responde');

// 6. filtro por rol: estudiante no ve bienes inactivos
$r = $estudiante->pull(['since' => '2000-01-01T00:00:00Z', 'entidades' => 'bienes', 'limit' => 500]);
$inactivos = array_filter($r['entidades']['bienes'], fn ($b) => !$b['activo']);
check($inactivos === [], 'estudiante solo ve bienes activos');

// 7. estado
$r = $admin->estado();
check(isset($r['estados']['aplicada']) && $r['total'] >= 2, 'estado cuenta operaciones');

// 8. bien temporal referenciado por préstamo en el mismo lote
$loteTemporal = [
    'device_id' => 'smoke-device',
    'operaciones' => [
        [
            'client_op_id' => 'smoke-temp-bien',
            'tipo' => 'bien.registrar',
            'temp_id' => 'temp-bien-smoke',
            'payload' => [
                'nombre' => 'SMOKE bien temporal',
                'codigo_barras' => 'SMOKE-TEMP-001',
                'cve_aula' => 1,
                'cve_encargado' => 1,
                'cve_articulo' => 1,
                'costo_unitario' => 50,
            ],
        ],
        [
            'client_op_id' => 'smoke-temp-prestamo',
            'tipo' => 'prestamo.solicitar',
            'payload' => [
                'cve_bien' => ['$ref' => 'temp-bien-smoke'],
                'fecha_devolucion_pactada' => '2026-12-31T10:00:00Z',
                'observaciones' => 'SMOKE préstamo temporal',
            ],
        ],
    ],
];
$r = $admin->push($loteTemporal);
check($r['resultados'][0]['estado'] === 'aplicada', 'bien temporal aplicado');
check($r['resultados'][1]['estado'] === 'aplicada', 'préstamo usa el bien temporal resuelto');
$cveBienTemporal = (int) $r['resultados'][0]['cve_resultado'];
check(
    (int) ($r['resultados'][0]['mapeo_ids']['temp-bien-smoke'] ?? 0) === $cveBienTemporal,
    'bien temporal devuelve mapeo_ids'
);

$duplicado = $admin->push($loteTemporal);
check($duplicado['resultados'][0]['estado'] === 'duplicada', 'reenvío del lote temporal es duplicado');
check(
    (int) ($duplicado['resultados'][0]['mapeo_ids']['temp-bien-smoke'] ?? 0) === $cveBienTemporal,
    'duplicada conserva mapeo_ids'
);

// 9. borrado físico de un bien genera tombstone incremental
$r = $admin->push([
    'device_id' => 'smoke-device',
    'operaciones' => [[
        'client_op_id' => 'smoke-tombstone-bien',
        'tipo' => 'bien.registrar',
        'payload' => [
            'nombre' => 'SMOKE bien tombstone',
            'codigo_barras' => 'SMOKE-TOMBSTONE-001',
            'cve_aula' => 1,
            'cve_encargado' => 1,
            'cve_articulo' => 1,
            'costo_unitario' => 50,
        ],
    ]],
]);
check($r['resultados'][0]['estado'] === 'aplicada', 'bien tombstone creado');
$cveBienEliminado = (int) $r['resultados'][0]['cve_resultado'];
$since = $admin->estado()['server_time'];
$stmt = $pdo->prepare('DELETE FROM bienes WHERE cve_bien = :id');
$stmt->execute([':id' => $cveBienEliminado]);
check($stmt->rowCount() === 1, 'bien de prueba eliminado físicamente');
$pullBajas = $admin->pull(['since' => $since, 'entidades' => 'bienes', 'limit' => 500]);
$tombstones = $pullBajas['entidades']['tombstones'] ?? [];
$bajaEncontrada = array_filter(
    $tombstones,
    static fn (array $row): bool => $row['entidad'] === 'bienes' && (int) $row['pk'] === $cveBienEliminado
);
check($bajaEncontrada !== [], 'pull incremental devuelve tombstone del bien eliminado');

limpiar($pdo);
echo "TODO OK\n";
