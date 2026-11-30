<?php

namespace Tests\Feature\LifeOs\Concerns;

use RuntimeException;

/** Raised by GuardsDestructiveDatabase before any destructive DDL is attempted. */
final class UnsafeTestDatabaseException extends RuntimeException {}
