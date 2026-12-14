<?php

declare(strict_types=1);

namespace SchoolAdministration\Check;

/** Severity of a finding: error (red) or warning (yellow). */
enum Severity: string
{
    case ERROR = 'error';
    case WARNING = 'warning';
}
