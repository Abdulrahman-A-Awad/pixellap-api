<x-filament-panels::page>
    {{-- While the job runs, the status box refreshes itself every 5 s. --}}
    <div @if ($this->isBusy()) wire:poll.5s="refreshStatus" @endif>
        <x-filament-panels::form wire:submit="save">
            {{ $this->form }}

            <x-filament-panels::form.actions :actions="$this->getFormActions()" />
        </x-filament-panels::form>
    </div>
</x-filament-panels::page>
