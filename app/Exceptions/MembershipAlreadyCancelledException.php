<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A membership that got its cancellation from another request first, found
 * when MembershipService::cancelOrdinary() checks again on the locked row.
 */
class MembershipAlreadyCancelledException extends RuntimeException {}
