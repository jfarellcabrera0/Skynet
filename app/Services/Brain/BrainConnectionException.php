<?php

namespace App\Services\Brain;

use RuntimeException;

/** The local llama-server brain is unreachable or rejected the request. */
class BrainConnectionException extends RuntimeException
{
    //
}
