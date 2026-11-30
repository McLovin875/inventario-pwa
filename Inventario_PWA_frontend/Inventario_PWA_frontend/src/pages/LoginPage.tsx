import { useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { z } from 'zod';
import { Navigate, useLocation, useNavigate } from 'react-router-dom';
import { api, ApiError, mensajeDeError } from '@/lib/api';
import { normalizarRol } from '@/lib/capacidades';
import { useAuthStore } from '@/stores/auth';
import type { RespuestaLogin } from '@/types/api';

const esquema = z.object({
  usuario: z.string().trim().min(1, 'El usuario es obligatorio.'),
  contrasena: z.string().min(1, 'La contrasena es obligatoria.'),
});

type DatosLogin = z.infer<typeof esquema>;

interface EstadoNavegacion {
  desde?: string;
}

export function LoginPage() {
  const sesion = useAuthStore((estado) => estado.sesion);
  const entrar = useAuthStore((estado) => estado.entrar);
  const navegar = useNavigate();
  const ubicacion = useLocation();
  const [errorGeneral, setErrorGeneral] = useState<string | null>(null);

  const {
    register,
    handleSubmit,
    setError,
    formState: { errors, isSubmitting },
  } = useForm<DatosLogin>({
    resolver: zodResolver(esquema),
    defaultValues: { usuario: '', contrasena: '' },
  });

  // `/` resuelve a la ruta inicial del rol (ver `Inicio` en App.tsx). Antes el
  // default era `/bienes`, que responde 403 al Director y al Estudiante.
  const destino = (ubicacion.state as EstadoNavegacion | null)?.desde ?? '/';

  if (sesion) return <Navigate to={destino} replace />;

  async function alEnviar(datos: DatosLogin) {
    setErrorGeneral(null);
    try {
      const respuesta = await api<RespuestaLogin>('/login', {
        method: 'POST',
        body: datos,
      });

      entrar(
        {
          cve_usuario: respuesta.usuario.cve_usuario,
          nombre: respuesta.usuario.nombre,
          rol: normalizarRol(respuesta.usuario.rol),
        },
        respuesta.token,
      );

      navegar(destino, { replace: true });
    } catch (error) {
      if (error instanceof ApiError && error.status === 422) {
        const errores = error.erroresDeValidacion;
        if (errores?.usuario?.[0]) {
          setError('usuario', { message: errores.usuario[0] });
          return;
        }
        if (errores?.contrasena?.[0]) {
          setError('contrasena', { message: errores.contrasena[0] });
          return;
        }
      }
      setErrorGeneral(mensajeDeError(error));
    }
  }

  return (
    <div className="flex min-h-full items-center justify-center px-4 py-10">
      <div className="w-full max-w-sm">
        <div className="mb-6 text-center">
          <h1 className="text-2xl font-bold text-slate-900">Inventario</h1>
          <p className="mt-1 text-sm text-slate-500">Control de bienes</p>
        </div>

        <form
          onSubmit={handleSubmit(alEnviar)}
          noValidate
          className="space-y-4 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm"
        >
          <div>
            <label htmlFor="usuario" className="mb-1 block text-sm font-medium text-slate-700">
              Usuario
            </label>
            <input
              id="usuario"
              type="text"
              autoComplete="username"
              autoCapitalize="none"
              autoCorrect="off"
              {...register('usuario')}
              className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-marca-500 focus:ring-2 focus:ring-marca-50"
            />
            {errors.usuario && (
              <p className="mt-1 text-xs text-rose-600">{errors.usuario.message}</p>
            )}
          </div>

          <div>
            <label htmlFor="contrasena" className="mb-1 block text-sm font-medium text-slate-700">
              Contrasena
            </label>
            <input
              id="contrasena"
              type="password"
              autoComplete="current-password"
              {...register('contrasena')}
              className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-marca-500 focus:ring-2 focus:ring-marca-50"
            />
            {errors.contrasena && (
              <p className="mt-1 text-xs text-rose-600">{errors.contrasena.message}</p>
            )}
          </div>

          {errorGeneral && (
            <p role="alert" className="rounded-lg bg-rose-50 px-3 py-2 text-xs text-rose-700">
              {errorGeneral}
            </p>
          )}

          <button
            type="submit"
            disabled={isSubmitting}
            className="w-full rounded-lg bg-marca-500 px-4 py-2.5 text-sm font-semibold text-white hover:bg-marca-700 disabled:opacity-60"
          >
            {isSubmitting ? 'Entrando...' : 'Entrar'}
          </button>
        </form>

        <p className="mt-4 text-center text-xs text-slate-400">
          El acceso lo administra la coordinacion de inventario.
        </p>
      </div>
    </div>
  );
}
