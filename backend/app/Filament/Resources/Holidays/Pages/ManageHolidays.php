<?php

namespace App\Filament\Resources\Holidays\Pages;

use App\Filament\Resources\Holidays\HolidayResource;
use App\Services\BusinessDayService;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;

class ManageHolidays extends ManageRecords
{
    protected static string $resource = HolidayResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('sync_national_holidays')
                ->label('Sync Libur Nasional')
                ->icon('heroicon-o-arrow-path')
                ->color('info')
                ->form([
                    TextInput::make('year')
                        ->label('Tahun')
                        ->numeric()
                        ->required()
                        ->default((int) now()->format('Y'))
                        ->minValue(2024)
                        ->maxValue(2035),
                ])
                ->action(function (array $data) {
                    $result = BusinessDayService::syncNationalHolidays((int) $data['year']);
                    Notification::make()
                        ->title($result['ok'] ? 'Sinkronisasi Berhasil' : 'Sinkronisasi Gagal')
                        ->body($result['message'])
                        ->{$result['ok'] ? 'success' : 'danger'}()
                        ->send();
                }),
            CreateAction::make(),
        ];
    }
}
