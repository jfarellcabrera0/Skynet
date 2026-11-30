<?php

/*
| Tool routing (docs/tool-routing.md). Before each chat turn, Laya walks this
| tree with a few typed questions so the brain only gets the 1-3 tools the
| turn needs, instead of every definition in the registry.
|
| Tools place themselves in the tree with Contracts\Routable::routes(). This
| file holds only the Spanish text Laya reads: one criteria line per domain
| and per leaf. A domain or leaf with no tools is left out of the questions
| automatically, so declaring a branch here before its tools exist is fine.
*/

return [

    // Off: every tool goes to the brain on every turn (the old behaviour).
    'enabled' => (bool) env('TOOL_ROUTING', true),

    // Laya (laya-serve) through the loopback gateway.
    'decision' => [
        'base_url' => env('DECISION_URL', 'http://127.0.0.1:5190/decision'),
        'model' => env('DECISION_MODEL'),
        'connect_timeout' => (int) env('DECISION_CONNECT_TIMEOUT', 2),
        'timeout' => (int) env('DECISION_TIMEOUT', 5),
    ],

    'thresholds' => [
        // A choice counts only if its top probability reaches choice_min and
        // beats the runner-up by choice_margin. Otherwise the router widens.
        // 0.8 measured best on the routing eval (2026-11-30): Laya's wrong
        // picks mostly land at 0.6-0.87, its right ones at 0.95+; 0.55 let 4
        // wrong routes through, 0.9 widened half of the right ones.
        'choice_min' => (float) env('ROUTING_CHOICE_MIN', 0.8),
        'choice_margin' => (float) env('ROUTING_CHOICE_MARGIN', 0.2),
        // Yes/no questions (varias_cosas, continua_tema).
        'noul_yes' => (float) env('ROUTING_NOUL_YES', 0.7),
    ],

    // How much of the previous turn Laya sees, per side.
    'context_char_cap' => 300,

    // Multi-request messages: the brain splits them, Laya routes each part.
    'decompose' => [
        'enabled' => (bool) env('ROUTING_DECOMPOSE', true),
        'max_requests' => 3,
    ],

    // Guard rails, checked by RoutingTreeTest and `php artisan routing:tree`.
    'max_options_per_question' => 7,
    'max_tools_per_leaf' => 4,

    // Domains never offered (comma-separated). "dev" holds the dummy tools.
    'disabled_domains' => array_values(array_filter(array_map('trim', explode(',', (string) env('ROUTING_DISABLED_DOMAINS', 'dev'))))),

    // Criteria for the "no tool" option of the first question.
    'none_criteria' => 'saludo, charla, gracias',

    /*
    | domain => [
    |     'criteria' => what Laya reads for this option,
    |     'leaves'   => [leaf => criteria] (omit for a single-leaf domain),
    |     'dynamic'  => true: leaves come from the tools themselves, with their
    |                   description as criteria (saved workflows),
    | ]
    |
    | Keep criteria SHORT, comma-separated keywords. Measured on Laya
    | multilingual (2026-11-30, 16 Spanish messages): keywords picked the
    | right domain 14/16 at ~135 ms; full sentences 8/16 and long keyword
    | lists 11/16, both slower. Check changes with `routing:try --raw` and
    | the routing eval (LAYA_EVAL=1).
    */
    'domains' => [

        'agenda' => [
            'criteria' => 'calendario, eventos, citas, cumpleaños, reuniones',
            'leaves' => [
                'consultar' => 'ver eventos, qué tengo',
                'crear' => 'apuntar o crear un evento',
                'avisos' => 'antelación de los avisos',
            ],
        ],

        'correo' => [
            'criteria' => 'emails, Gmail, paquetes de Amazon',
            'leaves' => [
                'leer' => 'leer o buscar emails',
                'pedidos' => 'paquetes y pedidos de Amazon',
            ],
        ],

        'lugares' => [
            'criteria' => 'ubicación, lugares, nombrar un sitio, rutas, cuánto se tarda',
            'leaves' => [
                'historial' => 'dónde estuve',
                'nombrar' => 'nombrar un sitio',
                'ruta' => 'cuánto se tarda, cuándo salir',
            ],
        ],

        'conocimiento' => [
            'criteria' => 'notas de Obsidian, guardar nota, buscar en internet',
            'leaves' => [
                'notas' => 'buscar en mis notas',
                'guardar' => 'guardar una nota',
                'web' => 'buscar en internet',
            ],
        ],

        'memoria' => [
            'criteria' => 'recordar gustos y preferencias',
        ],

        'sistema' => [
            'criteria' => 'OpenCode, agentes de programación',
        ],

        'flujo' => [
            'criteria' => 'repetir un flujo guardado',
            'dynamic' => true,
        ],

        'dev' => [
            'criteria' => 'pruebas: sumar, hora del servidor, tiempo de prueba',
            'leaves' => [
                'hora' => 'la hora o la fecha',
                'suma' => 'sumar dos números',
                'tiempo' => 'el tiempo en una ciudad',
            ],
        ],

    ],

];
