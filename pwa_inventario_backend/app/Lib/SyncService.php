<?php

declare(strict_types=1);

namespace App\Lib;

use app\controllers\BarcodeController;
use app\Lib\Logger;
use DateTimeImmutable;
use PDO;
use PDOException;

/**
 * Motor de sincronización offline-first.
 *
 * Push idempotente por client_op_id, conflictos de negocio estables y pull
 * incremental por cursor con filtros por rol.
 */
class SyncService
{
    private const ROLES_AUDITORIA = ['Administrador', 'Profesor', 'Director'];
    private const ROLES_BIEN = ['Administrador', 'Profesor'];

    private const ENTIDADES = [
        'tipos_bien' => ['tipos_bien', 'cve_tipo', 'updated_at'],
        'familias' => ['familias_articulos', 'cve_familia', 'updated_at'],
        'articulos' => ['articulos', 'cve_articulo', 'updated_at'],
        'marcas' => ['marcas', 'cve_marca', 'updated_at'],
        'modelos' => ['modelos', 'cve_modelo', 'updated_at'],
        'edificios' => ['edificio', 'cve_edificio', 'updated_at'],
        'tipos_aula' => ['tipo_aula', 'cve_tipo_aula', 'updated_at'],
        'motivos' => ['motivo_de_movimiento', 'cve_motivo', 'updated_at'],
        'aulas' => ['aula', 'cve_aula', 'updated_at'],
        'personas' => ['persona', 'cve_persona', 'updated_at'],
        'bienes' => ['bienes', 'cve_bien', 'updated_at'],
        'prestamos' => ['prestamos', 'cve_prestamo', 'updated_at'],
        'auditorias' => ['auditorias', 'cve_auditoria', 'updated_at'],
        'auditoria_detalle' => ['auditoria_detalle', 'cve_auditoria_det', 'updated_at'],
        'tombstones' => ['sync_tombstones', 'cve_tombstone', 'deleted_at'],
    ];

    private const CATALOGOS = [
        'tipos_bien', 'familias', 'articulos', 'marcas', 'modelos',
        'edificios', 'tipos_aula', 'motivos', 'aulas',
    ];

    private PDO $pdo;
    private array $ctx;

    /**
     * @param array{rol:string,persona:int,usuario:int} $ctx
     */
    public function __construct(PDO $pdo, array $ctx)
    {
        $this->pdo = $pdo;
        $this->ctx = $ctx;
    }

    /**
     * Aplica un lote de operaciones offline respetando el orden recibido.
     */
    public function push(array $body): array
    {
        $ops = $body['operaciones'] ?? null;
        if (!is_array($ops) || $ops === []) {
            throw new ValidationException('operaciones es requerido y no puede estar vacío');
        }

        $max = (int) ($_ENV['SYNC_MAX_OPS'] ?? 100);
        if (count($ops) > $max) {
            throw new ValidationException("Máximo {$max} operaciones por lote", [], 413);
        }

        $deviceId = substr((string) ($body['device_id'] ?? ''), 0, 64);
        $mapping = [];
        $resultados = [];

        foreach ($ops as $op) {
            if (!is_array($op)) {
                $resultados[] = ['client_op_id' => null, 'estado' => 'error', 'codigo' => 'OPERACION_INVALIDA'];
                continue;
            }
            $resultados[] = $this->procesarOperacion($op, $deviceId, $mapping);
        }

        return ['resultados' => $resultados, 'server_time' => $this->serverTime()];
    }

    /**
     * Descarga incremental por entidad, con paginación por cursor.
     */
    public function pull(array $query): array
    {
        $since = $this->normalizarSince($query['since'] ?? null);
        $entidades = $this->resolverEntidades($query['entidades'] ?? null);
        $limit = min(max((int) ($query['limit'] ?? 200), 1), 500);
        $cursor = $this->decodeCursor($query['cursor'] ?? null);

        $resultado = [];
        $remaining = $limit;
        $next = null;
        $start = $cursor['e'] ?? 0;

        foreach ($entidades as $idx => $entidad) {
            if ($idx < $start) {
                continue;
            }
            $curTs = ($idx === $start && $cursor !== null) ? $cursor['t'] : null;
            $curPk = ($idx === $start && $cursor !== null) ? (int) $cursor['k'] : null;

            $rows = $this->fetchEntidad($entidad, $since, $curTs, $curPk, $remaining + 1);
            if (count($rows) > $remaining) {
                $rows = array_slice($rows, 0, $remaining);
                $last = $rows[count($rows) - 1];
                $next = ['e' => $idx, 't' => (string) $last['__ts'], 'k' => (int) $last['__pk']];
                $resultado[$entidad] = $this->limpiarFilas($rows);
                break;
            }

            $resultado[$entidad] = $this->limpiarFilas($rows);
            $remaining -= count($rows);
            if ($remaining <= 0) {
                $next = ($idx + 1 < count($entidades)) ? ['e' => $idx + 1, 't' => null, 'k' => null] : null;
                break;
            }
        }

        return [
            'entidades' => $resultado,
            'next_cursor' => $next !== null ? $this->encodeCursor($next) : null,
            'server_time' => $this->serverTime(),
        ];
    }

