import { useEffect, useState } from 'react';
import { apiBlob } from '@/lib/api';

/**
 * Carga una imagen protegida por token y devuelve un object URL.
 *
 * El backend sirve la foto por un proxy autenticado (Bearer), asi que no se
 * puede usar el `src` directo: hay que bajarla con el cliente HTTP y liberar
 * el object URL al desmontar o al cambiar de ruta.
 */
export function useImagenProtegida(ruta: string | null | undefined) {
  const [url, setUrl] = useState<string | null>(null);
  const [error, setError] = useState(false);

  useEffect(() => {
    if (!ruta) {
      setUrl(null);
      setError(false);
      return;
    }

    let vigente = true;
    let objectUrl: string | null = null;

    setUrl(null);
    setError(false);

    apiBlob(ruta)
      .then((blob) => {
        if (!vigente) return;
        objectUrl = URL.createObjectURL(blob);
        setUrl(objectUrl);
      })
      .catch(() => {
        if (vigente) setError(true);
      });

    return () => {
      vigente = false;
      if (objectUrl) URL.revokeObjectURL(objectUrl);
    };
  }, [ruta]);

  return { url, error };
}
