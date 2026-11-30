<?php

declare(strict_types=1);

namespace App\Lib;

/**
 * Conflicto de negocio durante una operación de sincronización.
 * No es reintentable: el cliente debe resolverlo o descartar la operación.
 */
class SyncConflictException extends \RuntimeException
{
    private string $codigoConflicto;
    private ?array $estadoServidor;

    public function __construct(string $codigo, string $mensaje, ?array $estadoServidor = null)
    {
        parent::__construct($mensaje, 409);
        $this->codigoConflicto = $codigo;
        $this->estadoServidor = $estadoServidor;
    }

    public function getCodigoConflicto(): string
    {
        return $this->codigoConflicto;
    }

    public function getEstadoServidor(): ?array
    {
        return $this->estadoServidor;
    }
}