    /**
     * Indicador de sincronización del usuario autenticado.
     */
    public function estado(): array
    {
        $stmt = $this->pdo->prepare("
            SELECT estado, COUNT(*)::int AS total
            FROM sync_operaciones
            WHERE cve_usuario = :usuario
            GROUP BY estado
        ");
        $stmt->execute([':usuario' => $this->ctx['usuario']]);
        $conteo = ['aplicada' => 0, 'conflicto' => 0, 'error' => 0];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $conteo[$row['estado']] = (int) $row['total'];
        }

        return [
            'server_time' => $this->serverTime(),
            'sync_version' => (string) ($_ENV['SYNC_VERSION'] ?? '1.0'),
            'estados' => $conteo,
            'total' => array_sum($conteo),
        ];
    }

    private function procesarOperacion(array $op, string $deviceId, array &$mapping): array
    {
        $clientOpId = trim((string) ($op['client_op_id'] ?? ''));
        $tipo = (string) ($op['tipo'] ?? '');
        $payload = $op['payload'] ?? [];

        if ($clientOpId === '' || strlen($clientOpId) > 64) {
            return ['client_op_id' => $clientOpId, 'estado' => 'error', 'codigo' => 'CLIENT_OP_ID_INVALIDO'];
        }
        if ($tipo === '' || !is_array($payload)) {
            return ['client_op_id' => $clientOpId, 'estado' => 'error', 'codigo' => 'OPERACION_INVALIDA'];
        }

        $existente = $this->buscarOperacion($clientOpId);
        if ($existente !== null && $existente['estado'] !== 'error') {
            return $this->resultadoDuplicado($clientOpId, $existente, $mapping);
        }
        if ($existente !== null) {
            $this->pdo->prepare('DELETE FROM sync_operaciones WHERE cve_sync = :id')
                ->execute([':id' => $existente['cve_sync']]);
        }

        try {
            $this->validarRol($tipo);
            $resuelto = $this->resolverRefs($payload, $mapping);
            $this->pdo->beginTransaction();
            $resultado = $this->despachar($tipo, $resuelto);
            $this->pdo->commit();
            $resultado = $this->mapearResultado($clientOpId, $op['temp_id'] ?? null, $resultado, $mapping);
            $this->registrarOperacion($clientOpId, $deviceId, $tipo, $resuelto, 'aplicada', $resultado, null, $op['fecha_cliente'] ?? null);
            return $this->salidaAplicada($clientOpId, $resultado);
        } catch (SyncConflictException $e) {
            $this->rollback();
            $resultado = ['codigo' => $e->getCodigoConflicto(), 'estado_servidor' => $e->getEstadoServidor()];
            $this->registrarOperacion($clientOpId, $deviceId, $tipo, $payload, 'conflicto', $resultado, $e->getMessage(), $op['fecha_cliente'] ?? null);
            return ['client_op_id' => $clientOpId, 'estado' => 'conflicto', 'codigo' => $e->getCodigoConflicto(), 'mensaje' => $e->getMessage(), 'estado_servidor' => $e->getEstadoServidor()];
        } catch (ValidationException $e) {
            $this->rollback();
            $resultado = ['codigo' => 'VALIDACION', 'errores' => $e->getErrors()];
            $this->registrarOperacion($clientOpId, $deviceId, $tipo, $payload, 'conflicto', $resultado, $e->getMessage(), $op['fecha_cliente'] ?? null);
            return ['client_op_id' => $clientOpId, 'estado' => 'conflicto', 'codigo' => 'VALIDACION', 'mensaje' => $e->getMessage(), 'errores' => $e->getErrors()];
        } catch (PDOException $e) {
            $this->rollback();
            return $this->salidaPdoException($clientOpId, $deviceId, $tipo, $payload, $e, $op['fecha_cliente'] ?? null);
        } catch (\Throwable $e) {
            $this->rollback();
            $this->registrarOperacion($clientOpId, $deviceId, $tipo, $payload, 'error', null, $e->getMessage(), $op['fecha_cliente'] ?? null);
            return ['client_op_id' => $clientOpId, 'estado' => 'error', 'codigo' => 'ERROR_INTERNO', 'mensaje' => $e->getMessage()];
        }
    }

    private function despachar(string $tipo, array $payload): array
    {
        return match ($tipo) {
            'auditoria.registrar' => $this->auditoriaRegistrar($payload),
            'auditoria.detalle.registrar' => $this->auditoriaDetalleRegistrar($payload),
            'prestamo.solicitar' => $this->prestamoSolicitar($payload),
            'prestamo.devolver' => $this->prestamoDevolver($payload),
            'bien.registrar' => $this->bienRegistrar($payload),
            'bien.actualizar' => $this->bienActualizar($payload),
            default => throw new ValidationException("Tipo de operación no soportado: {$tipo}"),
        };
    }

    private function validarRol(string $tipo): void
    {
        $rol = $this->ctx['rol'];
        if (str_starts_with($tipo, 'bien.') && !in_array($rol, self::ROLES_BIEN, true)) {
            throw new SyncConflictException('SIN_PERMISO', 'Tu rol no puede registrar ni actualizar bienes');
        }
        if (in_array($tipo, ['auditoria.registrar', 'auditoria.detalle.registrar'], true)
            && !in_array($rol, self::ROLES_AUDITORIA, true)) {
            throw new SyncConflictException('SIN_PERMISO', 'Tu rol no puede registrar auditorías');
        }
    }

