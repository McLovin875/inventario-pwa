/**
 * Adaptador de contrato: backend real (/api/v1, `{success,data,meta}`) ->
 * contrato que esperan las paginas (estilo Laravel: `{data,links,meta}`,
 * `{token,usuario}`).
 *
 * Solo traduce la peticion y la respuesta; el fetch y los errores siguen en
 * `api.ts`. Si algun dia el backend expone ya el contrato Laravel, este archivo
 * se borra sin tocar las paginas.
 */

type Metodo = 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE';

interface Opciones {
  method?: Metodo;
  body?: unknown;
  formData?: FormData;
  signal?: AbortSignal;
}

export interface PeticionCompat {
  ruta: string;
  opciones: Opciones;
  /** Convierte el JSON del backend al contrato del frontend. */
  transformar?: (json: unknown) => unknown;
}

type Fila = Record<string, unknown>;

const esObjeto = (valor: unknown): valor is Fila =>
  typeof valor === 'object' && valor !== null;

const numero = (valor: unknown): number => Number(valor ?? 0);

const texto = (valor: unknown): string => (valor === null || valor === undefined ? '' : String(valor));

const opcional = <T>(valor: T | null | undefined): T | null =>
  valor === null || valor === undefined || valor === '' ? null : valor;

function persona(nombre: unknown, cve?: unknown) {
  const limpio = texto(nombre).trim();
  return limpio ? { cve_persona: numero(cve), nombre: limpio } : null;
}

/** `GET /bienes` (BienResumenResource). */
function bienResumen(fila: Fila) {
  return {
    cve_bien: numero(fila.cve_bien),
    identificador: opcional(fila.no_serie),
    nombre: texto(fila.nombre),
    encargado: persona(fila.nombre_encargado, fila.cve_encargado),
    estado_fisico: texto(fila.estado_fisico) || 'bueno',
    tiene_foto: Boolean(fila.foto_url || fila.foto_drive_id),
  };
}

/** `GET /bienes/{id}` y `/bienes/por-codigo/{codigo}` (BienResource). */
function bien(fila: Fila | null | undefined) {
  if (!fila) return null;

  const familia = fila.cve_familia
    ? {
        cve_familia: numero(fila.cve_familia),
        clave: '',
        nombre: texto(fila.nombre_familia),
        tipo_bien: fila.cve_tipo
          ? { cve_tipo: numero(fila.cve_tipo), clave: '', nombre: texto(fila.nombre_tipo) }
          : undefined,
      }
    : undefined;

  return {
    cve_bien: numero(fila.cve_bien),
    nombre: texto(fila.nombre),
    codigo_barras: opcional(fila.codigo_barras),
    codigo_qr: opcional(fila.codigo_qr),
    identificador: opcional(fila.no_serie),
    no_factura: opcional(fila.no_factura),
    descripcion: opcional(fila.descripcion),
    tiene_foto: Boolean(fila.foto_url || fila.foto_drive_id),
    foto_url: opcional(fila.foto_url),
    foto_drive_id: opcional(fila.foto_drive_id),
    costo_unitario: opcional(fila.costo_unitario),
    estado_fisico: texto(fila.estado_fisico) || 'bueno',
    estado_prestamo: texto(fila.estado_prestamo) || 'disponible',
    activo: Boolean(fila.activo),
    ubicacion_correcta:
      fila.ubicacion_correcta === undefined ? undefined : Boolean(fila.ubicacion_correcta),
    fecha_registro: opcional(fila.fecha_registro),
    articulo: fila.cve_articulo
      ? {
          cve_articulo: numero(fila.cve_articulo),
          clave: '',
          nombre: texto(fila.articulo_nombre),
          familia,
        }
      : null,
    modelo: fila.cve_modelo
      ? {
          cve_modelo: numero(fila.cve_modelo),
          nombre_modelo: texto(fila.nombre_modelo),
          marca: opcional(fila.nombre_marca),
        }
      : null,
    aula: fila.cve_aula ? { cve_aula: numero(fila.cve_aula), nombre: texto(fila.nombre_aula) } : null,
    encargado: persona(fila.nombre_encargado, fila.cve_encargado),
  };
}

/** Envuelve filas en la forma paginada de Laravel. */
function paginar(
  json: unknown,
  mapear: (fila: Fila) => unknown,
  paginaPedida: number,
  porPagina: number,
) {
  const cuerpo = esObjeto(json) ? json : {};
  const filas = Array.isArray(cuerpo.data) ? (cuerpo.data as Fila[]) : [];
  const meta = esObjeto(cuerpo.meta) ? cuerpo.meta : {};
  const paginacion = esObjeto(meta.pagination) ? meta.pagination : {};

  const total = Number(paginacion.total ?? filas.length);
  const pagina = Number(paginacion.page ?? paginaPedida);
  const ultima = Number(paginacion.total_pages ?? Math.max(1, Math.ceil(total / porPagina)));

  return {
    data: filas.map(mapear),
    links: { first: null, last: null, prev: null, next: null },
    meta: {
      current_page: pagina,
      from: total ? (pagina - 1) * porPagina + 1 : null,
      last_page: ultima,
      per_page: porPagina,
      to: Math.min(pagina * porPagina, total) || null,
      total,
      path: '',
    },
  };
}

