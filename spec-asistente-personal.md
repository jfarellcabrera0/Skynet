# Especificación del Proyecto: Asistente Personal con IA Local

## 1. Resumen ejecutivo

Construir un asistente personal conversacional (interfaz de lenguaje natural) que corra de forma **local y privada**, capaz de:
- Leer y consultar el correo de Gmail del usuario.
- Trackear paquetes de Amazon a partir de los correos de confirmación/envío.
- Avisar de eventos importantes en Google Calendar.
- Responder preguntas generales usando búsqueda web.
- Escalar con nuevas funcionalidades (tools) sin rediseñar el core.

**Prioridad de diseño:** privacidad máxima. El procesamiento del LLM ocurre en hardware local (RTX 3060 12GB) vía Ollama. Ningún contenido de correo/calendario se envía a APIs de terceros de IA.

**Coste objetivo:** $0/mes (o prácticamente $0), usando exclusivamente tiers gratuitos y cómputo local.

---

## 2. Objetivos y no-objetivos

### Objetivos (MVP)
- Chat en lenguaje natural funcional end-to-end.
- Modelo LLM local (Ollama) con soporte de tool calling.
- Integración de solo lectura con Gmail (búsqueda y lectura de correos).
- Integración de solo lectura con Google Calendar (listado de eventos).
- Extracción automática de tracking de paquetes de Amazon desde correos.
- Búsqueda web como tool adicional para preguntas generales.
- Sistema de notificaciones proactivas (background job) para eventos y paquetes relevantes.
- Arquitectura de "tools" extensible para añadir funcionalidades futuras sin refactor mayor.

### No-objetivos (fuera de alcance del MVP)
- Multi-usuario / multi-tenant (proyecto personal, un solo usuario).
- Escritura/modificación de correos o eventos (solo lectura en esta fase).
- App móvil nativa (solo web app).
- Integración directa con la API de Amazon (no existe API pública adecuada; se resuelve vía parsing de correos).
- Fine-tuning de modelos.

---

## 3. Stack tecnológico

| Componente | Tecnología | Motivo |
|---|---|---|
| Backend | Laravel (PHP) | Stack principal del desarrollador; Scheduler y Queues nativos encajan con el caso de uso |
| Frontend | Vue.js (vía Inertia.js) | Stack principal del desarrollador; evita duplicar API REST |
| LLM | Ollama + Qwen2.5 14B Instruct (Q4_K_M) | Corre en RTX 3060 12GB; buen soporte de function calling en open-source |
| LLM alternativo (fallback si 14B es lento) | Llama 3.1 8B Instruct | Más rápido, function calling oficial bien documentado |
| Base de datos | MySQL o PostgreSQL | Estándar en Laravel |
| Colas / Jobs | Laravel Queues (driver `database` o `redis`) | Para notificaciones proactivas asíncronas |
| Scheduler | Laravel Scheduler (cron) | Polling periódico de Gmail/Calendar |
| WebSockets / tiempo real | Laravel Reverb | Notificar al frontend sin refrescar |
| Google APIs | `google/apiclient` (paquete oficial PHP) | Gmail API + Calendar API |
| Búsqueda web | DuckDuckGo Instant Answer API (gratis, sin key) | Alternativa: Brave Search API (tier gratuito) |
| Tracking de paquetes | Parsing con LLM local + (opcional) AfterShip/17Track API | Sin API pública de Amazon disponible |

---

## 4. Arquitectura general

```
┌─────────────┐      ┌──────────────────────┐      ┌─────────────┐
│  Vue (SPA/  │◄────►│   Laravel Backend     │◄────►│   Ollama    │
│  Inertia)   │ HTTP/│  - API endpoints      │ HTTP │  (local)    │
│             │ WS   │  - Tool orchestrator  │      │  Qwen2.5 14B│
└─────────────┘      │  - Scheduler          │      └─────────────┘
                      │  - Queue workers      │
                      └──────┬───────┬────────┘
                             │       │
                 ┌───────────┘       └───────────┐
                 ▼                                ▼
        ┌─────────────────┐              ┌──────────────────┐
        │  Google APIs     │              │  DuckDuckGo /     │
        │  (Gmail, Cal.)   │              │  Brave Search API │
        └─────────────────┘              └──────────────────┘
```

