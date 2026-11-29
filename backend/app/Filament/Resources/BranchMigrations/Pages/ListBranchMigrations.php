<?php

namespace App\Filament\Resources\BranchMigrations\Pages;

use App\Filament\Resources\BranchMigrations\BranchMigrationResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListBranchMigrations extends ListRecords
{
    protected static string $resource = BranchMigrationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Mulai Sesi Migrasi Baru')
                ->icon('heroicon-o-plus'),
        ];
    }
}