/** Envuelve una lista sin paginacion del backend en la forma paginada. */
function paginaUnica(json: unknown, mapear: (fila: Fila) => unknown) {
  const cuerpo = esObjeto(json) ? json : {};
  const filas = Array.isArray(cuerpo.data) ? (cuerpo.data as Fila[]) : [];

  return {
    data: filas.map(mapear),
    links: { first: null, last: null, prev: null, next: null },
    meta: {
      current_page: 1,
      from: filas.length ? 1 : null,
      last_page: 1,
      per_page: filas.length || 1,
      to: filas.length || null,
      total: filas.length,
      path: '',
    },
  };
}

function auditoria(fila: Fila) {
  const detalles = Array.isArray(fila.detalles) ? (fila.detalles as Fila[]).map(detalleAuditoria) : undefined;
  const total = fila.total_detalles ?? (detalles ? detalles.length : undefined);

  return {
    cve_auditoria: numero(fila.cve_auditoria),
    fecha_auditoria: texto(fila.fecha_auditoria),
    observaciones_generales: opcional(fila.observaciones_generales),
    auditor: persona(fila.auditor_nombre, fila.cve_auditor),
    total_detalles: total === undefined ? undefined : numero(total),
    detalles,
  };
}

function detalleAuditoria(fila: Fila) {
  const estadoEncontrado = opcional(fila.estado_encontrado);
  const estadoActual = texto(fila.estado_fisico) || 'bueno';

  return {
    cve_auditoria_det: numero(fila.cve_auditoria_det),
    encontrado: Boolean(fila.encontrado),
    estado_encontrado: estadoEncontrado,
    observaciones_evidencia: opcional(fila.observaciones_evidencia),
    bien: {
      cve_bien: numero(fila.cve_bien),
      identificador: opcional(fila.no_serie),
      nombre: texto(fila.nombre),
      estado_fisico: estadoActual,
      activo: Boolean(fila.activo),
    },
    coincide_estado: estadoEncontrado === null || estadoEncontrado === estadoActual,
  };
}

function prestamoResumen(fila: Fila) {
  const encargado = persona(
    [texto(fila.encargado_nombre), texto(fila.encargado_apellido)].join(' '),
  );

  return {
    cve_prestamo: numero(fila.cve_prestamo),
    estado_prestamo: texto(fila.estado_prestamo) || texto(fila.estado) || 'pendiente',
    fecha_solicitud: opcional(fila.fecha_solicitud),
    fecha_devolucion_real: opcional(fila.fecha_devolucion_real),
    bien: fila.cve_bien
      ? {
          cve_bien: numero(fila.cve_bien),
          identificador: opcional(fila.no_serie),
          nombre: texto(fila.nombre_bien),
          encargado,
        }
      : null,
    solicitante: persona(fila.solicitante, fila.cve_persona_solicita),
  };
}

function prestamo(fila: Fila | null | undefined) {
  if (!fila) return null;
  const resumen = prestamoResumen(fila);

  return {
    ...resumen,
    fecha_devolucion_pactada: opcional(fila.fecha_devolucion_pactada),
    observaciones: opcional(fila.observaciones),
    bien: fila.cve_bien
      ? { ...resumen.bien, estado_fisico: texto(fila.estado_fisico) || 'bueno' }
      : null,
  };
}

