/**
 * Regla de texto libre del front.
 *
 * Permite letras (con acentos y enie), numeros, espacio, salto de linea y
 * puntuacion basica. Descarta el resto: simbolos, llaves, barras, arrobas,
 * comillas angulares, etc.
 *
 * OJO: esto es UX, no seguridad. El backend sigue siendo la autoridad y debe
 * validar por su cuenta; esto solo evita que el usuario escriba algo que el
 * formulario no acepta.
 */
const NO_PERMITIDOS = /[^0-9A-Za-zÁÉÍÓÚÜÑáéíóúüñ .,;:()¿?¡!"'\-\n]/g;

/** Descarta los caracteres no permitidos. Se usa al escribir y antes de enviar. */
export function limpiarTexto(valor: string): string {
  return valor.replace(NO_PERMITIDOS, '');
}
