<?php

declare(strict_types=1);

namespace App\Filament\Resources\MarketSettingResource\Pages;

use App\Filament\Resources\MarketSettingResource;
use Filament\Resources\Pages\ListRecords;

class ListMarketSettings extends ListRecords
{
    protected static string $resource = MarketSettingResource::class;
}
