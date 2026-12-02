<?php

namespace App\Approvals;

/**
 * What running a tool can affect.
 *
 * - Read: nothing changes.
 * - Internal: only Skynet's own memory or schedule changes; runs on its own.
 * - External: affects other people or services (a calendar invite, an
 *   email); stops for the owner's approval unless pre-approved.
 */
enum Effect: string
{
    case Read = 'read';
    case Internal = 'internal';
    case External = 'external';
}
