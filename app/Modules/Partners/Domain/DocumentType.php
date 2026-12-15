<?php

declare(strict_types=1);

namespace App\Modules\Partners\Domain;

enum DocumentType: string
{
    case Gst = 'gst';
    case Pan = 'pan';
    case Fssai = 'fssai';
    case TradeLicense = 'trade_license';
    case Bank = 'bank';
    case IdProof = 'id_proof';
    case Other = 'other';
}
