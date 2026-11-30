<?php

namespace App\Tools\Contracts;

/**
 * Where a tool sits in the routing tree that Laya walks to pick the tools
 * for a turn (config/routing.php, docs/tool-routing.md).
 *
 * Each route is a path: "domain.leaf" for domains with leaves, or just
 * "domain" for single-leaf domains. A tool may sit in several leaves, e.g.
 * buscar_correos sits in correo.leer and correo.pedidos because both need
 * it to find a message id first. "auto.<condition>" injects the tool when a
 * state condition holds instead of asking Laya (see ToolRouter::AUTO_CONDITIONS).
 *
 * Every registered tool must implement this; RoutingTreeTest fails otherwise.
 */
interface Routable
{
    /** @return list<string> paths such as ['agenda.crear'] or ['memoria'] */
    public function routes(): array;
}
