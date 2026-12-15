<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain;

use LogicException;

/**
 * Raised by the FormSchema model when code tries to change or delete a
 * published or archived version. A bug, never a user error (Actions never do
 * this), so it is not mapped to an HTTP status.
 */
final class ImmutableFormSchema extends LogicException {}
