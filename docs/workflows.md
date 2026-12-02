# Workflows

A workflow is a saved recipe that Skynet can run again without replanning. It is stored as a **graph** of steps. Steps can feed each other's results, use dates computed at run time, branch on conditions, and loop.

The code is in `app/Workflows/` (graph code in `app/Workflows/Graph/`) and the limits are in `config/workflows.php`.

## The graph format

```json
{
  "version": 2,
  "steps": [
    {"id": "buscar", "tool": "buscar_correos", "args": {"query": "from:{{param.tienda}} newer_than:7d"}},
    {"id": "nada", "stop": "No hay emails nuevos.", "when": {"empty": "{{buscar.messages}}"}},
    {"id": "cada", "foreach": "{{buscar.messages}}", "as": "m", "max": 5, "steps": [
      {"id": "seguir", "tool": "extraer_tracking_amazon", "args": {"message_id": "{{m.id}}"}}
    ]},
    {"id": "agenda", "tool": "listar_eventos_calendario",
     "args": {"desde": "{{date:today+1}}", "hasta": "{{date:today+1 23:59}}"}}
  ]
}
```

| Step | Shape | Does |
|---|---|---|
| tool | `{"id", "tool", "args"}` | Calls a tool. Its result is available as `{{id.…}}` |
| foreach | `{"id", "foreach": "{{list}}", "as": "m", "max": N, "steps": [...]}` | Runs `steps` for each item (at most `max`). The result is `{"items": [{stepId: result}, ...]}` |
| repeat | `{"id", "repeat": {"max": N, "until": condition}, "steps": [...]}` | Runs `steps` until the condition holds (checked after each pass, at most `max` passes). The result is `{"iterations", "last"}` |
| stop | `{"id", "stop": "mensaje"}` | Ends the run on purpose and reports the message |

Any step can carry `"when": condition`, so it only runs if the condition holds. A skipped step has no result, so a later reference to it fails the run.

### References

| Reference | Value |
|---|---|
| `{{param.tienda}}` | A workflow parameter |
| `{{buscar.messages.0.id}}` | A field of an earlier step's result: a dotted path where numbers index lists |
| `{{m.id}}` | The current item inside a `foreach` that names it `m` |
| `{{date:today+1}}` | A date computed when the workflow runs |

A string that is exactly one reference keeps the value's type, so a list stays a list. A reference inside longer text is inserted as text.

**Date expressions:** `<base>[ HH:MM[:SS]][|<PHP format>]`, evaluated in `app.assistant_timezone`.
- **Bases:** `today`, `today±N` (days), `now`, `now±N(m|h|d)`, or a weekday (`lunes`…`domingo`, `monday`…`sunday`), meaning the next one, today included.
- **Default format:** `Y-m-d`, or `Y-m-d\TH:i` when a time is given or the base is `now`.

### Conditions

Conditions are deterministic checks over run data. No model decides an edge at run time.

| Condition | Holds when |
|---|---|
| `{"empty": "{{x}}"}` / `{"not_empty": …}` | The value is null, `""` or `[]`. A missing field counts as empty |
| `{"eq": ["{{x}}", v]}` / `ne` | Equal (case-insensitive for text, numeric for numbers) |
| `{"gt": ["{{x}}", n]}` / `lt` | Numeric comparison |
| `{"contains": ["{{x}}", "texto"]}` | Case-insensitive substring |
| `{"all": [...]}`, `{"any": [...]}`, `{"not": {...}}` | Combinations |

## Checking a graph without running it

`GraphValidator` reports **problems**, which make a graph unusable, and **warnings**:

- Every node has one kind and a unique id.
- Every tool exists and may be used in a workflow (`confirmar_accion`, `guardar_flujo` and other `flujo_*` tools may not), and its arguments fit its schema.
- Every reference points to a declared parameter, a valid date expression, the current loop item, or a field of an earlier step's **declared output** (`Contracts\DescribesOutput`). Its type must fit the argument it fills.
- Loops have a `max` (1–20), aren't nested, and the graph has at most 15 nodes.
- **Warning:** an external tool (one that affects others) whose arguments use run-time results. That call is approved on its own, with its real values, when the run reaches it (see "Execution policy").
- **Warning:** a fixed value in an `…_id` argument. It was probably copied from an earlier result instead of referenced.

## Running and dry-running

`GraphRunner` resolves references, evaluates conditions, walks loops and passes each call to a step executor:

- **Live** (default): calls the tool.
- **Dry** (`GraphRunner::dry()`): read-only tools run for real. Effect tools only validate their arguments and describe the call (`ToolDryRun`), unless they implement `DryRunnable`. Steps that depend on an effect step's result can't be checked in a dry run.

The result is a `RunResult`: `done`, `stopped` or `failed`. A failure names the step, the error and the reason.

`GraphDescriber` turns a graph into plain Spanish, one line per step, from each tool's `describe()`. This is what approval questions and plan summaries show.

## Execution policy

Live runs go through `WorkflowEngine`. It records every run, live or dry, as a `WorkflowRun` with its step log (never deleted), and passes each call to `StepPolicy`:

