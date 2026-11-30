/**
 * Formato de fechas del backend.
 *
 * El backend manda `2026-11-21 03:59:21` (texto, sin zona). No se pasa por
 * `new Date()` a proposito: convertirlo a Date lo reinterpretaria en la zona
 * del navegador y podria correr el dia. Se parte el string.
 */

/** `2026-11-21 03:59:21` -> `21/11/2026 03:59`. */
export function formatearFecha(valor: string | null | undefined): string {
  if (!valor) return '—';
  const [fecha, hora] = valor.split(' ');
  const [anio, mes, dia] = (fecha ?? '').split('-');
  if (!anio || !mes || !dia) return valor;
  return `${dia}/${mes}/${anio}${hora ? ` ${hora.slice(0, 5)}` : ''}`;
}

/** `2026-11-21 03:59:21` -> `21/11/2026` (sin hora). */
export function formatearDia(valor: string | null | undefined): string {
  if (!valor) return '—';
  const [anio, mes, dia] = valor.split(' ')[0]?.split('-') ?? [];
  if (!anio || !mes || !dia) return valor;
  return `${dia}/${mes}/${anio}`;
}
