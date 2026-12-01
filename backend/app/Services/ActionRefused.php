<?php

namespace App\Services;

/**
 * The panel refused an action for a reason the user can act on
 * (in use, not managed, would lock you out...). Rendered as a 422.
 */
class ActionRefused extends \RuntimeException
{
}
