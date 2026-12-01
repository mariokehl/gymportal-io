<?php

namespace App\Services\BeIn;

use RuntimeException;

/**
 * The member is not allowed to receive a be-in code right now.
 */
class BeInAccessDeniedException extends RuntimeException {}
