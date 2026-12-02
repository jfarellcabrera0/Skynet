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

];