**Flujo de una consulta del usuario:**
1. Usuario escribe un mensaje en el chat (Vue).
2. Laravel recibe el mensaje, lo envía a Ollama junto con las definiciones de tools disponibles.
3. Ollama decide si necesita llamar una tool (ej: `buscar_correos`, `listar_eventos`, `buscar_web`).
4. Laravel ejecuta la tool solicitada (llamada real a Gmail API / Calendar API / búsqueda web).
5. El resultado se devuelve al modelo, que genera la respuesta final en lenguaje natural.
6. Laravel devuelve la respuesta al frontend (idealmente vía streaming/SSE).

**Flujo de notificaciones proactivas:**
1. Laravel Scheduler dispara un job cada N minutos.
2. El job consulta Gmail (correos nuevos) y Calendar (eventos próximos).
3. Si detecta algo relevante (regla simple o evaluación con el LLM), crea una notificación en BD.
4. Laravel Reverb empuja la notificación al frontend en tiempo real.

---

## 5. Modelo de datos (borrador inicial)

- **users**: id, name, email, google_oauth_tokens (encrypted), created_at.
- **conversations**: id, user_id, created_at.
- **messages**: id, conversation_id, role (user/assistant/tool), content, tool_calls (json), created_at.
- **tracked_packages**: id, user_id, source_email_id, carrier, tracking_number, product_name, status, estimated_delivery, last_checked_at.
- **notifications**: id, user_id, type (calendar_event/package_update/email_important), payload (json), read_at, created_at.
- **google_tokens**: id, user_id, access_token (encrypted), refresh_token (encrypted), expires_at, scopes.

---

## 6. Definición de Tools (function calling)

| Tool | Descripción | Input | Output |
|---|---|---|---|
| `buscar_correos` | Busca correos en Gmail por query (sintaxis Gmail search) | `query: string, max_results: int` | Lista de correos (asunto, remitente, snippet, fecha) |
| `leer_correo` | Obtiene el contenido completo de un correo por ID | `message_id: string` | Cuerpo completo del correo |
| `listar_eventos_calendario` | Lista eventos próximos | `desde: datetime, hasta: datetime` | Lista de eventos (título, hora, ubicación) |
| `buscar_web` | Búsqueda general en internet | `query: string` | Resultados de búsqueda (título, snippet, url) |
| `extraer_tracking_amazon` | Extrae datos de tracking de un correo de Amazon | `message_id: string` | `{carrier, tracking_number, product_name, status}` |
| `consultar_estado_paquete` | Consulta estado actual de un tracking number (API externa) | `tracking_number: string, carrier: string` | Estado actualizado del envío |

> Diseño clave para escalabilidad: cada nueva funcionalidad futura (Notion, Spotify, tareas, smart home, etc.) se añade como una nueva entrada en esta tabla + su implementación, sin tocar el orquestador central.

---

## 7. Fases de desarrollo

### Fase 0 — Esqueleto y validación de tool calling
- Proyecto Laravel + Inertia + Vue inicializado.
- Endpoint de chat básico conectado a Ollama (sin tools reales aún).
- 2-3 tools "dummy" para validar fiabilidad del tool calling de Qwen2.5 14B.
- **Criterio de aceptación:** el modelo llama correctamente las tools dummy en al menos 8/10 pruebas variadas.

### Fase 1 — Autenticación Google
- Flujo OAuth2 completo (Gmail readonly + Calendar readonly scopes).
- Almacenamiento seguro de tokens (encriptados) con refresh automático.
- **Criterio de aceptación:** login exitoso, tokens persistidos y renovados sin intervención manual.

### Fase 2 — Tool: Calendar
- Implementar `listar_eventos_calendario`.
- **Criterio de aceptación:** preguntas como "¿qué tengo hoy?" devuelven eventos reales y correctos.

### Fase 3 — Tool: Gmail + parsing de Amazon
- Implementar `buscar_correos`, `leer_correo`.
- Implementar `extraer_tracking_amazon` (extracción vía LLM sobre el contenido del correo).
- Tabla `tracked_packages` poblada automáticamente.
- **Criterio de aceptación:** correos de confirmación de Amazon generan registros de paquete correctos (producto + tracking number).

### Fase 4 — Búsqueda web
- Implementar `buscar_web` vía DuckDuckGo Instant Answer API.
- **Criterio de aceptación:** preguntas generales no relacionadas con correo/calendario se responden correctamente.

### Fase 5 — Notificaciones proactivas
- Laravel Scheduler + Queue job que revisa correos/eventos periódicamente.
- Reglas iniciales simples (ej: evento en próxima hora, correo de Amazon con cambio de estado).
- Laravel Reverb para push en tiempo real al frontend.
- **Criterio de aceptación:** el usuario recibe notificación en la app sin recargar, dentro de los N minutos del evento detectado.

