<?php

declare(strict_types=1);

namespace App\Exceptions;

use DomainException;

/**
 * A Mix & Match offer broke a rule; the message is plain text that can be shown to the seller or admin.
 */
class MixMatchOfferException extends DomainException {}
