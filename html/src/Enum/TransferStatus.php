<?php

namespace App\Enum;

enum TransferStatus: string
{
    case Success = 'success';
    case Error = 'error';
}
