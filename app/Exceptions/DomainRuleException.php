<?php

namespace App\Exceptions;

use DomainException;

/**
 * A domain rule the request broke, with a message for the person who sent
 * it, in Italian. bootstrap/app.php turns it into a validation error on
 * `domain`: a redirect back with the message, never a 500 (D35). A plain
 * DomainException, from a library, stays a 500 and is reported.
 *
 * @see docs/review/03-roadmap.md step 1.2
 */
class DomainRuleException extends DomainException {}
