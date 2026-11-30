# Tool routing with Laya

Before each chat turn, Laya (the CPU decision model in `docker/models`) picks the few tools the turn needs. The brain then gets 1–3 tool definitions instead of all of them. All of them come to about 2.7k tokens, which is most of a 4k context.

This follows the decision that the brain orchestrates and Laya picks the tools. The code is in `app/Routing/`, the tree text is in `config/routing.php`, and each tool states its own position with `Contracts\Routable`.

## How a turn is routed

```
message ─► [auto] pending approval? workflow offer? ─► inject confirmar_accion / guardar_flujo
        └► Laya call 1: dominio (choice) + varias_cosas (yes/no) + continua_tema (yes/no, only if the last turn had a route)
             ├─ continua_tema  → last turn's leaves + whatever this message clearly adds
             ├─ varias_cosas   → the brain splits the message (≤3 parts), Laya routes each part in one batched call
             ├─ ninguna        → no tools (plus the escape hatch)
             ├─ unsure         → every tool (the old behaviour)
             └─ domain chosen
                  ├─ single-leaf domain → done (1 call)
                  └─ Laya call 2: hoja (choice) → that leaf; unsure → all leaves of the domain
```

- **When a choice counts.** The top probability must be at least `choice_min` (0.8) and beat the runner-up by `choice_margin` (0.2). Anything less makes the router widen instead of guess.
- **Escape hatch.** A narrowed route also offers `mas_herramientas`. If nothing offered fits, the brain calls it and the next iteration gets every tool. A wrong route costs one brain step, not the request. This tool isn't registered and never shows up in the tool trace or in saved workflows.
- **Laya down.** If Laya is down or returns garbage, the turn gets every tool and a warning goes to the log.
- **What gets reported.** `metrics.route` in the `/chat` response shows `reason`, `leaves`, `tools`, `decision_calls`, `decision_ms` and `escalated`. The assistant message stores its leaves in `messages.route` for the next turn's follow-up check.
- **Lab toggles.** Explicit tool toggles from the model lab skip routing (`reason: manual`).
- **Turning it off.** `TOOL_ROUTING=false` sends every tool on every turn, as before.

## The current tree

Print the current tree with `php artisan routing:tree`:

```
agenda        calendario, eventos, citas, cumpleaños, reuniones
  ├─ consultar → listar_eventos_calendario
  ├─ crear     → listar_eventos_calendario, crear_evento
  └─ avisos    → configurar_avisos
correo        emails, Gmail, paquetes de Amazon
  ├─ leer      → buscar_correos, leer_correo
  └─ pedidos   → buscar_correos, extraer_tracking_amazon
lugares       ubicación, lugares, nombrar un sitio, rutas, cuánto se tarda
  ├─ historial → donde_estuve
  ├─ nombrar   → donde_estuve, nombrar_lugar
  └─ ruta      → planificar_ruta
conocimiento  notas de Obsidian, guardar nota, buscar en internet
  ├─ notas     → buscar_notas
  ├─ guardar   → guardar_nota
  └─ web       → buscar_web
memoria       → recordar_preferencia
sistema       → consultar_estado_opencode
flujo         (dynamic: one leaf per saved workflow, criteria = its description)
dev           (disabled) get_current_time, calculate_sum, get_weather_mock
auto          siempre → planificar_flujo (not on plain chat); aprobacion_pendiente → confirmar_accion;
              oferta_flujo_pendiente → guardar_flujo; plan_pendiente → aprobar_plan
```

A leaf is a **set of tools**, not one tool. A tool that needs an id from another tool shares the leaf with it: `leer_correo` needs `buscar_correos`, and `nombrar_lugar` needs `donde_estuve`.

## Adding a tool to the tree

1. **Pick its place.** Ask what the user would be talking about when they need this tool. That's the domain. Then ask what exactly they want inside that domain. That's the leaf.
   - **It fits an existing leaf** (for example `responder_correo` in `correo.leer`): use that leaf. Nothing else changes.
   - **It fits a domain but no leaf**: add a leaf to that domain in `config/routing.php`.
   - **It fits no domain**: add a domain. The first question has at most 7 options, `ninguna` included, and the tree currently uses 7 (6 domains + `ninguna`). Adding a domain therefore means merging two first, or `routing:tree` fails.
   - **It should run because of state, not because of what the user says** (like `confirmar_accion`): use `auto.<condition>` and add the condition to `ToolRouter::AUTO_CONDITIONS` and `ToolRouter::holds()`.

