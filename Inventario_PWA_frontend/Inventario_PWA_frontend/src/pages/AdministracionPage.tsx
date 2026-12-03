import { useState, type FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api, mensajeDeError } from '@/lib/api';
import { puede } from '@/lib/capacidades';
import { useAuthStore } from '@/stores/auth';
import { Cargando, EstadoVacio, MensajeError } from '@/components/Estados';
import { PersonalAdmin } from '@/components/PersonalAdmin';
import { RespaldosAdmin } from '@/components/RespaldosAdmin';

type Pestana = 'estado' | 'usuarios' | 'catalogos' | 'personal' | 'respaldos';

interface Usuario {
  cve_usuario: number;
  usuario: string;
  nombre: string | null;
  email: string | null;
  activo: boolean;
  cve_rol: number;
  rol: string | null;
  persona_nombre: string | null;
}

interface Rol {
  cve_rol: number;
  nombre: string;
  descripcion: string | null;
}

interface Catalogos {
  [clave: string]: Array<Record<string, unknown>>;
}

interface EstadoSistema {
  server_time: string;
  entorno: string;
  totales: Record<string, number>;
}

const ENTIDADES = [
  { valor: 'edificio', etiqueta: 'Edificio', campos: ['nombre', 'abreviatura'] },
  { valor: 'aula', etiqueta: 'Aula', campos: ['nombre', 'capacidad', 'cve_edificio', 'cve_tipo_aula'] },
  { valor: 'tipo_aula', etiqueta: 'Tipo de aula', campos: ['nombre'] },
  { valor: 'carrera', etiqueta: 'Carrera', campos: ['clave', 'nombre'] },
  { valor: 'puesto', etiqueta: 'Puesto', campos: ['clave', 'nombre', 'descripcion'] },
  { valor: 'clasificacion', etiqueta: 'Clasificación', campos: ['clave', 'nombre', 'descripcion'] },
  { valor: 'tipos_bien', etiqueta: 'Tipo de bien', campos: ['clave', 'nombre'] },
  { valor: 'familias_articulos', etiqueta: 'Familia', campos: ['clave', 'nombre', 'cve_tipo'] },
  { valor: 'articulos', etiqueta: 'Artículo', campos: ['clave', 'nombre', 'cve_familia'] },
  { valor: 'marcas', etiqueta: 'Marca', campos: ['nombre_marca'] },
  { valor: 'modelos', etiqueta: 'Modelo', campos: ['nombre_modelo', 'cve_marca', 'descripcion'] },
];

function Campo({
  etiqueta,
  valor,
  alCambiar,
  tipo = 'text',
}: {
  etiqueta: string;
  valor: string;
  alCambiar: (valor: string) => void;
  tipo?: string;
}) {
  return (
    <label className="block text-xs font-medium text-slate-600">
      {etiqueta}
      <input
        type={tipo}
        value={valor}
        onChange={(evento) => alCambiar(evento.target.value)}
        className="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
      />
    </label>
  );
}

