<?php

return [

    // Saved workflows exposed as tools at once (most used first). With tool
    // routing on, only the one Laya picks reaches the brain; with it off (or
    // when routing widens), each adds a definition to the call.
    'max_tools' => (int) env('WORKFLOWS_MAX_TOOLS', 8),

];
