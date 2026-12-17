<?php

namespace App\Filament\Resources\RfidScannerStatuses\Pages;

use App\Filament\Concerns\HasRecordNavigation;
use App\Filament\Resources\RfidScannerStatuses\RfidScannerStatusResource;
use Filament\Resources\Pages\ViewRecord;

class ViewRfidScannerStatus extends ViewRecord
{
    use HasRecordNavigation;

    protected static string $resource = RfidScannerStatusResource::class;
}