export function AdministracionPage() {
  const rol = useAuthStore((estado) => estado.sesion?.rol);
  const puedeAdministrar = puede(rol, 'administrar');
  const queryClient = useQueryClient();
  const [pestana, setPestana] = useState<Pestana>('estado');
  const [error, setError] = useState<string | null>(null);
  const [mensaje, setMensaje] = useState<string | null>(null);

  const [nuevo, setNuevo] = useState({
    usuario: '',
    contrasena: '',
    nombre: '',
    email: '',
    cve_rol: '4',
    cve_persona: '',
  });
  const [catalogo, setCatalogo] = useState({ entidad: 'marcas', campos: {} as Record<string, string> });

  const estado = useQuery({
    queryKey: ['sistema', 'estado'],
    queryFn: () => api<{ data: EstadoSistema }>('/sistema/estado'),
    enabled: pestana === 'estado',
  });
  const usuarios = useQuery({
    queryKey: ['usuarios'],
    queryFn: () => api<{ data: Usuario[] }>('/administracion/usuarios'),
    enabled: pestana === 'usuarios' && puedeAdministrar,
  });
  const roles = useQuery({
    queryKey: ['roles'],
    queryFn: () => api<{ data: Rol[] }>('/administracion/roles'),
    enabled: pestana === 'usuarios' && puedeAdministrar,
  });
  const catalogos = useQuery({
    queryKey: ['catalogos'],
    queryFn: () => api<{ data: Catalogos }>('/administracion/catalogos'),
    enabled: pestana === 'catalogos' && puedeAdministrar,
  });

  const crearUsuario = useMutation({
    mutationFn: () =>
      api('/administracion/usuarios', {
        method: 'POST',
        body: {
          usuario: nuevo.usuario,
          contrasena: nuevo.contrasena,
          nombre: nuevo.nombre || null,
          email: nuevo.email || null,
          cve_rol: Number(nuevo.cve_rol),
          cve_persona: nuevo.cve_persona ? Number(nuevo.cve_persona) : null,
        },
      }),
    onSuccess: async () => {
      setMensaje('Usuario creado');
      setNuevo({ usuario: '', contrasena: '', nombre: '', email: '', cve_rol: '4', cve_persona: '' });
      await queryClient.invalidateQueries({ queryKey: ['usuarios'] });
    },
    onError: (fallo) => setError(mensajeDeError(fallo)),
  });

  const actualizarUsuario = useMutation({
    mutationFn: ({ id, cambios }: { id: number; cambios: Record<string, unknown> }) =>
      api(`/administracion/usuarios/${id}`, { method: 'PUT', body: cambios }),
    onSuccess: async () => {
      setMensaje('Usuario actualizado');
      await queryClient.invalidateQueries({ queryKey: ['usuarios'] });
    },
    onError: (fallo) => setError(mensajeDeError(fallo)),
  });

  const crearCatalogo = useMutation({
    mutationFn: () =>
      api('/administracion/catalogos', {
        method: 'POST',
        body: { entidad: catalogo.entidad, ...catalogo.campos },
      }),
    onSuccess: async () => {
      setMensaje('Registro creado');
      setCatalogo((valor) => ({ ...valor, campos: {} }));
      await queryClient.invalidateQueries({ queryKey: ['catalogos'] });
    },
    onError: (fallo) => setError(mensajeDeError(fallo)),
  });

  function enviarUsuario(evento: FormEvent) {
    evento.preventDefault();
    setError(null);
    setMensaje(null);
    crearUsuario.mutate();
  }

  function enviarCatalogo(evento: FormEvent) {
    evento.preventDefault();
    setError(null);
    setMensaje(null);
    crearCatalogo.mutate();
  }

  const pestanas: Array<{ id: Pestana; etiqueta: string }> = [{ id: 'estado', etiqueta: 'Estado del sistema' }];
  if (puedeAdministrar) {
    pestanas.push({ id: 'usuarios', etiqueta: 'Usuarios y roles' });
    pestanas.push({ id: 'catalogos', etiqueta: 'Catálogos' });
    pestanas.push({ id: 'personal', etiqueta: 'Personal y responsables' });
    pestanas.push({ id: 'respaldos', etiqueta: 'Respaldos' });
  }

  return (
    <div className="space-y-4">
      <div>
        <h1 className="text-lg font-semibold text-slate-900">Administración</h1>
        <p className="text-xs text-slate-500">Usuarios, catálogos y estado general del sistema.</p>
      </div>

      <div role="tablist" aria-label="Administración" className="flex gap-1 overflow-x-auto rounded-xl bg-slate-100 p-1">
        {pestanas.map((opcion) => (
          <button
            key={opcion.id}
            type="button"
            role="tab"
            aria-selected={pestana === opcion.id}
            onClick={() => {
              setPestana(opcion.id);
              setError(null);
              setMensaje(null);
            }}
            className={[
              'whitespace-nowrap rounded-lg px-3 py-1.5 text-sm font-medium transition-colors',
              pestana === opcion.id ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600 hover:text-slate-900',
            ].join(' ')}
          >
            {opcion.etiqueta}
          </button>
        ))}
      </div>

      {error && <MensajeError mensaje={error} />}
      {mensaje && <p className="rounded-lg bg-emerald-50 px-3 py-2 text-xs text-emerald-800">{mensaje}</p>}

      {pestana === 'estado' && (
        <>
          {estado.isPending && <Cargando texto="Consultando el estado..." />}
          {estado.isError && <MensajeError mensaje={mensajeDeError(estado.error)} />}
          {estado.data && (
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
              {Object.entries(estado.data.data.totales).map(([clave, valor]) => (
                <div key={clave} className="rounded-2xl border border-slate-200 bg-white p-4">
                  <p className="text-xs font-medium uppercase tracking-wide text-slate-500">
                    {clave.replaceAll('_', ' ')}
                  </p>
                  <p className="mt-1 text-2xl font-semibold text-slate-900">{valor}</p>
                </div>
              ))}
              <div className="rounded-2xl border border-slate-200 bg-white p-4">
                <p className="text-xs font-medium uppercase tracking-wide text-slate-500">Actualizado</p>
                <p className="mt-1 text-sm text-slate-700">{estado.data.data.server_time}</p>
                <p className="mt-1 text-xs text-slate-400">
                  Los respaldos se administran desde la pestaña Respaldos.
                </p>
              </div>
            </div>
          )}
        </>
      )}

      {pestana === 'usuarios' && puedeAdministrar && (
        <div className="space-y-4">
          <form onSubmit={enviarUsuario} className="space-y-3 rounded-2xl border border-slate-200 bg-white p-4">
            <h2 className="text-sm font-semibold text-slate-900">Nuevo usuario</h2>
            <div className="grid gap-3 sm:grid-cols-2">
              <Campo etiqueta="Usuario" valor={nuevo.usuario} alCambiar={(v) => setNuevo({ ...nuevo, usuario: v })} />
              <Campo etiqueta="Contraseña" tipo="password" valor={nuevo.contrasena} alCambiar={(v) => setNuevo({ ...nuevo, contrasena: v })} />
              <Campo etiqueta="Nombre" valor={nuevo.nombre} alCambiar={(v) => setNuevo({ ...nuevo, nombre: v })} />
              <Campo etiqueta="Correo" tipo="email" valor={nuevo.email} alCambiar={(v) => setNuevo({ ...nuevo, email: v })} />
              <label className="block text-xs font-medium text-slate-600">
                Rol
                <select
                  value={nuevo.cve_rol}
                  onChange={(evento) => setNuevo({ ...nuevo, cve_rol: evento.target.value })}
                  className="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                >
                  {(roles.data?.data ?? []).map((rolItem) => (
                    <option key={rolItem.cve_rol} value={rolItem.cve_rol}>{rolItem.nombre}</option>
                  ))}
                </select>
              </label>
              <Campo etiqueta="Clave de persona (opcional)" valor={nuevo.cve_persona} alCambiar={(v) => setNuevo({ ...nuevo, cve_persona: v })} />
            </div>
            <button type="submit" disabled={crearUsuario.isPending} className="rounded-lg bg-marca-500 px-4 py-2 text-sm font-semibold text-white disabled:opacity-60">
              {crearUsuario.isPending ? 'Creando…' : 'Crear usuario'}
            </button>
          </form>

          {(usuarios.isPending || roles.isPending) && <Cargando texto="Cargando usuarios..." />}
          {usuarios.isError && <MensajeError mensaje={mensajeDeError(usuarios.error)} />}
          {usuarios.data && usuarios.data.data.length === 0 && <EstadoVacio mensaje="No hay usuarios." />}
          {usuarios.data && usuarios.data.data.length > 0 && (
            <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white">
              <table className="w-full text-left text-sm">
                <thead className="border-b border-slate-200 bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                  <tr>
                    <th className="px-3 py-2">Usuario</th><th className="px-3 py-2">Rol</th>
                    <th className="px-3 py-2">Estado</th><th className="px-3 py-2">Acción</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {usuarios.data.data.map((usuario) => (
                    <tr key={usuario.cve_usuario}>
                      <td className="px-3 py-2">
                        <p className="font-medium text-slate-900">{usuario.usuario}</p>
                        <p className="text-xs text-slate-500">{usuario.persona_nombre ?? usuario.nombre ?? '—'}</p>
                      </td>
                      <td className="px-3 py-2">
                        <select
                          value={usuario.cve_rol}
                          onChange={(evento) =>
                            actualizarUsuario.mutate({
                              id: usuario.cve_usuario,
                              cambios: { cve_rol: Number(evento.target.value) },
                            })
                          }
                          className="rounded-lg border border-slate-300 px-2 py-1 text-xs"
                        >
                          {(roles.data?.data ?? []).map((rolItem) => (
                            <option key={rolItem.cve_rol} value={rolItem.cve_rol}>{rolItem.nombre}</option>
                          ))}
                        </select>
                      </td>
                      <td className="px-3 py-2">
                        <span className={usuario.activo ? 'text-emerald-700' : 'text-rose-700'}>
                          {usuario.activo ? 'Activo' : 'Inactivo'}
                        </span>
                      </td>
                      <td className="px-3 py-2">
                        <button
                          type="button"
                          onClick={() =>
                            actualizarUsuario.mutate({
                              id: usuario.cve_usuario,
                              cambios: { activo: !usuario.activo },
                            })
                          }
                          className="rounded-lg border border-slate-300 px-2 py-1 text-xs font-medium text-slate-700 hover:bg-slate-50"
                        >
                          {usuario.activo ? 'Desactivar' : 'Activar'}
                        </button>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </div>
      )}

      {pestana === 'catalogos' && puedeAdministrar && (
        <div className="space-y-4">
          <form onSubmit={enviarCatalogo} className="space-y-3 rounded-2xl border border-slate-200 bg-white p-4">
            <h2 className="text-sm font-semibold text-slate-900">Nuevo registro de catálogo</h2>
            <label className="block text-xs font-medium text-slate-600">
              Tipo
              <select
                value={catalogo.entidad}
                onChange={(evento) => setCatalogo({ entidad: evento.target.value, campos: {} })}
                className="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
              >
                {ENTIDADES.map((entidad) => (
                  <option key={entidad.valor} value={entidad.valor}>{entidad.etiqueta}</option>
                ))}
              </select>
            </label>
            <div className="grid gap-3 sm:grid-cols-2">
              {ENTIDADES.find((entidad) => entidad.valor === catalogo.entidad)?.campos.map((campo) => (
                <Campo
                  key={campo}
                  etiqueta={campo.replaceAll('_', ' ')}
                  valor={catalogo.campos[campo] ?? ''}
                  alCambiar={(valor) =>
                    setCatalogo({ ...catalogo, campos: { ...catalogo.campos, [campo]: valor } })
                  }
                />
              ))}
            </div>
            <button type="submit" disabled={crearCatalogo.isPending} className="rounded-lg bg-marca-500 px-4 py-2 text-sm font-semibold text-white disabled:opacity-60">
              {crearCatalogo.isPending ? 'Creando…' : 'Crear registro'}
            </button>
          </form>

          {catalogos.isPending && <Cargando texto="Cargando catálogos..." />}
          {catalogos.isError && <MensajeError mensaje={mensajeDeError(catalogos.error)} />}
          {catalogos.data &&
            Object.entries(catalogos.data.data).map(([clave, filas]) => (
              <section key={clave} className="space-y-2">
                <h2 className="text-sm font-semibold capitalize text-slate-900">{clave}</h2>
                {filas.length === 0 ? (
                  <EstadoVacio mensaje="Sin registros." />
                ) : (
                  <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white">
                    <table className="w-full text-left text-xs">
                      <thead className="border-b border-slate-200 bg-slate-50 text-slate-500">
                        <tr>{Object.keys(filas[0]).map((columna) => <th key={columna} className="px-2 py-1.5 capitalize">{columna.replaceAll('_', ' ')}</th>)}</tr>
                      </thead>
                      <tbody className="divide-y divide-slate-100">
                        {filas.slice(0, 40).map((fila, indice) => (
                          <tr key={indice}>
                            {Object.values(fila).map((valor, columna) => (
                              <td key={columna} className="px-2 py-1.5 text-slate-700">{String(valor ?? '—')}</td>
                            ))}
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                )}
              </section>
            )          )}
        </div>
      )}

      {pestana === 'personal' && puedeAdministrar && <PersonalAdmin />}
      {pestana === 'respaldos' && puedeAdministrar && <RespaldosAdmin />}
    </div>
  );
}
