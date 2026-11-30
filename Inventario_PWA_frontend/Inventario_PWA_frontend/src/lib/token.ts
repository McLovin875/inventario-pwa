/**
 * Almacenamiento del token Sanctum.
 *
 * El backend no expone refresh token: el token vive 480 min
 * (SANCTUM_TOKEN_EXPIRATION) y al vencer cualquier llamada devuelve 401.
 *
 * Se guarda en localStorage para sobrevivir al cierre de la PWA. El costo es
 * que un XSS podria leerlo; se acepta porque (a) la app no renderiza HTML de
 * terceros y (b) sin refresh token la alternativa seria pedir login cada vez
 * que se cierra la app, lo que en campo (laboratorios) es inviable.
 */

const CLAVE_TOKEN = 'inventario.token';

let tokenEnMemoria: string | null = null;

export const tokenStore = {
  leer(): string | null {
    if (tokenEnMemoria !== null) return tokenEnMemoria;
    try {
      tokenEnMemoria = localStorage.getItem(CLAVE_TOKEN);
    } catch {
      tokenEnMemoria = null;
    }
    return tokenEnMemoria;
  },

  guardar(token: string): void {
    tokenEnMemoria = token;
    try {
      localStorage.setItem(CLAVE_TOKEN, token);
    } catch {
      // Modo privado sin storage: la sesion vive solo en memoria.
    }
  },

  borrar(): void {
    tokenEnMemoria = null;
    try {
      localStorage.removeItem(CLAVE_TOKEN);
    } catch {
      // Nada que limpiar.
    }
  },
};
