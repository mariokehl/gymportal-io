<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A membership that cannot be resumed (any more), with the reason from
 * MembershipService::checkResumeEligibility() as message.
 */
class MembershipNotResumableException extends RuntimeException {}
