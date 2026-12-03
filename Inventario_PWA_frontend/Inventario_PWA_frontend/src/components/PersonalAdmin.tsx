import { useState, type FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api, mensajeDeError } from '@/lib/api';
import { Cargando, EstadoVacio, MensajeError } from '@/components/Estados';

interface Persona {
  cve_persona: number;
  nombre: string;
  apellido_paterno: string | null;
  apellido_materno: string | null;
  cve_carrera: number | null;
  carrera: string | null;
  cve_puesto: number | null;
  puesto: string | null;
  activo: boolean;
  cve_profesor: number | null;
  tipo_profesor: string | null;
  cve_area: number | null;
  area: string | null;
  cve_alumno: number | null;
  matricula: string | null;
  carreras_asignadas: string | null;
}

interface CarreraPersonal {
  cve_carrera_personal: number;
  cve_persona: number;
  cve_carrera: number;
  carrera: string;
}

interface Direccion {
  cve_edificio_direccion: number;
  cve_edificio: number;
  edificio: string;
  cve_persona: number;
  persona_nombre: string;
}

interface AulaResponsable {
  cve_aula: number;
  aula: string;
  edificio: string | null;
  cve_profesor: number;
  cve_persona: number;
  persona_nombre: string;
}

interface RespuestaPersonal {
  personal: Persona[];
  carreras_personal: CarreraPersonal[];
  edificio_direccion: Direccion[];
  aulas_responsables: AulaResponsable[];
}

type Catalogos = Record<string, Array<Record<string, unknown>>>;

const VACIO = {
  nombre: '',
  apellido_paterno: '',
  apellido_materno: '',
  tipo: 'administrativo',
  cve_carrera: '',
  cve_puesto: '',
  cve_tipo_profesor: '',
  cve_area: '',
  matricula: '',
};

function Campo({
  etiqueta,
  valor,
  alCambiar,
  tipo = 'text',
  maxLength,
}: {
  etiqueta: string;
  valor: string;
  alCambiar: (valor: string) => void;
  tipo?: string;
  maxLength?: number;
}) {
  return (
    <label className="block text-xs font-medium text-slate-600">
      {etiqueta}
      <input
        type={tipo}
        value={valor}
        maxLength={maxLength}
        onChange={(evento) => alCambiar(evento.target.value)}
        className="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
      />
    </label>
  );
}

function Selector({
  etiqueta,
  valor,
  alCambiar,
  opciones,
}: {
  etiqueta: string;
  valor: string;
  alCambiar: (valor: string) => void;
  opciones: Array<{ valor: string; etiqueta: string }>;
}) {
  return (
    <label className="block text-xs font-medium text-slate-600">
      {etiqueta}
      <select
        value={valor}
        onChange={(evento) => alCambiar(evento.target.value)}
        className="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
      >
        <option value="">—</option>
        {opciones.map((opcion) => (
          <option key={opcion.valor} value={opcion.valor}>{opcion.etiqueta}</option>
        ))}
      </select>
    </label>
  );
}

function nombreCompleto(persona: Persona): string {
  return [persona.nombre, persona.apellido_paterno, persona.apellido_materno]
    .filter(Boolean)
    .join(' ');
}

