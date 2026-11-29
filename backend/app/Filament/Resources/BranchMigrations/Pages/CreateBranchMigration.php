<?php

namespace App\Filament\Resources\BranchMigrations\Pages;

use App\Filament\Resources\BranchMigrations\BranchMigrationResource;
use App\Services\BranchMigrationImportParserService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Auth;

class CreateBranchMigration extends CreateRecord
{
    protected static string $resource = BranchMigrationResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['created_by'] = Auth::id();
        $data['status'] = 'ANALYZING';
        return $data;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->record]);
    }

    protected function afterCreate(): void
    {
        try {
            /** @var BranchMigrationImportParserService $parser */
            $parser = app(BranchMigrationImportParserService::class);
            $parser->initializeAnalysis($this->record);

            Notification::make()
                ->title('Sesi Migrasi Dimulai')
                ->body("Pemetaan kolom disimpan ({$this->record->total_rows} baris terdeteksi). Memulai analisis pencocokan...")
                ->info()
                ->send();
        } catch (\Throwable $e) {
            $this->record->updateQuietly([
                'status' => 'FAILED',
                'error_message' => $e->getMessage(),
            ]);

            Notification::make()
                ->title('Gagal Menginisialisasi Berkas')
                ->body('Terjadi kesalahan: ' . $e->getMessage())
                ->danger()
                ->send();
        }
    }
}
