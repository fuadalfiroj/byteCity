<?php
declare(strict_types=1);

namespace NightWatch\Compiler;

use Exception;

/**
 * Thrown when a ruleset text cannot be compiled into an exact rule AST.
 */
final class CompilationFailedException extends Exception
{
}
