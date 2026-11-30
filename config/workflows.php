<?php

return [

    // Saved workflows exposed as tools at once (most used first). With tool
    // routing on, only the one Laya picks reaches the brain; with it off (or
    // when routing widens), each adds a definition to the call.
    'max_tools' => (int) env('WORKFLOWS_MAX_TOOLS', 8),

    // Graph limits (docs/workflows.md): nodes per graph, nesting depth (2 =
    // loops allowed, but no loop inside a loop) and iterations per loop.
    'max_steps' => (int) env('WORKFLOWS_MAX_STEPS', 15),
    'max_depth' => 2,
    'max_loop_iterations' => (int) env('WORKFLOWS_MAX_LOOP_ITERATIONS', 20),

    // A recorded literal date within this many days of the recording is
    // saved as a relative date expression ("mañana" stays tomorrow).
    'relative_date_window_days' => 31,

    // Execution policy (App\Workflows\StepPolicy). Read-only steps retry
    // these errors (plus dropped connections) up to read_attempts times;
    // steps with effects never retry.
    'read_attempts' => 3,
    'retry_backoff_ms' => [200, 800],
    'transient_errors' => ['connection_failed', 'google_api_error', 'opencode_unavailable', 'timeout'],

    // Brain answers the planner may use for one plan (the first plus fixes
    // after validation problems or a dry-run plan bug).
    'plan_attempts' => 3,

    // Failed runs in a row before a workflow is hidden as needing repair.
    'failures_before_repair' => 2,

];
