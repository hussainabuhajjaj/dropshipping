<?php

declare(strict_types=1);

namespace App\Services\AI;

use RuntimeException;

/** The translation provider's account has no credit left; retrying cannot help until it is topped up. */
class TranslationOutOfCreditException extends RuntimeException {}
