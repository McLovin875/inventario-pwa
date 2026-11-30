import { Link } from 'react-router-dom';

export function NoEncontradoPage() {
  return (
    <div className="mx-auto max-w-md py-10 text-center">
      <h1 className="text-lg font-semibold text-slate-900">Pagina no encontrada</h1>
      <p className="mt-2 text-sm text-slate-600">
        La direccion que abriste no existe en la aplicacion.
      </p>
      <Link
        to="/bienes"
        className="mt-5 inline-block rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-100"
      >
        Ir al inventario
      </Link>
    </div>
  );
}
