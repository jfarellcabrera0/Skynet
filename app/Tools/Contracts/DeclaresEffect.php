<?php

namespace App\Tools\Contracts;

use App\Approvals\Effect;

/**
 * A tool that changes something. Tools without it are read-only.
 *
 * describe() (from DescribesCall) is the line shown when asking for approval
 * ("Crear el evento «Cena» el viernes 5 a las 21:00").
 */
interface DeclaresEffect extends DescribesCall
{
    public function effect(): Effect;
}