2. **Implement `Routable` on the tool:**

   ```php
   class ResponderCorreo implements Routable, Tool
   {
       public function routes(): array
       {
           // Its own leaf, plus every leaf whose other tools it depends on.
           return ['correo.leer'];
       }
   }
   ```

   If the new tool needs another tool's output, put the two in the same leaf. Add the other tool's path to its `routes()` too, the way `buscar_correos` sits in both `correo.leer` and `correo.pedidos`.

3. **Write criteria as short keywords** if you added a leaf or a domain:

   ```php
   'correo' => [
       'criteria' => 'emails, Gmail, paquetes de Amazon',
       'leaves' => [
           'leer' => 'leer o buscar emails',
           'responder' => 'responder o enviar un email',   // new
           'pedidos' => 'paquetes y pedidos de Amazon',
       ],
   ],
   ```

   Short, comma-separated keywords work best with Laya. Measured on 2026-11-30 with 16 Spanish messages: keywords got 14/16 domains right at about 135 ms per call; full sentences got 8/16, long keyword lists 11/16, and both were slower. Avoid words that pull other topics in. "ubicación" drags geography questions ("capital de Australia") into `lugares`. A leaf or domain with no tools is left out of the questions, so you can add criteria before the tool exists.

4. **Check it:**

   ```bash
   php artisan routing:tree                      # tree + problems; fails on an unknown path, a missing Routable, too many options
   php artisan routing:try --raw "Responde a Ana que sí voy"   # live Laya: chosen leaves and every probability
   php artisan test tests/Unit/Routing           # RoutingTreeTest: every tool routed, no problems in the tree
   ```

5. **Add 2–3 routing eval cases** to `tests/Eval/Routing/cases.php`, phrased the way you'd actually ask. Then run the whole eval, because new criteria can pull messages away from neighbouring leaves:

   ```bash
   LAYA_EVAL=1 DECISION_URL=http://127.0.0.1:5190/decision php artisan test tests/Eval/Routing
   ```

   The gate allows at most 2 WRONG routes and needs 70% exact. Baseline on 2026-11-30: 16/22 exact, 4 wide, 2 WRONG ("Avísame 3 días antes…" → correo, "¿Cuál es la capital de Australia?" → lugares).

## What doesn't work with Laya (measured, don't retry without a reason)

- **A read/write yes/no question** ("¿pide crear o cambiar algo?"). It scored about 0 for "Apunta cena…", "Guarda una nota…" and "Esto es mi casa", so it can't choose between reading and writing leaves. The second `hoja` question does that job reliably (13/14).
- **Follow-up detection is partial.** `continua_tema` catches "A las 9" and "¿Y pasado mañana?" (about 0.8) but misses "Sí" and "Sí, guárdalo". Other wordings ("¿responde a la pregunta…?", "¿sigue con el mismo tema…?") also fire on unrelated messages. Context still helps: the previous turn goes into `state.turno_anterior`.
- **Multi-request detection is conservative.** `varias_cosas` fires on "Mira mis emails y apunta la cita" (0.98) but not on "¿Qué tengo mañana? Y busca quién fue Turing" (0.21). The cost of a miss is a widened or single-domain route.
- **Latency.** Call 1 takes about 220–260 ms and call 2 about 80–100 ms more, through the gateway with the app in Docker. That's slower than the 160 ms measured with two short questions, because cost grows with criteria length.

## Configuration

| Env | Default | Meaning |
|---|---|---|
| `TOOL_ROUTING` | `true` | Off = every tool, every turn |
| `DECISION_URL` | `http://127.0.0.1:5190/decision` | Laya through the loopback gateway (in the app container: `host.docker.internal`) |
| `ROUTING_CHOICE_MIN` / `ROUTING_CHOICE_MARGIN` | `0.8` / `0.2` | When a choice counts |
| `ROUTING_NOUL_YES` | `0.7` | When `varias_cosas` / `continua_tema` count as yes |
| `ROUTING_DECOMPOSE` | `true` | Let the brain split multi-request messages |
| `ROUTING_DISABLED_DOMAINS` | `dev` | Domains never offered |
