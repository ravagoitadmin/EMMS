<?php

namespace App\Filament\Concerns;

use App\Filament\Support\WorkOrderFields;
use Filament\Schemas\Schema;

/**
 * Reloads the whole page every 20 seconds, so its status, details and buttons follow what others do. The tables in
 * its tabs already refresh themselves.
 */
trait RefreshesWorkOrderPage
{
    public function content(Schema $schema): Schema
    {
        return parent::content($schema)->extraAttributes(['wire:poll.'.WorkOrderFields::REFRESH_EVERY => '$refresh'], merge: true);
    }
}
