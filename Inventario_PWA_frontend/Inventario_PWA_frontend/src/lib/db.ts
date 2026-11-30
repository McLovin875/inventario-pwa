import Dexie, { type Table } from 'dexie';

/** Respuesta ya convertida al contrato del frontend, lista para servir sin red. */
export interface EntradaCache {
  clave: string;
  valor: unknown;
  guardadoEn: number;
}

/** Operación pendiente de enviar al backend al volver la conexión. */
export interface OperacionPendiente {
  id?: number;
  client_op_id: string;
  tipo: string;
  payload: Record<string, unknown>;
  fecha_cliente: string;
  ruta: string;
  intentos: number;
  ultimo_error?: string;
  estado?: 'pendiente' | 'conflicto';
  creadoEn: number;
}

class OfflineDB extends Dexie {
  cache!: Table<EntradaCache, string>;
  cola!: Table<OperacionPendiente, number>;
  meta!: Table<{ clave: string; valor: string }, string>;

  constructor() {
    super('inventario-offline');
    this.version(1).stores({
      cache: 'clave',
      cola: '++id, client_op_id, creadoEn',
      meta: 'clave',
    });
  }
}

export const db = new OfflineDB();

/** Identificador estable del dispositivo; se envía al backend en cada push. */
export function deviceId(): string {
  const clave = 'inventario.device_id';
  let valor = localStorage.getItem(clave);
  if (!valor) {
    valor = crypto.randomUUID();
    localStorage.setItem(clave, valor);
  }
  return valor;
}

/** Llave de idempotencia: el backend la usa para no aplicar dos veces una operación. */
export function nuevoOpId(): string {
  return `${deviceId().slice(0, 8)}-${Date.now().toString(36)}-${crypto.randomUUID().slice(0, 8)}`;
}
