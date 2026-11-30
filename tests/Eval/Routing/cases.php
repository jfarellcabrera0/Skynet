<?php

/*
| Routing eval cases (RoutingEvalTest, live Laya). Each case is
| [message, expected leaf path or 'ninguna', optional previous turn].
|
| When you add a tool, add 2-3 messages for its leaf here, phrased the way
| you would actually ask, and re-run the whole file: new criteria can pull
| messages away from the neighbouring leaves.
*/

return [
    // agenda
    ['¿Tengo algo en la agenda mañana por la tarde?', 'agenda.consultar'],
    ['¿Qué reuniones tengo esta semana?', 'agenda.consultar'],
    ['Apunta cena con Ana el viernes a las 21', 'agenda.crear'],
    ['Crea una reunión el lunes a las 10', 'agenda.crear'],
    ['Avísame 3 días antes de los cumpleaños', 'agenda.avisos'],

    // correo
    ['¿Qué pone el último email de mi jefe?', 'correo.leer'],
    ['¿Tengo correos nuevos de Hacienda?', 'correo.leer'],
    ['¿Ha llegado ya mi paquete de Amazon?', 'correo.pedidos'],

    // lugares
    ['¿Dónde estuve el sábado?', 'lugares.historial'],
    ['Esto es mi casa', 'lugares.nombrar'],
    ['¿Cuánto tardo en llegar al aeropuerto?', 'lugares.ruta'],
    ['¿A qué hora salgo para llegar a las 9 a la oficina?', 'lugares.ruta'],

    // conocimiento
    ['¿Qué dicen mis notas sobre Docker?', 'conocimiento.notas'],
    ['Guarda una nota con esto', 'conocimiento.guardar'],
    ['Busca en internet quién fue Alan Turing', 'conocimiento.web'],
    ['¿Cuál es la capital de Australia?', 'conocimiento.web'],

    // memoria, sistema
    ['Recuerda que no me gusta el picante', 'memoria'],
    ['¿Cómo van mis agentes de OpenCode?', 'sistema'],

    // no tool
    ['Hola, ¿qué tal estás?', 'ninguna'],
    ['Gracias, eso es todo', 'ninguna'],

    // follow-ups
    ['A las 9', 'agenda.crear', ['Apunta la cena con Ana el viernes', '¿A qué hora es la cena?', ['agenda.crear']]],
    ['Sí, guárdalo', 'conocimiento.guardar', ['¿Quién fue Ada Lovelace?', 'Fue una matemática británica. ¿Quieres que apunte en Obsidian lo que has aprendido?', ['conocimiento.web']]],
];
