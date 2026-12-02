<?php

namespace App\Filament\Resources\AssetTypes\Pages;

use App\Filament\Resources\AssetTypes\AssetTypeResource;
use App\Support\AssetTypeCatalog;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;

class CreateAssetType extends CreateRecord
{
    protected static string $resource = AssetTypeResource::class;

    /** Kode jenis dibuat dari nama ("Vibro Roller" → vibro_roller) — tersimpan di assets.type. */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['code'] = AssetTypeCatalog::codeFor(Filament::getTenant()->getKey(), (string) $data['name']);
        $data['prefix'] = isset($data['prefix']) ? strtoupper(trim((string) $data['prefix'])) ?: null : null;
        $data['sort'] = 500;

        return $data;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
