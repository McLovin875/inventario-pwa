import { QueryClient } from '@tanstack/react-query';
import { ApiError } from './api';

/**
 * Politica unica de cache y reintentos.
 *
 * - Los errores 4xx NO se reintentan: 403 y 404 no se arreglan reintentando.
 * - 30s de staleTime: suficiente para navegar entre pantallas sin refetch
 *   agresivo en datos de red movil.
 * - refetchOnWindowFocus apagado: en el celular cada vuelta a la app
 *   dispararia peticiones innecesarias.
 */
export const queryClient = new QueryClient({
  defaultOptions: {
    queries: {
      staleTime: 30_000,
      gcTime: 5 * 60_000,
      refetchOnWindowFocus: false,
      retry: (intentos, error) => {
        if (error instanceof ApiError && error.status >= 400 && error.status < 500) {
          return false;
        }
        return intentos < 2;
      },
    },
    mutations: {
      retry: 0,
    },
  },
});
