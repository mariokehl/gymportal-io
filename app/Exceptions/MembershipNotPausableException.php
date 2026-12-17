<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A membership that cannot be paused (any more), with the reason from
 * MembershipService::checkPauseEligibility() as message.
 */
class MembershipNotPausableException extends RuntimeException {}