    private function auditoriaRegistrar(array $p): array
    {
        $persona = $this->ctx['persona'];
        if ($persona < 1) {
            throw new SyncConflictException('USUARIO_SIN_PERSONA', 'El usuario no tiene persona asociada');
        }

        $stmt = $this->pdo->prepare("
            INSERT INTO auditorias (cve_auditor, observaciones_generales, fecha_auditoria)
            VALUES (:auditor, :obs, CURRENT_DATE)
            RETURNING cve_auditoria
        ");
        $stmt->execute([':auditor' => $persona, ':obs' => $p['observaciones_generales'] ?? null]);
        $id = (int) $stmt->fetchColumn();

        $detalles = $p['detalles'] ?? [];
        if (!is_array($detalles)) {
            throw new ValidationException('detalles debe ser un arreglo');
        }

        $ins = $this->pdo->prepare("
            INSERT INTO auditoria_detalle
                (cve_auditoria, cve_bien, encontrado, estado_encontrado, observaciones_evidencia)
            VALUES (:aud, :bien, :enc, :estado, :evidencia)
        ");
        foreach ($detalles as $d) {
            $bien = isset($d['cve_bien']) && $d['cve_bien'] !== null ? (int) $d['cve_bien'] : null;
            if ($bien !== null && !$this->bienExiste($bien)) {
                throw new SyncConflictException('BIEN_NO_EXISTE', "El bien {$bien} no existe", ['cve_bien' => $bien]);
            }
            $ins->execute([
                ':aud' => $id,
                ':bien' => $bien,
                ':enc' => isset($d['encontrado']) ? (bool) $d['encontrado'] : false,
                ':estado' => $d['estado_encontrado'] ?? null,
                ':evidencia' => $d['observaciones_evidencia'] ?? null,
            ]);
        }

        return ['cve_resultado' => $id, 'cve_auditoria' => $id, 'detalles' => count($detalles)];
    }

    /**
     * Registra un bien escaneado en una auditoría ya existente.
     * Permite encolar escaneos hechos sin conexión.
     */
    private function auditoriaDetalleRegistrar(array $p): array
    {
        $auditoria = (int) ($p['cve_auditoria'] ?? 0);
        $bien = (int) ($p['cve_bien'] ?? 0);

        if ($auditoria < 1) {
            throw new ValidationException('cve_auditoria es obligatorio');
        }
        if ($bien < 1 || !$this->bienExiste($bien)) {
            throw new SyncConflictException('BIEN_NO_EXISTE', "El bien {$bien} no existe", ['cve_bien' => $bien]);
        }

        $stmt = $this->pdo->prepare("SELECT cve_auditoria FROM auditorias WHERE cve_auditoria = :id");
        $stmt->execute([':id' => $auditoria]);
        if (!$stmt->fetch()) {
            throw new SyncConflictException('AUDITORIA_NO_EXISTE', "La auditoría {$auditoria} no existe");
        }

        $ins = $this->pdo->prepare("
            INSERT INTO auditoria_detalle
                (cve_auditoria, cve_bien, encontrado, estado_encontrado, observaciones_evidencia)
            VALUES (:aud, :bien, :enc, :estado, :evidencia)
            RETURNING cve_auditoria_det
        ");
        $ins->execute([
            ':aud'       => $auditoria,
            ':bien'      => $bien,
            ':enc'       => isset($p['encontrado']) ? (bool) $p['encontrado'] : false,
            ':estado'    => $p['estado_encontrado'] ?? null,
            ':evidencia' => $p['observaciones_evidencia'] ?? null,
        ]);

        $detalle = (int) $ins->fetchColumn();

        return [
            'cve_resultado' => $detalle,
            'cve_auditoria' => $auditoria,
            'cve_auditoria_det' => $detalle,
        ];
    }

    private function prestamoSolicitar(array $p): array
    {
        $cveBien = (int) ($p['cve_bien'] ?? 0);
        $fecha = (string) ($p['fecha_devolucion_pactada'] ?? '');
        if ($cveBien < 1) {
            throw new ValidationException('cve_bien es obligatorio');
        }
        if ($fecha === '' || !$this->fechaValida($fecha)) {
            throw new ValidationException('fecha_devolucion_pactada es obligatoria y debe ser ISO8601');
        }

        $stmt = $this->pdo->prepare("
            SELECT b.cve_bien, b.estado_prestamo, b.activo,
                   EXISTS (
                       SELECT 1 FROM prestamos p
                       WHERE p.cve_bien = b.cve_bien
                         AND p.estado_prestamo IN ('pendiente', 'aprobado', 'por_devolver')
                   ) AS prestamo_activo
            FROM bienes b
            WHERE b.cve_bien = :id
            FOR UPDATE
        ");
        $stmt->execute([':id' => $cveBien]);
        $bien = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$bien) {
            throw new SyncConflictException('BIEN_NO_EXISTE', 'El bien especificado no existe', ['cve_bien' => $cveBien]);
        }
        if (!$bien['activo']) {
            throw new SyncConflictException('BIEN_INACTIVO', 'El bien está dado de baja', $bien);
        }
        if ($bien['estado_prestamo'] !== 'disponible' || $bien['prestamo_activo']) {
            throw new SyncConflictException('BIEN_NO_DISPONIBLE', 'El bien ya tiene un préstamo activo', $bien);
        }

        $ins = $this->pdo->prepare("
            INSERT INTO prestamos
                (cve_bien, cve_persona_solicita, fecha_solicitud, fecha_devolucion_pactada, estado_prestamo, observaciones)
            VALUES (:bien, :persona, CURRENT_TIMESTAMP, :fecha, 'pendiente', :obs)
            RETURNING cve_prestamo
        ");
        $ins->execute([
            ':bien' => $cveBien,
            ':persona' => $this->ctx['persona'],
            ':fecha' => (new DateTimeImmutable($fecha))->format('Y-m-d H:i:s'),
            ':obs' => $p['observaciones'] ?? null,
        ]);
        $id = (int) $ins->fetchColumn();

        return ['cve_resultado' => $id, 'cve_prestamo' => $id, 'estado' => 'pendiente'];
    }

    private function prestamoDevolver(array $p): array
    {
        $id = (int) ($p['cve_prestamo'] ?? $p['id'] ?? 0);
        if ($id < 1) {
            throw new ValidationException('cve_prestamo es obligatorio');
        }

        $stmt = $this->pdo->prepare('SELECT * FROM prestamos WHERE cve_prestamo = :id FOR UPDATE');
        $stmt->execute([':id' => $id]);
        $prestamo = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$prestamo) {
            throw new SyncConflictException('PRESTAMO_NO_EXISTE', 'El préstamo no existe', ['cve_prestamo' => $id]);
        }

        $rol = $this->ctx['rol'];
        $esAdmin = in_array($rol, ['Administrador', 'Director'], true);
        $esSolicitante = (int) $prestamo['cve_persona_solicita'] === (int) $this->ctx['persona'];
        if (!$esAdmin && !$esSolicitante) {
            throw new SyncConflictException('SIN_PERMISO', 'No puedes devolver un préstamo de otra persona', $prestamo);
        }

        $nuevoEstado = $esAdmin ? 'devuelto' : 'por_devolver';
        $permitidos = $esAdmin ? "('aprobado', 'por_devolver')" : "('aprobado')";
        $sqlFecha = $esAdmin ? ', fecha_devolucion_real = CURRENT_TIMESTAMP' : '';
        $upd = $this->pdo->prepare("
            UPDATE prestamos
            SET estado_prestamo = :estado{$sqlFecha}
            WHERE cve_prestamo = :id AND estado_prestamo IN {$permitidos}
            RETURNING cve_prestamo
        ");
        $upd->execute([':estado' => $nuevoEstado, ':id' => $id]);
        if (!$upd->fetch()) {
            throw new SyncConflictException('PRESTAMO_NO_DEVOLUBLE', 'El préstamo no está en un estado devolvible', $prestamo);
        }

        if ($esAdmin) {
            $this->pdo->prepare("UPDATE bienes SET estado_prestamo = 'disponible' WHERE cve_bien = :bien")
                ->execute([':bien' => $prestamo['cve_bien']]);
        }

        return ['cve_resultado' => $id, 'cve_prestamo' => $id, 'estado' => $nuevoEstado];
    }

    private function bienRegistrar(array $p): array
    {
        $esAdmin = $this->ctx['rol'] === 'Administrador';
        $this->validarCamposRegistro($p, $esAdmin);
        if (!$esAdmin) {
            $this->validarAulaProfesor((int) ($p['cve_aula'] ?? 0));
        }

        $codigo = $this->resolverCodigoBarras($p);
        [$cveModelo] = $this->resolverMarcaModelo($p);
        $encargado = $esAdmin ? (int) ($p['cve_encargado'] ?? 0) : $this->ctx['persona'];

        $stmt = $this->pdo->prepare("
            INSERT INTO bienes (
                nombre, codigo_barras, nfc, codigo_qr, no_serie, no_factura, descripcion,
                cve_modelo, cve_articulo, costo_unitario, cve_aula, cve_encargado,
                estado_fisico, estado_prestamo, foto_url, foto_drive_id
            ) VALUES (
                :nombre, :codigo_barras, :nfc, :codigo_qr, :no_serie, :no_factura, :descripcion,
                :cve_modelo, :cve_articulo, :costo, :cve_aula, :cve_encargado,
                :estado_fisico, :estado_prestamo, :foto_url, :foto_drive_id
            ) RETURNING cve_bien
        ");
        $stmt->execute([
            ':nombre' => $p['nombre'],
            ':codigo_barras' => $codigo,
            ':nfc' => $p['nfc'] ?? null,
            ':codigo_qr' => $p['codigo_qr'] ?? null,
            ':no_serie' => $p['no_serie'] ?? null,
            ':no_factura' => $p['no_factura'] ?? null,
            ':descripcion' => $p['descripcion'] ?? null,
            ':cve_modelo' => $cveModelo,
            ':cve_articulo' => !empty($p['cve_articulo']) ? (int) $p['cve_articulo'] : null,
            ':costo' => isset($p['costo_unitario']) ? (float) $p['costo_unitario'] : null,
            ':cve_aula' => !empty($p['cve_aula']) ? (int) $p['cve_aula'] : null,
            ':cve_encargado' => $encargado > 0 ? $encargado : null,
            ':estado_fisico' => $p['estado_fisico'] ?? 'bueno',
            ':estado_prestamo' => $p['estado_prestamo'] ?? 'disponible',
            ':foto_url' => $p['foto_url'] ?? null,
            ':foto_drive_id' => $p['foto_drive_id'] ?? null,
        ]);
        $id = (int) $stmt->fetchColumn();

        $qr = $p['codigo_qr'] ?? null;
        if (empty($qr)) {
            $qr = $this->urlFrontendBien($id);
            $this->pdo->prepare('UPDATE bienes SET codigo_qr = :qr WHERE cve_bien = :id')
                ->execute([':qr' => $qr, ':id' => $id]);
        }

        return ['cve_resultado' => $id, 'cve_bien' => $id, 'codigo_barras' => $codigo, 'codigo_qr' => $qr];
    }

    private function bienActualizar(array $p): array
    {
        $id = (int) ($p['cve_bien'] ?? $p['id'] ?? 0);
        if ($id < 1) {
            throw new ValidationException('cve_bien es obligatorio');
        }

        $stmt = $this->pdo->prepare('SELECT * FROM bienes WHERE cve_bien = :id FOR UPDATE');
        $stmt->execute([':id' => $id]);
        $actual = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$actual) {
            throw new SyncConflictException('BIEN_NO_EXISTE', 'El bien no existe', ['cve_bien' => $id]);
        }

        $esAdmin = $this->ctx['rol'] === 'Administrador';
        if (!$esAdmin) {
            $this->validarPermisoBienProfesor($actual);
            $this->validarAulaProfesor((int) ($p['cve_aula'] ?? $actual['cve_aula']));
        }
        $this->validarVersion($p, $actual);
        $this->validarCamposActualizacion($p, $esAdmin);

        $codigo = $this->resolverCodigoBarras($p) ?? $actual['codigo_barras'];
        [$cveModelo] = $this->resolverMarcaModelo($p);
        $encargado = $esAdmin ? (int) ($p['cve_encargado'] ?? $actual['cve_encargado']) : (int) $actual['cve_encargado'];

        $upd = $this->pdo->prepare("
            UPDATE bienes SET
                nombre = :nombre, codigo_barras = :codigo_barras, nfc = :nfc, codigo_qr = :codigo_qr,
                no_serie = :no_serie, no_factura = :no_factura, descripcion = :descripcion,
                cve_modelo = :cve_modelo, cve_articulo = :cve_articulo, costo_unitario = :costo,
                cve_aula = :cve_aula, cve_encargado = :cve_encargado,
                estado_fisico = :estado_fisico, estado_prestamo = :estado_prestamo
            WHERE cve_bien = :id
        ");
        $upd->execute([
            ':nombre' => $p['nombre'],
            ':codigo_barras' => $codigo,
            ':nfc' => $p['nfc'] ?? null,
            ':codigo_qr' => $p['codigo_qr'] ?? null,
            ':no_serie' => $p['no_serie'],
            ':no_factura' => $p['no_factura'] ?? null,
            ':descripcion' => $p['descripcion'] ?? null,
            ':cve_modelo' => $cveModelo,
            ':cve_articulo' => (int) $p['cve_articulo'],
            ':costo' => (float) $p['costo_unitario'],
            ':cve_aula' => (int) $p['cve_aula'],
            ':cve_encargado' => $encargado > 0 ? $encargado : null,
            ':estado_fisico' => $p['estado_fisico'] ?? $actual['estado_fisico'],
            ':estado_prestamo' => $p['estado_prestamo'] ?? $actual['estado_prestamo'],
            ':id' => $id,
        ]);

        return ['cve_resultado' => $id, 'cve_bien' => $id];
    }

    private function validarCamposRegistro(array $p, bool $esAdmin): void
    {
        if (empty($p['nombre'])) {
            throw new ValidationException('nombre es obligatorio');
        }
        if ($esAdmin) {
            $sinCodigo = empty($p['codigo_barras']) && empty($p['nfc']);
            if ($sinCodigo) {
                foreach (['cve_tipo', 'cve_familia', 'cve_articulo', 'identificador'] as $campo) {
                    if (empty($p[$campo])) {
                        throw new ValidationException("{$campo} es obligatorio para generar el código de barras");
                    }
                }
            }
            return;
        }

        foreach (['cve_aula', 'no_serie', 'cve_articulo'] as $campo) {
            if (empty($p[$campo])) {
                throw new ValidationException("{$campo} es obligatorio");
            }
        }
        if (!isset($p['costo_unitario'])) {
            throw new ValidationException('costo_unitario es obligatorio');
        }
    }

    private function validarCamposActualizacion(array $p, bool $esAdmin): void
    {
        $requeridos = ['nombre', 'cve_aula', 'no_serie', 'cve_articulo', 'costo_unitario'];
        if ($esAdmin) {
            $requeridos[] = 'cve_encargado';
        }
        foreach ($requeridos as $campo) {
            if (!isset($p[$campo]) || $p[$campo] === '') {
                throw new ValidationException("{$campo} es obligatorio");
            }
        }
    }

    private function resolverCodigoBarras(array $p): ?string
    {
        $codigo = $p['codigo_barras'] ?? $p['nfc'] ?? null;
        if (!empty($codigo)) {
            return (string) $codigo;
        }
        if (!empty($p['cve_tipo']) && !empty($p['cve_familia']) && !empty($p['cve_articulo']) && !empty($p['identificador'])) {
            return BarcodeController::generarCodigoBarrasInterno(
                (int) $p['cve_tipo'],
                (int) $p['cve_familia'],
                (int) $p['cve_articulo'],
                (string) $p['identificador']
            );
        }
        return null;
    }

    /**
     * @return array{0:?int,1:?int} [cve_modelo, cve_marca]
     */
    private function resolverMarcaModelo(array $p): array
    {
        $cveMarca = !empty($p['cve_marca']) ? (int) $p['cve_marca'] : null;
        $cveModelo = !empty($p['cve_modelo']) ? (int) $p['cve_modelo'] : null;

        if (!empty($p['nombre_marca'])) {
            $stmt = $this->pdo->prepare('SELECT cve_marca FROM marcas WHERE nombre_marca = :n');
            $stmt->execute([':n' => $p['nombre_marca']]);
            $cveMarca = $stmt->fetchColumn() ?: null;
            if ($cveMarca === null) {
                $ins = $this->pdo->prepare('INSERT INTO marcas (nombre_marca) VALUES (:n) RETURNING cve_marca');
                $ins->execute([':n' => $p['nombre_marca']]);
                $cveMarca = (int) $ins->fetchColumn();
            } else {
                $cveMarca = (int) $cveMarca;
            }
        }

        if (!empty($p['nombre_modelo'])) {
            $stmt = $this->pdo->prepare("
                SELECT cve_modelo FROM modelos
                WHERE nombre_modelo = :n
                  AND (cve_marca = :m OR (:m IS NULL AND cve_marca IS NULL))
            ");
            $stmt->execute([':n' => $p['nombre_modelo'], ':m' => $cveMarca]);
            $cveModelo = $stmt->fetchColumn() ?: null;
            if ($cveModelo === null) {
                $ins = $this->pdo->prepare("
                    INSERT INTO modelos (nombre_modelo, cve_marca, descripcion)
                    VALUES (:n, :m, :d) RETURNING cve_modelo
                ");
                $ins->execute([':n' => $p['nombre_modelo'], ':m' => $cveMarca, ':d' => $p['descripcion_modelo'] ?? null]);
                $cveModelo = (int) $ins->fetchColumn();
            } else {
                $cveModelo = (int) $cveModelo;
            }
        }

        return [$cveModelo, $cveMarca];
    }

    private function validarVersion(array $p, array $actual): void
    {
        $base = $p['updated_at_base'] ?? null;
        if ($base === null || $base === '') {
            return;
        }
        if (!$this->fechaValida((string) $base)) {
            throw new ValidationException('updated_at_base debe ser ISO8601');
        }
        if (new DateTimeImmutable((string) $actual['updated_at']) > new DateTimeImmutable((string) $base)) {
            throw new SyncConflictException('CONFLICTO_VERSION', 'El bien fue modificado en el servidor', $actual);
        }
    }

    private function validarAulaProfesor(int $cveAula): void
    {
        $stmt = $this->pdo->prepare("
            SELECT 1 FROM aula a
            JOIN profesor p ON a.cve_profesor = p.cve_profesor
            WHERE a.cve_aula = :aula AND p.cve_persona = :persona
        ");
        $stmt->execute([':aula' => $cveAula, ':persona' => $this->ctx['persona']]);
        if (!$stmt->fetchColumn()) {
            throw new SyncConflictException('SIN_PERMISO_AULA', 'El aula no pertenece al profesor autenticado', ['cve_aula' => $cveAula]);
        }
    }

    private function validarPermisoBienProfesor(array $bien): void
    {
        $stmt = $this->pdo->prepare("
            SELECT 1 FROM bienes b
            LEFT JOIN aula a ON b.cve_aula = a.cve_aula
            LEFT JOIN profesor p ON a.cve_profesor = p.cve_profesor
            WHERE b.cve_bien = :bien
              AND (p.cve_persona = :persona OR b.cve_encargado = :persona)
        ");
        $stmt->execute([':bien' => $bien['cve_bien'], ':persona' => $this->ctx['persona']]);
        if (!$stmt->fetchColumn()) {
            throw new SyncConflictException('SIN_PERMISO', 'No tienes permisos sobre este bien', $bien);
        }
    }

    private function bienExiste(int $id): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM bienes WHERE cve_bien = :id');
        $stmt->execute([':id' => $id]);
        return (bool) $stmt->fetchColumn();
    }

    private function urlFrontendBien(int $id): string
    {
        $front = (string) ($_ENV['FRONTEND_URL'] ?? 'http://localhost:4200');
        $base = trim(explode(',', $front)[0]);
        return rtrim($base, '/') . '/bien/' . $id;
    }

    private function fechaValida(string $valor): bool
    {
        try {
            new DateTimeImmutable($valor);
            return true;
        } catch (\Exception) {
            return false;
        }
    }

    private function buscarOperacion(string $clientOpId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM sync_operaciones WHERE client_op_id = :id');
        $stmt->execute([':id' => $clientOpId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private function resultadoDuplicado(string $clientOpId, array $row, array &$mapping): array
    {
        $guardado = $row['resultado'] !== null ? json_decode((string) $row['resultado'], true) : null;
        if (is_array($guardado) && isset($guardado['cve_resultado'])) {
            $mapping[$clientOpId] = $guardado['cve_resultado'];
        }
        $mapeoIds = is_array($guardado) && is_array($guardado['mapeo_ids'] ?? null)
            ? $guardado['mapeo_ids']
            : [];
        foreach ($mapeoIds as $tempId => $realId) {
            $mapping[(string) $tempId] = $realId;
        }

        $respuesta = [
            'client_op_id' => $clientOpId,
            'estado' => 'duplicada',
            'estado_original' => $row['estado'],
            'resultado' => $guardado,
        ];
        if ($mapeoIds !== []) {
            $respuesta['mapeo_ids'] = $mapeoIds;
        }
        return $respuesta;
    }

    private function registrarOperacion(
        string $clientOpId,
        string $deviceId,
        string $tipo,
        array $payload,
        string $estado,
        ?array $resultado,
        ?string $error,
        mixed $fechaCliente
    ): void {
        try {
            $stmt = $this->pdo->prepare("
                INSERT INTO sync_operaciones
                    (client_op_id, cve_usuario, device_id, tipo, payload, estado, resultado, error_mensaje, fecha_cliente)
                VALUES
                    (:client_op_id, :usuario, :device, :tipo, CAST(:payload AS jsonb), :estado,
                     CAST(:resultado AS jsonb), :error, CAST(:fecha AS timestamptz))
            ");
            $stmt->execute([
                ':client_op_id' => $clientOpId,
                ':usuario' => $this->ctx['usuario'],
                ':device' => $deviceId !== '' ? $deviceId : null,
                ':tipo' => $tipo,
                ':payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                ':estado' => $estado,
                ':resultado' => $resultado !== null ? json_encode($resultado, JSON_UNESCAPED_UNICODE) : null,
                ':error' => $error,
                ':fecha' => $fechaCliente !== null && $fechaCliente !== '' ? (string) $fechaCliente : null,
            ]);
        } catch (\Throwable $e) {
            Logger::error('SyncService: no se pudo registrar operación', ['client_op_id' => $clientOpId, 'error' => $e->getMessage()]);
        }
    }

    private function mapearResultado(string $clientOpId, mixed $tempId, array $resultado, array &$mapping): array
    {
        if (!isset($resultado['cve_resultado'])) {
            return $resultado;
        }
        $mapping[$clientOpId] = $resultado['cve_resultado'];
        if (is_string($tempId) && $tempId !== '') {
            $mapping[$tempId] = $resultado['cve_resultado'];
            $resultado['mapeo_ids'] = [$tempId => $resultado['cve_resultado']];
        }
        return $resultado;
    }

    private function salidaAplicada(string $clientOpId, array $resultado): array
    {
        $salida = [
            'client_op_id' => $clientOpId,
            'estado' => 'aplicada',
            'cve_resultado' => $resultado['cve_resultado'] ?? null,
        ];
        if (!empty($resultado['mapeo_ids'])) {
            $salida['mapeo_ids'] = $resultado['mapeo_ids'];
        }
        return $salida;
    }

    private function salidaPdoException(string $clientOpId, string $deviceId, string $tipo, array $payload, PDOException $e, mixed $fechaCliente): array
    {
        $sqlState = (string) ($e->getCode() ?: ($e->errorInfo[0] ?? ''));
        $esConflicto = in_array($sqlState, ['23505', '23503', '23502'], true) || str_starts_with($sqlState, '22');
        $codigo = match ($sqlState) {
            '23505' => 'CODIGO_DUPLICADO',
            '23503' => 'REFERENCIA_INVALIDA',
            '23502' => 'CAMPO_REQUERIDO',
            default => $esConflicto ? 'VALIDACION' : 'ERROR_INTERNO',
        };
        $estado = $esConflicto ? 'conflicto' : 'error';
        $mensaje = $esConflicto ? 'La operación choca con datos existentes en el servidor' : $e->getMessage();
        $this->registrarOperacion($clientOpId, $deviceId, $tipo, $payload, $estado, ['codigo' => $codigo], $e->getMessage(), $fechaCliente);
        return [
            'client_op_id' => $clientOpId,
            'estado' => $estado,
            'codigo' => $codigo,
            'mensaje' => $mensaje,
        ];
    }

    private function rollback(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    private function resolverRefs(mixed $valor, array $mapping): mixed
    {
        if (!is_array($valor)) {
            return $valor;
        }
        if (array_key_exists('$ref', $valor)) {
            $ref = (string) $valor['$ref'];
            if (!array_key_exists($ref, $mapping)) {
                throw new SyncConflictException('REFERENCIA_NO_RESUELTA', "No se pudo resolver la referencia {$ref}");
            }
            return $mapping[$ref];
        }
        if (array_key_exists('$temp', $valor)) {
            $ref = (string) $valor['$temp'];
            if (!array_key_exists($ref, $mapping)) {
                throw new SyncConflictException('REFERENCIA_NO_RESUELTA', "No se pudo resolver el temp_id {$ref}");
            }
            return $mapping[$ref];
        }
        $resuelto = [];
        foreach ($valor as $k => $v) {
            $resuelto[$k] = $this->resolverRefs($v, $mapping);
        }
        return $resuelto;
    }

    private function fetchEntidad(string $entidad, ?string $since, ?string $curTs, ?int $curPk, int $limit): array
    {
        [$tabla, $pk, $ts] = self::ENTIDADES[$entidad];
        $sql = "SELECT *, {$ts} AS __ts, {$pk} AS __pk FROM {$tabla}
                WHERE {$ts} > COALESCE(CAST(:since AS timestamptz), '-infinity')";
        $params = [':since' => $since];

        if ($curTs !== null && $curPk !== null) {
            $sql .= " AND ({$ts}, {$pk}) > (CAST(:cur_ts AS timestamptz), :cur_pk)";
            $params[':cur_ts'] = $curTs;
            $params[':cur_pk'] = $curPk;
        }

        [$filtro, $fparams] = $this->filtroRol($entidad);
        $sql .= $filtro;
        $params = array_merge($params, $fparams);
        $sql .= " ORDER BY {$ts} ASC, {$pk} ASC LIMIT :lim";

        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $tipo = is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR;
            $stmt->bindValue($k, $v, $tipo);
        }
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @return array{0:string,1:array<string,int>}
     */
    private function filtroRol(string $entidad): array
    {
        $rol = $this->ctx['rol'];
        $p = $this->ctx['persona'];
        if ($rol === 'Administrador' || $rol === 'Director' || $entidad === 'tombstones') {
            return ['', []];
        }

        if ($rol === 'Estudiante') {
            return match ($entidad) {
                'bienes' => [' AND activo = true', []],
                'prestamos' => [' AND cve_persona_solicita = :rp1', [':rp1' => $p]],
                'personas' => [' AND cve_persona = :rp1', [':rp1' => $p]],
                'auditorias', 'auditoria_detalle' => [' AND false', []],
                default => ['', []],
            };
        }

        $bienesProfesor = "(SELECT b.cve_bien FROM bienes b
            LEFT JOIN aula a ON b.cve_aula = a.cve_aula
            LEFT JOIN profesor p ON a.cve_profesor = p.cve_profesor
            WHERE p.cve_persona = :rp2 OR b.cve_encargado = :rp3)";
        $aulasProfesor = "(SELECT a.cve_aula FROM aula a
            JOIN profesor p ON a.cve_profesor = p.cve_profesor
            WHERE p.cve_persona = :rp1)";

        return match ($entidad) {
            'aulas' => [" AND cve_profesor IN (SELECT cve_profesor FROM profesor WHERE cve_persona = :rp1)", [':rp1' => $p]],
            'bienes' => [" AND (cve_aula IN {$aulasProfesor} OR cve_encargado = :rp2)", [':rp1' => $p, ':rp2' => $p]],
            'prestamos' => [" AND (cve_persona_solicita = :rp1 OR cve_bien IN {$bienesProfesor})", [':rp1' => $p, ':rp2' => $p, ':rp3' => $p]],
            'personas' => [" AND (cve_persona = :rp1 OR cve_persona IN (SELECT cve_encargado FROM bienes WHERE cve_bien IN {$bienesProfesor} AND cve_encargado IS NOT NULL))", [':rp1' => $p, ':rp2' => $p, ':rp3' => $p]],
            'auditorias' => [' AND cve_auditor = :rp1', [':rp1' => $p]],
            'auditoria_detalle' => [" AND cve_bien IN {$bienesProfesor}", [':rp2' => $p, ':rp3' => $p]],
            default => ['', []],
        };
    }

    private function limpiarFilas(array $rows): array
    {
        foreach ($rows as &$row) {
            unset($row['__ts'], $row['__pk']);
        }
        return $rows;
    }

    private function resolverEntidades(mixed $param): array
    {
        if ($param === null || $param === '') {
            return array_keys(self::ENTIDADES);
        }
        $pedidas = is_array($param) ? $param : explode(',', (string) $param);
        $resultado = [];
        foreach ($pedidas as $nombre) {
            $nombre = trim((string) $nombre);
            if ($nombre === 'catalogos') {
                foreach (self::CATALOGOS as $cat) {
                    $resultado[$cat] = true;
                }
                continue;
            }
            if (!isset(self::ENTIDADES[$nombre])) {
                throw new ValidationException("Entidad no soportada: {$nombre}");
            }
            $resultado[$nombre] = true;
        }
        $resultado['tombstones'] = true;
        return array_keys($resultado);
    }

    private function normalizarSince(mixed $since): ?string
    {
        if ($since === null || $since === '') {
            return null;
        }
        if (!$this->fechaValida((string) $since)) {
            throw new ValidationException('since debe ser una fecha ISO8601');
        }
        return (new DateTimeImmutable((string) $since))->format('Y-m-d H:i:sP');
    }

    private function decodeCursor(mixed $cursor): ?array
    {
        if ($cursor === null || $cursor === '') {
            return null;
        }
        $json = base64_decode(strtr((string) $cursor, '-_', '+/'), true);
        $data = $json !== false ? json_decode($json, true) : null;
        if (!is_array($data) || !isset($data['e'])) {
            throw new ValidationException('cursor inválido');
        }
        return $data;
    }

    private function encodeCursor(array $cursor): string
    {
        return rtrim(strtr(base64_encode(json_encode($cursor)), '+/', '-_'), '=');
    }

    private function serverTime(): string
    {
        return (string) $this->pdo->query("SELECT to_char(now() AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"')")->fetchColumn();
    }
}