| Situation | What happens |
|---|---|
| Arguments don't fit the tool's schema | The tool isn't called; the step fails with `invalid_arguments` (repair can fix this) |
| A read-only step fails with a temporary error (`workflows.transient_errors`, or a dropped connection) | It is retried with backoff, up to `workflows.read_attempts` times |
| A step with an effect fails | It is never retried |
| A failed run is resumed | Effect steps that completed in it are **reused**, not repeated (idempotency per run and step path). Read steps run again for fresh data |
| An external step whose arguments use run-time results (an email subject, a found id) | It goes through the approval gate with its **resolved** arguments. The user approves the real call, and the run stops there (`waiting_approval`). The steps after it don't run in that run |
| Any other external step | The run's own approval covers it, and it is written to the action audit (`workflow_run:<id>`) |
| An empty result | Not an error. Use a condition (`when`, `stop`) for it |

A workflow counts as external as a whole (one approval before the run) only when one of its external steps uses no run-time data, so nothing is asked twice.

**Health:** a successful run resets `workflows.consecutive_failures`. After `workflows.failures_before_repair` failures in a row (default 2), the workflow becomes `needs_repair` and is hidden from the brain until it is repaired.

## Planning

For a request that needs several chained tools, or something the user wants to repeat, the brain calls `planificar_flujo` with the whole request and every detail it knows. The tool is always offered, except on plain chat. `Planner` then:

1. Asks Laya whether a **saved workflow** already does this, as a choice over the saved workflows' descriptions. If it is sure, the brain is told to run that workflow instead.
2. Routes the objective with Laya. The routed tools head the **catalog** (args with types, and the declared output fields) that the brain plans from. The catalog lists every routable tool: plans often cross branches (the calendar, then travel times), and this is a one-off call that costs the chat context nothing.
3. Asks the brain for `{nombre, descripcion, parametros, grafo}`, with JSON constrained by a schema of the step shape (`StructuredChatModel`: llama-server `json_schema`, Ollama `format`).
4. Validates and dry-runs the graph, using each parameter's value from the request as `ejemplo`. Validation problems, or a dry-run failure that means the graph is wrong (`invalid_arguments`, `reference_failed`, …), go back to the brain for a corrected graph, up to `workflows.plan_attempts` (3) answers in all. Missing data (`no_result`, `google_not_connected`) is reported, not repaired. A slip small models make, `{"tool": "stop"}`, is turned into a stop step.
5. Stores the plan as a `WorkflowPlan` (pending, append-only; a newer plan in the session supersedes it) and returns the steps in plain words, plus what the dry run found (`ensayo`).

The brain explains the steps in functional terms and asks. `aprobar_plan` is offered while a plan waits, and records the answer:
- **Approval** counts only as the owner's own clear yes (`ConfirmarAccion::isAffirmative`), typed in the same session after the plan was shown.
- **On approval** (`PlanApproval`), the plan runs live with the request's values. When the run works, it is saved as a workflow, so next time it runs without planning.
- **In that first run, every external step still goes through the approval gate:** a server-written summary of the exact call, a phone notification, and an owner-typed yes. The yes that approved the plan answered the brain's paraphrase, which content the brain had read could have steered. Later runs of the saved workflow are approved with `GraphDescriber`'s own summary.
- **A "no"** rejects the plan, and the brain asks what to change and plans again.

Measured on 2026-11-30 against the live Qwen3.5-9B and Laya, with three Spanish requests (web search plus a note, Amazon emails to tracking, tomorrow's appointments to travel times): every plan validated, in 1–3 answers and 5–17 s. With only Laya's routed tools in the catalog, the cross-branch request produced a plan that was valid but wrong, which is why the catalog is full.

## Repair

When a saved workflow fails because of **its own graph**, its result comes back with a proposed fix under `reparacion`. Graph failures are `invalid_arguments`, `reference_failed`, `not_a_list`, `unknown_tool` (the tool was removed) and `execution_failed`. Missing data (`no_result`, a service down) isn't the graph's fault and isn't repaired.

`WorkflowRepair` asks the planner for a corrected graph. It passes the current graph and parameters, the step that failed and why, and the failed run's parameter values, which are used to rehearse the fix. The fix is a `WorkflowPlan` linked to the workflow (`workflow_id`). The brain explains what failed and what changes, and the user approves it with `aprobar_plan` like any plan. One pending repair per workflow and session is reused rather than planned again.

**Applying an approved repair** (`PlanApproval`):
- It **resumes the failed run**. Effect steps that completed there are reused, but only when the same tool sits at the same path, since a repaired graph may have moved things.
- When the run works, the old graph is kept as a `WorkflowVersion` (immutable), and the workflow gets the new graph, `version + 1`, `active` status and a zeroed failure count. The vault copy is rewritten.

A workflow hidden as `needs_repair` or `broken` is still found by the planner's "already saved?" check. Asking for it again proposes a repair of it instead of a duplicate.

## Saving a turn as a workflow

After a successful turn with two or more tool calls, Skynet offers to save it (`WorkflowRecorder`). The offer keeps each call's result. `RecordedTurn` turns the calls into a graph that generalises:

1. Values the user names become parameters (`{{param.ciudad}}`).
2. A value an earlier step returned becomes a reference to it. The message id `leer_correo` used becomes `{{paso1.messages.0.id}}`, so the next run reads the new first email instead of the old one. This applies to strings of 6+ characters, or to any value in an `…_id` argument. Into a step with an effect, only ids are bound: free text the user saw stays fixed, never run-time data.
3. A date within 31 days of the turn becomes relative. A saved "mañana" stays tomorrow, in the same format.

The graph is validated before saving. `workflows.steps` keeps the flat list of calls for the "already saved" signature.

Workflows saved before graphs existed have no `graph` column value. They are read as a linear graph (`Workflow::graph()`), with their old `{{name}}` placeholders becoming `{{param.name}}`. They still replay literal ids, and the validator warns about those.
