<?php

namespace App\Tools\Contracts;

/**
 * One line, in Spanish and in functional terms, describing what a call does
 * with these arguments ("Buscar emails: from:amazon.com"). Used for approval
 * questions and for the plan summary a user approves before a workflow runs.
 */
interface DescribesCall
{
    /**
     * @param  array<string, mixed>  $args
     */
    public function describe(array $args): string;
}
