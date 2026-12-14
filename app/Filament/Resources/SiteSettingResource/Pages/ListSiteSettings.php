<?php

declare(strict_types=1);

namespace App\Filament\Resources\SiteSettingResource\Pages;

use App\Filament\Resources\SiteSettingResource;
use App\Models\SiteSetting;
use Filament\Resources\Pages\ListRecords;

class ListSiteSettings extends ListRecords
{
    protected static string $resource = SiteSettingResource::class;

    public function mount(): void
    {
        parent::mount();

        // There is one store settings record: open it instead of a one-row list.
        if ($record = SiteSetting::query()->first()) {
            $this->redirect(SiteSettingResource::getUrl('edit', ['record' => $record, 'tab' => request()->query('tab')]));
        }
    }
}
