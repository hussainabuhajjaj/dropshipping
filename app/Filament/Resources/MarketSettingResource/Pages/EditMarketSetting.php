<?php

declare(strict_types=1);

namespace App\Filament\Resources\MarketSettingResource\Pages;

use App\Filament\Resources\MarketSettingResource;
use Filament\Resources\Pages\EditRecord;

class EditMarketSetting extends EditRecord
{
    protected static string $resource = MarketSettingResource::class;

    public function getTitle(): string
    {
        return 'Market settings: '.strtoupper((string) $this->record->market);
    }
}
