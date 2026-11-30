# Convenciones de codigo

## 1. Idioma

| Artefacto | Idioma |
|---|---|
| Identificadores (variables, funciones, tipos, archivos) | Ingles cuando son tecnicos; espanol cuando son del dominio (`cveBien`, `auditoria`, `estadoFisico`) |
| Textos de interfaz (botones, labels, errores) | Espanol neutro |
| Comentarios y documentacion | Espanol |
| Commits | Conventional Commits en ingles (`feat: add scanner page`) |

No se usa voseo ni regionalismos en la UI. "No tienes permisos", no "no tenes".

## 2. Nombres de archivos

| Tipo | Convencion | Ejemplo |
|---|---|---|
| Componentes y paginas | PascalCase | `BienDetallePage.tsx` |
| Hooks | camelCase con prefijo `use` | `useImagenProtegida.ts` |
| Modulos de `lib/` | camelCase | `capacidades.ts` |
| Stores | camelCase | `auth.ts` |
| Tipos | camelCase | `api.ts` |

## 3. Reglas de escritura

1. **Nada de `fetch` fuera de `src/lib/api.ts`.** Si una pantalla necesita datos,
   usa `useQuery`/`useMutation` con `api()`.
2. **Nunca comparar el rol a mano** en un componente. Usar `puede(rol, capacidad)`
   de `src/lib/capacidades.ts`. Si falta una capacidad, se agrega al mapa.
3. **Las rutas privadas llevan `RutaProtegida`** con la capacidad correspondiente.
4. **Los errores se muestran con `MensajeError`** y `mensajeDeError(error)`; no se
   inventan textos por pantalla.
5. **Los estados de carga usan `Cargando`**; los vacios, `EstadoVacio`.
6. **Los tipos del contrato viven en `src/types/api.ts`.** No se declaran formas de
   la API dentro de una pagina.
7. **Los formularios usan react-hook-form + zod.** El esquema zod es la unica fuente
   de validacion; los mensajes van en espanol neutro.
8. **Las fechas se muestran tal como llegan** (`d/m/Y`); no se reparsean con `Date`
   para evitar corrimientos de zona horaria.
9. **No se cachean respuestas de `/api`** en el service worker. Si hace falta cachear
   catalogos, se hace en TanStack Query, no en el SW.
10. **TypeScript estricto**: sin `any`. Si el tipo no se conoce, `unknown` + guarda.

## 4. Estructura de una pagina

```tsx
export function XPage() {
  const { data, isPending, isError, error } = useQuery({ ... });

  if (isPending) return <Cargando texto="..." />;
  if (isError) return <MensajeError mensaje={mensajeDeError(error)} />;

  return ( /* JSX */ );
}
```

Sin `useEffect` para cargar datos, sin estados `loading`/`error` manuales.

## 5. Mutaciones

```tsx
const crear = useMutation({
  mutationFn: (datos) => api('/recurso', { method: 'POST', body: datos }),
  onSuccess: async () => {
    await queryClient.invalidateQueries({ queryKey: ['recurso'] });
  },
  onError: (fallo) => setError(mensajeDeError(fallo)),
});
```

Toda mutacion que cambia un listado invalida su `queryKey`.

## 6. Claves de query

| Recurso | `queryKey` |
|---|---|
| Bienes (pagina) | `['bienes', pagina]` |
| Bien | `['bien', cveBien]` |
| Auditorias | `['auditorias']` |
| Auditoria | `['auditoria', cveAuditoria, version]` |

## 7. Git

- Conventional Commits: `feat:`, `fix:`, `docs:`, `refactor:`, `chore:`.
- Un commit = un cambio revisable, con su documentacion si cambia comportamiento.
- Sin atribucion de IA ni `Co-Authored-By`.
- El `.env.local` nunca se commitea.

## 8. Antes de dar un cambio por terminado

```bash
npm run typecheck
npm run build
```

Ambos deben pasar sin errores. Si el cambio toca una pantalla, probarla en
`:5173` con el backend levantado.