### Fase 6+ — Escalabilidad futura (backlog, no MVP)
- Nuevas tools (Notion, tareas, Spotify, etc.).
- Memoria a largo plazo (embeddings) para preferencias del usuario entre sesiones.
- Posible entrega de notificaciones vía Telegram/email además de la web app.

#### 6.1 Integración con dispositivos Google Home (smart home)

**Contexto técnico:** las "Home APIs" oficiales de Google (Device API, Structure API, Automation API) son actualmente SDKs móviles nativos (Android en beta pública, iOS más adelante) — no exponen un endpoint REST que un backend de servidor (Laravel) pueda llamar directamente. La alternativa oficial de servidor, la Nest SDM API, solo cubre productos Nest, no el ecosistema Google Home en general.

**Solución recomendada:** usar **Home Assistant** como puente local.
- Se instala en la propia red local (ej. Raspberry Pi o el mismo PC).
- Tiene integración madura con Google Home, Matter y la mayoría de marcas de dispositivos inteligentes.
- Expone una **API REST y WebSocket local**, ideal para que Laravel la consuma.
- Nueva tool a definir: `controlar_dispositivo_home(device_id, accion)` → llama a `http://homeassistant.local:8123/api/...`.
- Mantiene la premisa de privacidad: todo el control permanece en la red local, sin depender de que Google exponga la API a servidores externos.

#### 6.2 Interacción por voz

Ver sección 11 (Interacción por voz) para el análisis completo y la arquitectura recomendada.

### Fase 7 — Memoria de vida (life log)

**Principio:** la memoria nunca se borra; solo se escribe y se lee. Como mucho, un hecho erróneo se retracta (borrado lógico) y una corrección es una fila nueva que sustituye a la anterior. Se guarda todo, indefinidamente, salvo el búfer de GPS (ver Fase 8).

- **Almacén de observaciones** (`observations`): cada hecho registrado por una fuente, con versión (`supersedes_id`) y clave de deduplicación, para que las lecturas repetidas no creen duplicados. Las fechas se guardan en UTC.
- **Recolectores**: un contrato común (nombre, cursor, modos). Corren cada 15 minutos y bajo demanda (`php artisan observations:collect`); si uno falla, los demás siguen. Fuentes actuales: calendario (un día atrás y 60 días adelante), conversaciones del chat (con las herramientas usadas) y correo (remitente, asunto y un fragmento corto; nunca el cuerpo).
- **Nunca borrar, aplicado en la base de datos**: disparadores (triggers) en SQLite y MySQL impiden borrar o reescribir la memoria aunque una consulta se salte el modelo. Los comandos destructivos de migración están bloqueados por defecto, porque la base de desarrollo contiene los datos reales hasta que exista el servidor.
- **Copias de seguridad nocturnas** de la base de datos y de la bóveda de Skynet (con su historial de git), a otro disco. Sin borrado, perder el disco es la única forma de perder la memoria.
- **Bóvedas**: Skynet tiene su propia bóveda de Obsidian (`skynet_memory/`), la única en la que escribe (`guardar_nota`, notas diarias, flujos). La bóveda personal (`main_obsidian/`) y las bóvedas extra son de solo lectura (también montadas `:ro` en Docker). `buscar_notas` puede filtrar por bóveda.
- **Nota diaria**: cada noche se escribe `Daily/AAAA-MM-DD.md` con los eventos, lugares, trayectos, avisos enviados, correo y conversaciones del día, más un resumen breve del modelo local. Cada nota enlaza en su frontmatter las filas de las que sale, y la bóveda está bajo git local (sin remoto), así que reescribir una nota nunca pierde el texto anterior.

**Estado:** implementado.

### Fase 8 — Ubicación como grafo de lugares

- El móvil (Android, **OwnTracks** en modo HTTP) envía cada posición a `POST /ingest/owntracks` con autenticación básica. Solo esa ruta se expone a la tailnet (`tailscale serve --set-path`), nunca la aplicación entera.
- Las posiciones van a un **búfer temporal**. La detección de estancias (quedarse unos 100 m durante 8 minutos) las convierte en **visitas** a **lugares** y en **trayectos** entre visitas, con su duración y distancia. Después, las posiciones usadas se **borran**: son material de trabajo, no memoria, y no se guarda la forma de las rutas.
- Los lugares se nombran con un **Nominatim local** (extracto de Cataluña), de modo que las coordenadas no salen del equipo, o por el propio usuario (`nombrar_lugar`).
- Herramientas: `donde_estuve` ("¿dónde estuve el martes?") y `nombrar_lugar`.

