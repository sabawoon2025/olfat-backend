<?php

namespace App\Enums;

enum PaymentTransactionType: string
{
    case Payment = 'payment';
    case Credit = 'credit';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
