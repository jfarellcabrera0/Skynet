<?php

return [

    // Saved workflows exposed as tools at once (most used first). Each one
    // adds a tool definition to every brain call, so keep this small.
    'max_tools' => (int) env('WORKFLOWS_MAX_TOOLS', 8),

];