**Estado:** implementado.

### Fase 9 — Avisos al móvil y recordatorios por importancia

- **Push autoalojado con ntfy** y la app de F-Droid (sin Firebase). El servidor deniega el acceso anónimo y solo escucha en local; el móvil llega por Tailscale.
- Cada evento del calendario se **clasifica una vez** (celebración, viaje, importante, médico, cumpleaños, rutina) con reglas por palabras clave, opcionalmente afinadas por el modelo local, y se programan recordatorios con antelación: una boda a 30, 7 y 1 días; un viaje a 14 y 2; una cita médica o importante el día antes; un cumpleaños una semana antes y el mismo día. El usuario las corrige con `configurar_avisos` ("avísame de las bodas un mes antes"), y la corrección se guarda como regla.
- Antes de enviar se comprueba el calendario en vivo: un evento cancelado anula sus avisos y queda registrado; uno movido se reprograma.
- **Presupuesto de avisos**: horas de silencio (por defecto 23:00-08:00), un máximo diario y un botón "No me sirve" que baja la prioridad de ese tipo de aviso durante 30 días. Los avisos urgentes (un evento en la próxima hora, "hora de salir") siempre pasan.

**Estado:** implementado.

### Fase 10 — Acciones con aprobación

- Cada herramienta declara su **efecto**: lectura, interno (solo la memoria de Skynet) o externo (afecta a terceros). Las de lectura e internas se ejecutan solas.
- Una acción externa **se detiene** hasta que el usuario la aprueba, en el chat o con los botones Aprobar / Rechazar de la notificación del móvil (enlace de un solo uso). El texto de la aprobación muestra todos los datos que cambian la acción.
- En el chat, la llamada del modelo nunca basta por sí sola: solo cuenta un "sí" claro escrito por el usuario, en la misma sesión y para la última acción pendiente. Así, el texto que el modelo lea de un correo o de la web no puede aprobar nada.
- **Preaprobaciones** en la configuración (p. ej. `crear_evento:calendario=primary`) y una lista de calendarios en los que se puede escribir. Toda acción externa, aprobada o no, queda en un **registro de auditoría** de solo inserción.
- Primera herramienta externa: `crear_evento` (requiere el permiso `calendar.events` de Google).

**Estado:** implementado.

### Fase 11 — "Hora de salir" y transporte público

- El tiempo de un trayecto se estima, por orden: la **mediana de los trayectos reales del usuario** entre los mismos lugares (su ritmo y transbordos reales), un **OpenTripPlanner local** con los horarios de FGC, Rodalies, AMB y TMB (TMB requiere clave), o una estimación aproximada por distancia. El enrutado corre entero en el PC.
- Herramienta `planificar_ruta` ("¿a qué hora salgo para llegar a la oficina a las 9?") y avisos de **"Sal a las 08:23"** antes de cada evento con ubicación, calculados desde donde está el móvil.
- Pendiente: refrescar semanalmente los horarios (descarga y reconstrucción del grafo); de momento se hace a mano.

**Estado:** implementado, salvo el refresco semanal.

### Fase 12 — Flujos aprendidos

- Tras un turno que encadena dos o más herramientas sin errores, el **orquestador** (no el modelo) ofrece: "¿Quieres que lo guarde como flujo para tenerlo siempre listo?", junto a "¿Quieres saber algo más?" si también se pregunta.
- Si el usuario acepta, `guardar_flujo` guarda las llamadas del turno como receta, con los valores que deben poder cambiar como parámetros. Cada flujo guardado se convierte en una herramienta `flujo_<nombre>` que repite la cadena en una sola llamada, sin volver a planificar. Si incluye un paso externo, pide aprobación una vez para el flujo entero.
- Cada flujo tiene una copia en Markdown en la bóveda de Skynet (`Flujos/`). Si una herramienta del flujo desaparece, el flujo se marca como roto.

**Estado:** implementado.

### Fase 13 — Servidor propio (pendiente)

- Pasar todo del PC de desarrollo a un servidor doméstico (Headscale en lugar de Tailscale, Home Assistant para los sensores del móvil y Health Connect), para que Skynet funcione sin el PC encendido.
- Selección de herramientas por **Laya** (el modelo principal orquesta y pregunta; Laya decide qué herramientas usar).

