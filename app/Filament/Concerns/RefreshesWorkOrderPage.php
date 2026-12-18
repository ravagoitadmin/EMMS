<?php

namespace App\Filament\Concerns;

use Filament\Schemas\Schema;

/**
 * Reloads the whole page every 30 seconds, so its status, details and buttons follow what others do. The tables in
 * its tabs already refresh themselves.
 */
trait RefreshesWorkOrderPage
{
    public function content(Schema $schema): Schema
    {
        return parent::content($schema)->extraAttributes(['wire:poll.30s' => '$refresh'], merge: true);
    }
}
