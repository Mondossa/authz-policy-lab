<?php

declare(strict_types=1);

namespace App\Enums;

enum PolicyEffect: string
{
    case Allow = 'allow';
    case Deny = 'deny';
}