**Estado:** pendiente.

---

## 8. Consideraciones de privacidad y seguridad

- Los tokens OAuth de Google deben almacenarse **encriptados** (Laravel `encrypted` cast).
- El contenido de correos/calendario **nunca sale del entorno local** hacia APIs de terceros de IA; solo Ollama (local) procesa ese contenido.
- La búsqueda web solo envía la query puntual, sin contexto personal adjunto.
- Scopes de Google solicitados: mínimo necesario (`gmail.readonly`, `calendar.readonly`).
- Proyecto en modo "Testing" en Google Cloud Console (no requiere verificación de Google mientras el usuario sea el único autorizado).

---

## 9. Riesgos conocidos

- **Fiabilidad del tool calling en modelo local de 14B**: puede requerir ajuste fino de prompts o reintentos; validar en Fase 0 antes de avanzar.
- **Cambios en formato de correos de Amazon**: mitigado usando extracción vía LLM (más robusto que regex fijo), pero no infalible.
- **Rendimiento de Qwen2.5 14B en RTX 3060 12GB**: verificar tiempos de respuesta aceptables; tener Llama 3.1 8B como fallback si es necesario.
- **Cuotas de Gmail/Calendar API**: uso personal está muy por debajo de los límites estándar, pero vigilar si se añade polling muy frecuente.

---

## 11. Interacción por voz (backlog futuro)

### Por qué NO es viable usar los altavoces Google Home existentes

Google descontinuó **Conversational Actions** (el mecanismo que permitía a terceros crear experiencias de voz personalizadas dentro de Google Assistant) el 13 de junio de 2023. Desde entonces, no existe una vía soportada por Google para que un desarrollador externo inyecte un asistente conversacional propio en un altavoz/pantalla de Google Home existente. Lo único que sigue funcionando en esos dispositivos es control de smart home estándar (encender luces, etc.), no conversación libre con un backend propio.

**Conclusión:** los dispositivos Google Home actuales del usuario **no pueden usarse como interfaz de voz para este asistente personalizado**. Son útiles únicamente como dispositivos smart home controlables vía Home Assistant (ver sección 6.1), pero no como micrófono/altavoz de entrada-salida del asistente.

### Solución recomendada: hardware de voz dedicado, 100% local

Montar un "satélite de voz" propio (ej. Raspberry Pi 4/5 con micrófono USB y altavoz, o incluso un mini-PC), con el siguiente pipeline, totalmente coherente con la arquitectura local-first ya definida:

| Etapa | Tecnología recomendada | Notas |
|---|---|---|
| Wake word (palabra de activación) | openWakeWord o Porcupine (Picovoice) | Corre en el propio dispositivo satélite, bajo consumo |
| Speech-to-Text | Whisper (local, ej. `faster-whisper` o `whisper.cpp`) | Puede correr en el satélite o en la RTX 3060 si hay red local rápida |
| Orquestación / LLM | Backend Laravel + Ollama (ya definidos) | Reutiliza exactamente el mismo pipeline de tools del chat de texto |
| Text-to-Speech | Piper (TTS local, ligero y rápido) | Voces en español disponibles, corre bien incluso en Raspberry Pi |
| Transporte | WebSocket/HTTP hacia el backend Laravel en la red local | Mismo patrón que Laravel Reverb ya contemplado |

**Ventaja clave:** este pipeline es 100% local (nada sale a servidores de Google/Amazon/terceros para el procesamiento de voz), reutiliza el mismo orquestador y las mismas tools ya construidas para el chat de texto (Gmail, Calendar, paquetes, smart home), y es el enfoque que sigue la comunidad de Home Assistant para voz privada.

**Fases sugeridas para esta funcionalidad (dentro del backlog 6+):**
1. Prototipo de STT+TTS local en el PC de desarrollo (validar latencia y calidad en español).
2. Montaje del satélite de voz (Raspberry Pi + mic + altavoz) con wake word.
3. Conexión del satélite al backend Laravel vía WebSocket, reutilizando el endpoint de chat existente.
4. Ajuste de latencia end-to-end (wake word → STT → LLM+tools → TTS → audio) para que la experiencia sea fluida.

---

## 12. Preguntas abiertas para el agente/desarrollador

- BBDD: Mysql
- Inertia.Js
- Polling notificaciones proactivas: 15 min
- Se necesita UI para trackear paquetes desarrollados o trackeados
