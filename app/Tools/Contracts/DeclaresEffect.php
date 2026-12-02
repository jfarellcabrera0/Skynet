<?php

namespace App\Tools\Contracts;

use App\Approvals\Effect;

/**
 * A tool that changes something. Tools without it are read-only.
 */
interface DeclaresEffect
{
    public function effect(): Effect;

    /**
     * One line, in Spanish, describing what this call would do, shown when
     * asking for approval ("Crear el evento «Cena» el viernes 5 a las 21:00").
     *
     * @param  array<string, mixed>  $args
     */
    public function describe(array $args): string;
}
