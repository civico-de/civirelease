<?php

declare(strict_types=1);

namespace Crel;

/** Wrong invocation; the CLI prints the message and exits 2. */
final class UsageError extends \RuntimeException
{
}

/** An input or an external step failed; the CLI prints the message and exits 1. */
final class Failure extends \RuntimeException
{
}