export function PersonalAdmin() {
  const queryClient = useQueryClient();
  const [error, setError] = useState<string | null>(null);
  const [mensaje, setMensaje] = useState<string | null>(null);
  const [nueva, setNueva] = useState({ ...VACIO });
  const [asignacion, setAsignacion] = useState({ persona: '', carrera: '' });
  const [director, setDirector] = useState({ edificio: '', persona: '' });
  const [responsable, setResponsable] = useState({ aula: '', persona: '' });

  const personal = useQuery({
    queryKey: ['personal'],
    queryFn: () => api<{ data: RespuestaPersonal }>('/administracion/personal'),
  });
  const catalogos = useQuery({
    queryKey: ['catalogos'],
    queryFn: () => api<{ data: Catalogos }>('/administracion/catalogos'),
  });

  const refrescar = async () => {
    await queryClient.invalidateQueries({ queryKey: ['personal'] });
  };

  const crear = useMutation({
    mutationFn: () =>
      api('/administracion/personal', {
        method: 'POST',
        body: {
          nombre: nueva.nombre,
          apellido_paterno: nueva.apellido_paterno || null,
          apellido_materno: nueva.apellido_materno || null,
          tipo: nueva.tipo,
          cve_carrera: nueva.cve_carrera ? Number(nueva.cve_carrera) : null,
          cve_puesto: nueva.cve_puesto ? Number(nueva.cve_puesto) : null,
          cve_tipo_profesor: nueva.cve_tipo_profesor ? Number(nueva.cve_tipo_profesor) : null,
          cve_area: nueva.cve_area ? Number(nueva.cve_area) : null,
          matricula: nueva.matricula || null,
        },
      }),
    onSuccess: async () => {
      setMensaje('Personal registrado');
      setNueva({ ...VACIO });
      await refrescar();
    },
    onError: (fallo) => setError(mensajeDeError(fallo)),
  });

  const cambiarEstado = useMutation({
    mutationFn: ({ id, activo }: { id: number; activo: boolean }) =>
      api(`/administracion/personal/${id}`, { method: 'PUT', body: { activo } }),
    onSuccess: async () => {
      setMensaje('Estado actualizado');
      await refrescar();
    },
    onError: (fallo) => setError(mensajeDeError(fallo)),
  });

  const asignarCarrera = useMutation({
    mutationFn: () =>
      api(`/administracion/personal/${asignacion.persona}/carreras`, {
        method: 'POST',
        body: { cve_carrera: Number(asignacion.carrera) },
      }),
    onSuccess: async () => {
      setMensaje('Carrera asignada');
      setAsignacion({ persona: '', carrera: '' });
      await refrescar();
    },
    onError: (fallo) => setError(mensajeDeError(fallo)),
  });

  const quitarCarrera = useMutation({
    mutationFn: ({ persona, carrera }: { persona: number; carrera: number }) =>
      api(`/administracion/personal/${persona}/carreras/${carrera}`, { method: 'DELETE' }),
    onSuccess: async () => {
      setMensaje('Carrera removida');
      await refrescar();
    },
    onError: (fallo) => setError(mensajeDeError(fallo)),
  });

  const asignarDirector = useMutation({
    mutationFn: () =>
      api(`/administracion/edificios/${director.edificio}/director`, {
        method: 'POST',
        body: { cve_persona: Number(director.persona) },
      }),
    onSuccess: async () => {
      setMensaje('Director asignado');
      setDirector({ edificio: '', persona: '' });
      await refrescar();
    },
    onError: (fallo) => setError(mensajeDeError(fallo)),
  });

  const quitarDirector = useMutation({
    mutationFn: (edificio: number) =>
      api(`/administracion/edificios/${edificio}/director`, { method: 'DELETE' }),
    onSuccess: async () => {
      setMensaje('Director removido');
      await refrescar();
    },
    onError: (fallo) => setError(mensajeDeError(fallo)),
  });

  const asignarResponsable = useMutation({
    mutationFn: () =>
      api(`/administracion/aulas/${responsable.aula}/responsable`, {
        method: 'POST',
        body: { cve_persona: Number(responsable.persona) },
      }),
    onSuccess: async () => {
      setMensaje('Responsable de aula asignado');
      setResponsable({ aula: '', persona: '' });
      await refrescar();
    },
    onError: (fallo) => setError(mensajeDeError(fallo)),
  });

  const quitarResponsable = useMutation({
    mutationFn: (aula: number) =>
      api(`/administracion/aulas/${aula}/responsable`, { method: 'DELETE' }),
    onSuccess: async () => {
      setMensaje('Responsable removido');
      await refrescar();
    },
    onError: (fallo) => setError(mensajeDeError(fallo)),
  });

  function enviar(evento: FormEvent) {
    evento.preventDefault();
    setError(null);
    setMensaje(null);
    crear.mutate();
  }

  const datos = personal.data?.data;
  const opcionesPersona = (datos?.personal ?? []).map((persona) => ({
    valor: String(persona.cve_persona),
    etiqueta: nombreCompleto(persona),
  }));
  const opcionesProfesor = (datos?.personal ?? [])
    .filter((persona) => persona.cve_profesor !== null)
    .map((persona) => ({ valor: String(persona.cve_persona), etiqueta: nombreCompleto(persona) }));
  const carreras = catalogos.data?.data.carreras ?? [];
  const puestos = catalogos.data?.data.puestos ?? [];
  const edificios = catalogos.data?.data.edificios ?? [];
  const aulas = catalogos.data?.data.aulas ?? [];
  const tiposProfesor = catalogos.data?.data.tipos_profesor ?? [];
  const areas = catalogos.data?.data.areas ?? [];

  return (
    <div className="space-y-4">
      {error && <MensajeError mensaje={error} />}
      {mensaje && <p className="rounded-lg bg-emerald-50 px-3 py-2 text-xs text-emerald-800">{mensaje}</p>}

      <form onSubmit={enviar} className="space-y-3 rounded-2xl border border-slate-200 bg-white p-4">
        <h2 className="text-sm font-semibold text-slate-900">Nuevo registro de personal</h2>
        <div className="grid gap-3 sm:grid-cols-2">
          <Campo etiqueta="Nombre" valor={nueva.nombre} alCambiar={(v) => setNueva({ ...nueva, nombre: v })} />
          <Campo etiqueta="Apellido paterno" valor={nueva.apellido_paterno} alCambiar={(v) => setNueva({ ...nueva, apellido_paterno: v })} />
          <Campo etiqueta="Apellido materno" valor={nueva.apellido_materno} alCambiar={(v) => setNueva({ ...nueva, apellido_materno: v })} />
          <Selector
            etiqueta="Tipo"
            valor={nueva.tipo}
            alCambiar={(v) => setNueva({ ...nueva, tipo: v })}
            opciones={[
              { valor: 'administrativo', etiqueta: 'Administrativo' },
              { valor: 'profesor', etiqueta: 'Profesor' },
              { valor: 'alumno', etiqueta: 'Alumno' },
            ]}
          />
          <Selector
            etiqueta="Carrera"
            valor={nueva.cve_carrera}
            alCambiar={(v) => setNueva({ ...nueva, cve_carrera: v })}
            opciones={carreras.map((fila) => ({ valor: String(fila.cve_carrera), etiqueta: String(fila.nombre) }))}
          />
          <Selector
            etiqueta="Puesto"
            valor={nueva.cve_puesto}
            alCambiar={(v) => setNueva({ ...nueva, cve_puesto: v })}
            opciones={puestos.map((fila) => ({ valor: String(fila.cve_puesto), etiqueta: String(fila.nombre) }))}
          />
          {nueva.tipo === 'profesor' && (
            <>
              <Selector
                etiqueta="Tipo de profesor"
                valor={nueva.cve_tipo_profesor}
                alCambiar={(v) => setNueva({ ...nueva, cve_tipo_profesor: v })}
                opciones={tiposProfesor.map((fila) => ({ valor: String(fila.cve_tipo_profesor), etiqueta: String(fila.nombre) }))}
              />
              <Selector
                etiqueta="Área"
                valor={nueva.cve_area}
                alCambiar={(v) => setNueva({ ...nueva, cve_area: v })}
                opciones={areas.map((fila) => ({ valor: String(fila.cve_area), etiqueta: String(fila.nombre) }))}
              />
            </>
          )}
          {nueva.tipo === 'alumno' && (
            <Campo etiqueta="Matrícula" valor={nueva.matricula} maxLength={15} alCambiar={(v) => setNueva({ ...nueva, matricula: v })} />
          )}
        </div>
        <button type="submit" disabled={crear.isPending} className="rounded-lg bg-marca-500 px-4 py-2 text-sm font-semibold text-white disabled:opacity-60">
          {crear.isPending ? 'Guardando…' : 'Registrar personal'}
        </button>
      </form>

      {personal.isPending && <Cargando texto="Cargando personal..." />}
      {personal.isError && <MensajeError mensaje={mensajeDeError(personal.error)} />}
      {datos && datos.personal.length === 0 && <EstadoVacio mensaje="No hay personal registrado." />}
      {datos && datos.personal.length > 0 && (
        <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white">
          <table className="w-full text-left text-sm">
            <thead className="border-b border-slate-200 bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
              <tr>
                <th className="px-3 py-2">Persona</th>
                <th className="px-3 py-2">Puesto</th>
                <th className="px-3 py-2">Carrera(s)</th>
                <th className="px-3 py-2">Tipo</th>
                <th className="px-3 py-2">Estado</th>
                <th className="px-3 py-2">Acción</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {datos.personal.map((persona) => (
                <tr key={persona.cve_persona}>
                  <td className="px-3 py-2">
                    <p className="font-medium text-slate-900">{nombreCompleto(persona)}</p>
                    <p className="text-xs text-slate-500">#{persona.cve_persona}</p>
                  </td>
                  <td className="px-3 py-2 text-slate-700">{persona.puesto ?? '—'}</td>
                  <td className="px-3 py-2 text-slate-700">{persona.carreras_asignadas ?? persona.carrera ?? '—'}</td>
                  <td className="px-3 py-2 text-slate-700">
                    {persona.cve_profesor !== null ? 'Profesor' : persona.cve_alumno !== null ? 'Alumno' : 'Administrativo'}
                  </td>
                  <td className="px-3 py-2">
                    <span className={persona.activo ? 'text-emerald-700' : 'text-rose-700'}>
                      {persona.activo ? 'Activo' : 'Inactivo'}
                    </span>
                  </td>
                  <td className="px-3 py-2">
                    <button
                      type="button"
                      onClick={() => cambiarEstado.mutate({ id: persona.cve_persona, activo: !persona.activo })}
                      className="rounded-lg border border-slate-300 px-2 py-1 text-xs font-medium text-slate-700 hover:bg-slate-50"
                    >
                      {persona.activo ? 'Desactivar' : 'Activar'}
                    </button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}

      <section className="grid gap-4 lg:grid-cols-2">
        <div className="space-y-2 rounded-2xl border border-slate-200 bg-white p-4">
          <h2 className="text-sm font-semibold text-slate-900">Asignar carrera</h2>
          <div className="grid gap-2 sm:grid-cols-2">
            <Selector etiqueta="Persona" valor={asignacion.persona} alCambiar={(v) => setAsignacion({ ...asignacion, persona: v })} opciones={opcionesPersona} />
            <Selector etiqueta="Carrera" valor={asignacion.carrera} alCambiar={(v) => setAsignacion({ ...asignacion, carrera: v })} opciones={carreras.map((fila) => ({ valor: String(fila.cve_carrera), etiqueta: String(fila.nombre) }))} />
          </div>
          <button
            type="button"
            onClick={() => asignarCarrera.mutate()}
            disabled={!asignacion.persona || !asignacion.carrera || asignarCarrera.isPending}
            className="rounded-lg bg-marca-500 px-3 py-1.5 text-xs font-semibold text-white disabled:opacity-60"
          >
            Asignar
          </button>
          {(datos?.carreras_personal ?? []).length > 0 && (
            <ul className="space-y-1 text-xs text-slate-600">
              {(datos?.carreras_personal ?? []).map((fila) => {
                const persona = (datos?.personal ?? []).find((item) => item.cve_persona === fila.cve_persona);
                return (
                  <li key={fila.cve_carrera_personal} className="flex items-center justify-between gap-2">
                    <span>{persona ? nombreCompleto(persona) : `#${fila.cve_persona}`} — {fila.carrera}</span>
                    <button
                      type="button"
                      onClick={() => quitarCarrera.mutate({ persona: fila.cve_persona, carrera: fila.cve_carrera })}
                      className="text-rose-700 hover:underline"
                    >
                      Quitar
                    </button>
                  </li>
                );
              })}
            </ul>
          )}
        </div>

        <div className="space-y-2 rounded-2xl border border-slate-200 bg-white p-4">
          <h2 className="text-sm font-semibold text-slate-900">Director de edificio</h2>
          <div className="grid gap-2 sm:grid-cols-2">
            <Selector etiqueta="Edificio" valor={director.edificio} alCambiar={(v) => setDirector({ ...director, edificio: v })} opciones={edificios.map((fila) => ({ valor: String(fila.cve_edificio), etiqueta: String(fila.nombre) }))} />
            <Selector etiqueta="Persona" valor={director.persona} alCambiar={(v) => setDirector({ ...director, persona: v })} opciones={opcionesPersona} />
          </div>
          <button
            type="button"
            onClick={() => asignarDirector.mutate()}
            disabled={!director.edificio || !director.persona || asignarDirector.isPending}
            className="rounded-lg bg-marca-500 px-3 py-1.5 text-xs font-semibold text-white disabled:opacity-60"
          >
            Asignar
          </button>
          {(datos?.edificio_direccion ?? []).length > 0 && (
            <ul className="space-y-1 text-xs text-slate-600">
              {datos?.edificio_direccion.map((fila) => (
                <li key={fila.cve_edificio_direccion} className="flex items-center justify-between gap-2">
                  <span>{fila.edificio} — {fila.persona_nombre}</span>
                  <button type="button" onClick={() => quitarDirector.mutate(fila.cve_edificio)} className="text-rose-700 hover:underline">
                    Quitar
                  </button>
                </li>
              ))}
            </ul>
          )}
        </div>
      </section>

      <section className="space-y-2 rounded-2xl border border-slate-200 bg-white p-4">
        <h2 className="text-sm font-semibold text-slate-900">Responsable de aula</h2>
        <div className="grid gap-2 sm:grid-cols-2">
          <Selector etiqueta="Aula" valor={responsable.aula} alCambiar={(v) => setResponsable({ ...responsable, aula: v })} opciones={aulas.map((fila) => ({ valor: String(fila.cve_aula), etiqueta: `${String(fila.nombre)} (${String(fila.edificio ?? 'sin edificio')})` }))} />
          <Selector etiqueta="Profesor" valor={responsable.persona} alCambiar={(v) => setResponsable({ ...responsable, persona: v })} opciones={opcionesProfesor} />
        </div>
        <button
          type="button"
          onClick={() => asignarResponsable.mutate()}
          disabled={!responsable.aula || !responsable.persona || asignarResponsable.isPending}
          className="rounded-lg bg-marca-500 px-3 py-1.5 text-xs font-semibold text-white disabled:opacity-60"
        >
          Asignar
        </button>
        {(datos?.aulas_responsables ?? []).length > 0 && (
          <ul className="space-y-1 text-xs text-slate-600">
            {datos?.aulas_responsables.map((fila) => (
              <li key={fila.cve_aula} className="flex items-center justify-between gap-2">
                <span>{fila.aula} — {fila.persona_nombre}</span>
                <button type="button" onClick={() => quitarResponsable.mutate(fila.cve_aula)} className="text-rose-700 hover:underline">
                  Quitar
                </button>
              </li>
            ))}
          </ul>
        )}
      </section>
    </div>
  );
}
