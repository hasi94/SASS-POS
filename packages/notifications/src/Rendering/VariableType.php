<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Rendering;

/**
 * The four types a template variable may declare (AC-32). What each one
 * accepts is {@see VariableRules}' business; this enum only names them, so a
 * template's declaration and the rule that checks a value read the same
 * list.
 */
enum VariableType: string
{
    case String = 'string';
    case Number = 'number';
    case Date = 'date';
    case Url = 'url';
}
