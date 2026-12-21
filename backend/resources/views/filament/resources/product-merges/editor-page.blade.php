<x-filament-panels::page>
    @if(isset($record))
        <livewire:product-merge-editor :productMerge="$record" :readOnly="$this instanceof \Filament\Resources\Pages\ViewRecord" />
    @else
        <livewire:product-merge-editor />
    @endif
</x-filament-panels::page>
