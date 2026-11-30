import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClientProvider } from '@tanstack/react-query';
import { BrowserRouter } from 'react-router-dom';
import { registerSW } from 'virtual:pwa-register';
import { App } from './App';
import { queryClient } from '@/lib/queryClient';
import { registrarPerdidaDeSesion } from '@/lib/api';
import { registrarInstalacion } from '@/lib/instalar';
import { useAuthStore } from '@/stores/auth';
import './index.css';

// Sesion vencida (401) -> se limpia el estado y se vuelve al login.
registrarPerdidaDeSesion(() => {
  useAuthStore.getState().salir();
  queryClient.clear();
  if (window.location.pathname !== '/login') {
    window.location.assign('/login');
  }
});

// El service worker solo actualiza el shell; nunca intercepta /api.
registrarInstalacion();
registerSW({ immediate: true });

const contenedor = document.getElementById('root');
if (!contenedor) throw new Error('No se encontro el elemento #root.');

createRoot(contenedor).render(
  <StrictMode>
    <QueryClientProvider client={queryClient}>
      <BrowserRouter>
        <App />
      </BrowserRouter>
    </QueryClientProvider>
  </StrictMode>,
);
