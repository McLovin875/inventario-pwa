/**
 * Traducción pura de una mutación de la UI a una operación del motor de sync.
 * Sin dependencias de navegador para poder verificarla con Node.
 */
export interface OperacionTraducida {
  tipo: string;
  payload: Record<string, unknown>;
}

export function operacionDeRuta(
  ruta: string,
  metodo: string,
  cuerpo: unknown,
): OperacionTraducida | null {
  const camino = ruta.split('?')[0];
  const datos = cuerpo && typeof cuerpo === 'object' ? (cuerpo as Record<string, unknown>) : {};

  if (camino === '/prestamos' && metodo === 'POST') {
    return { tipo: 'prestamo.solicitar', payload: datos };
  }

  const devolucion = camino.match(/^\/prestamos\/(\d+)\/devolver$/);
  if (devolucion && metodo === 'POST') {
    return { tipo: 'prestamo.devolver', payload: { cve_prestamo: Number(devolucion[1]) } };
  }

  if (camino === '/auditorias' && metodo === 'POST') {
    return {
      tipo: 'auditoria.registrar',
      payload: { observaciones_generales: datos.observaciones_generales ?? null, detalles: [] },
    };
  }

  const detalle = camino.match(/^\/auditorias\/(\d+)\/detalles$/);
  if (detalle && metodo === 'POST') {
    return {
      tipo: 'auditoria.detalle.registrar',
      payload: { cve_auditoria: Number(detalle[1]), ...datos },
    };
  }

  return null;
}
