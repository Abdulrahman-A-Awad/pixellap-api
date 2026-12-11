<?php

declare(strict_types=1);

namespace App\Filament\Resources\ProjectResource\Pages;

use App\Filament\Resources\ProjectResource;
use App\Models\Project;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditProject extends EditRecord
{
    protected static string $resource = ProjectResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('view')
                ->label(__('View on website'))
                ->icon('heroicon-m-arrow-top-right-on-square')
                ->color('gray')
                ->url(fn (Project $record): string => rtrim((string) config('pixellap.frontend_url'), '/').'/en/work/'.$record->slug)
                ->openUrlInNewTab()
                ->visible(fn (Project $record): bool => $record->is_visible),
            Actions\DeleteAction::make(),
        ];
    }

    protected function afterSave(): void
    {
        $record = $this->getRecord();
        if ($record instanceof Project) {
            $record->syncServicesToCategory();
        }
    }
}