/** Traduce una llamada del frontend a la ruta y forma reales del backend. */
export function traducirPeticion(ruta: string, opciones: Opciones): PeticionCompat {
  const [camino, consulta = ''] = ruta.split('?');
  const parametros = new URLSearchParams(consulta);
  const metodo = opciones.method ?? 'GET';
  const porPagina = Math.min(100, Math.max(1, Number(parametros.get('per_page') ?? 20)));
  const pagina = Math.max(1, Number(parametros.get('page') ?? 1));

  if (camino === '/login' && metodo === 'POST') {
    const cuerpo = esObjeto(opciones.body) ? opciones.body : {};
    return {
      ruta: '/login',
      opciones: { ...opciones, body: { usuario: cuerpo.usuario, password: cuerpo.contrasena } },
      transformar: (json) => {
        const cuerpo = esObjeto(json) ? json : {};
        const datos = esObjeto(cuerpo.data) ? cuerpo.data : {};
        const usuario = esObjeto(datos.user) ? datos.user : {};
        return {
          token: datos.access_token,
          usuario: {
            cve_usuario: numero(usuario.cve_usuario),
            nombre: texto(usuario.nombre),
            rol: opcional(usuario.rol),
          },
        };
      },
    };
  }

  if (camino === '/bienes' && metodo === 'POST') {
    return { ruta: '/administrador/inventario', opciones };
  }

  if (camino === '/bienes' && metodo === 'GET') {
    return {
      ruta: `/administrador/inventario?limit=${porPagina}&page=${pagina}`,
      opciones,
      transformar: (json) => paginar(json, bienResumen, pagina, porPagina),
    };
  }

  const porCodigo = camino.match(/^\/bienes\/por-codigo\/(.+)$/);
  if (porCodigo) {
    return {
      ruta: `/barcodes/buscar/${encodeURIComponent(decodeURIComponent(porCodigo[1]))}${consulta ? `?${consulta}` : ''}`,
      opciones,
      transformar: (json) => ({ data: bien(esObjeto(json) ? (json.data as Fila) : null) }),
    };
  }

  const incidenciasBien = camino.match(/^\/bienes\/(\d+)\/incidencias$/);
  if (incidenciasBien) {
    return { ruta: `/bienes/${incidenciasBien[1]}/incidencias`, opciones };
  }

  const bajaBien = camino.match(/^\/bienes\/(\d+)\/(baja|restaurar)$/);
  if (bajaBien) {
    return {
      ruta: `/papelera/${bajaBien[2] === 'baja' ? 'desactivar' : 'restaurar'}/${bajaBien[1]}`,
      opciones: { ...opciones, method: 'PUT' },
    };
  }

  const bienPorId = camino.match(/^\/bienes\/(\d+)$/);
  if (bienPorId && metodo === 'PUT') {
    return { ruta: `/administrador/inventario/${bienPorId[1]}`, opciones };
  }
  if (bienPorId) {
    return {
      ruta: `/administrador/inventario/detalle/${bienPorId[1]}`,
      opciones,
      transformar: (json) => ({ data: bien(esObjeto(json) ? (json.data as Fila) : null) }),
    };
  }

  if (camino === '/auditorias' && metodo === 'GET') {
    return {
      ruta: '/administrador/auditorias',
      opciones,
      transformar: (json) => paginar(json, auditoria, 1, porPagina),
    };
  }

  if (camino === '/auditorias' && metodo === 'POST') {
    return {
      ruta: '/auditorias/registrar',
      opciones,
      transformar: (json) => {
        const datos = esObjeto(json) && esObjeto(json.data) ? json.data : {};
        return { data: auditoria(datos) };
      },
    };
  }

  const auditoriaDetalle = camino.match(/^\/auditorias\/(\d+)\/detalles$/);
  if (auditoriaDetalle) {
    return { ruta: `/auditorias/${auditoriaDetalle[1]}/detalles`, opciones };
  }

  const auditoriaPorId = camino.match(/^\/auditorias\/(\d+)$/);
  if (auditoriaPorId) {
    return {
      ruta: `/auditorias/${auditoriaPorId[1]}`,
      opciones,
      transformar: (json) => ({ data: auditoria(esObjeto(json) ? (json.data as Fila) : {}) }),
    };
  }

  if (camino === '/prestamos' && metodo === 'GET') {
    const vista = parametros.get('vista');
    const filtroVista = vista ? `&vista=${encodeURIComponent(vista)}` : '';
    return {
      ruta: `/prestamos?limit=${porPagina}&page=${pagina}${filtroVista}`,
      opciones,
      transformar: (json) => paginar(json, prestamoResumen, pagina, porPagina),
    };
  }

  if (camino === '/prestamos' && metodo === 'POST') {
    return {
      ruta: '/prestamos/solicitar',
      opciones,
      transformar: (json) => {
        const datos = esObjeto(json) && esObjeto(json.data) ? json.data : {};
        return { data: { cve_prestamo: numero(datos.cve_prestamo) } };
      },
    };
  }

  const aprobarRuta = camino.match(/^\/prestamos\/aprobar\/(\d+)$/);
  if (aprobarRuta) {
    return {
      ruta: `/prestamos/aceptar/${aprobarRuta[1]}`,
      opciones: { ...opciones, method: 'PUT' },
    };
  }

  const devolver = camino.match(/^\/prestamos\/(\d+)\/devolver$/);
  if (devolver) {
    return {
      ruta: `/prestamos/devolver/${devolver[1]}`,
      opciones: { ...opciones, method: 'PUT' },
      transformar: () => ({ data: null }),
    };
  }

  const prestamoPorId = camino.match(/^\/prestamos\/(\d+)$/);
  if (prestamoPorId) {
    return {
      ruta: `/prestamos/detalle/${prestamoPorId[1]}`,
      opciones,
      transformar: (json) => ({ data: prestamo(esObjeto(json) ? (json.data as Fila) : null) }),
    };
  }

  // El Profesor solo puede ver los bienes de sus aulas; sus endpoints ya
  // aplican ese filtro, a diferencia de los de administrador.
  if (camino === '/profesor/inventario' && metodo === 'GET') {
    return {
      ruta: '/profesor/inventario',
      opciones,
      transformar: (json) => paginaUnica(json, bienResumen),
    };
  }

  const bienProfesor = camino.match(/^\/profesor\/bien\/(\d+)$/);
  if (bienProfesor) {
    return {
      ruta: `/profesor/bien/${bienProfesor[1]}`,
      opciones,
      transformar: (json) => ({ data: bien(esObjeto(json) ? (json.data as Fila) : null) }),
    };
  }

  return { ruta, opciones };
}
