/**
 * Prompt de instalación de la PWA. Chrome lo entrega una sola vez como evento
 * `beforeinstallprompt`; iOS no lo dispara, por eso la UI muestra instrucciones.
 */

interface EventoInstalacion extends Event {
  prompt: () => Promise<void>;
  userChoice: Promise<{ outcome: 'accepted' | 'dismissed' }>;
}

const EVENTO_LISTO = 'inventario:install-ready';
let pendiente: EventoInstalacion | null = null;

export function registrarInstalacion(): () => void {
  const capturar = (evento: Event) => {
    evento.preventDefault();
    pendiente = evento as EventoInstalacion;
    window.dispatchEvent(new Event(EVENTO_LISTO));
  };
  window.addEventListener('beforeinstallprompt', capturar);
  return () => window.removeEventListener('beforeinstallprompt', capturar);
}

export function suscribirseACambios(callback: () => void): () => void {
  window.addEventListener(EVENTO_LISTO, callback);
  return () => window.removeEventListener(EVENTO_LISTO, callback);
}

export function yaEstaInstalada(): boolean {
  return window.matchMedia('(display-mode: standalone)').matches;
}

export async function instalarApp(): Promise<'prompt' | 'instrucciones'> {
  if (!pendiente) return 'instrucciones';
  await pendiente.prompt();
  await pendiente.userChoice;
  pendiente = null;
  return 'prompt';
}
