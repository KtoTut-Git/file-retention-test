<?php

namespace App\Enums;

enum FileAction: string
{
    case Upload = 'upload';
    case Delete = 'delete';
}
