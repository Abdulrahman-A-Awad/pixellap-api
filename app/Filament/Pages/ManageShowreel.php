<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Support\Fields;
use App\Filament\Support\NavGroup;
use App\Jobs\ProcessShowreel;
use App\Models\Setting;
use App\Models\Showreel;
use App\Support\VideoUrl;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\HtmlString;

/**
 * Settings → Showreel: the master video (MP4 / MOV, up to 500 MB), where the muted teaser starts, the
 * optional EN | AR title / subtitle and the "Show on the home page" switch. Saving a new master (or a new
 * teaser start) queues App\Jobs\ProcessShowreel; the status box refreshes itself while it runs.
 * Same access as Site settings (Shield "page_ManageSettings").
 *
 * @property Form $form
 */
class ManageShowreel extends Page implements HasForms
{
    use InteractsWithForms;

    /** 500 MB, in KB (Filament / Livewire). Nginx + PHP allow it on /livewire/upload-file only. */
    public const MAX_KB = 500 * 1024;

    protected static ?string $navigationIcon = 'heroicon-o-film';

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'showreel';

    protected static string $view = 'filament.pages.manage-showreel';

    /** @var array<string, mixed> */
    public ?array $data = [];

    public Showreel $record;

    public static function canAccess(): bool
    {
        return ManageSettings::canAccess();
    }

    public static function getNavigationGroup(): ?string
    {
        return __(NavGroup::SETTINGS);
    }

    public static function getNavigationLabel(): string
    {
        return __('Showreel');
    }

    public function getTitle(): string
    {
        return __('Showreel');
    }

    public function mount(): void
    {
        $this->record = Showreel::current();
        $this->form->fill($this->record->attributesToArray());
    }

    public function form(Form $form): Form
    {
        return $form
            ->model($this->record)
            ->statePath('data')
            ->columns(3)
            ->schema([
                Section::make(__('Video'))
                    ->columnSpan(['default' => 3, 'lg' => 2])
                    ->schema([
                        SpatieMediaLibraryFileUpload::make('source')
                            ->collection('source')
                            ->label('Showreel video')
                            ->acceptedFileTypes(Showreel::SOURCE_MIMES)
                            ->maxSize(self::MAX_KB)
                            // Never download the master to preview it.
                            ->previewable(false)
                            ->openable()
                            ->helperText(__('MP4 or MOV, up to 500 MB, with sound. The website gets a short silent loop, a full 1080p / 720p version and a poster, made automatically after you save.')),
                        TextInput::make('teaser_start')
                            ->label('Silent loop starts at (seconds)')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(36000)
                            ->step(0.5)
                            ->default(0)
                            ->helperText(__('The 15-second muted loop that plays on the home page starts here. 0 = the beginning.')),
                        Placeholder::make('status')
                            ->label('Processing')
                            ->content(fn (): HtmlString => $this->statusHtml()),
                    ]),
                Section::make(__('On the home page'))
                    ->columnSpan(['default' => 3, 'lg' => 1])
                    ->schema([
                        Toggle::make('is_enabled')
                            ->label('Show showreel section on the home page')
                            ->helperText(__('It appears once processing has finished. Turn off to hide it without deleting the video.')),
                        Placeholder::make('youtube')
                            ->label('“Watch on YouTube” link')
                            ->content(fn (): HtmlString => $this->youtubeHtml()),
                    ]),
                Section::make(__('Text (optional)'))
                    ->description(__('English and Arabic side by side. Empty = no heading above the video.'))
                    ->columnSpanFull()
                    ->schema([
                        Fields::bilingual('title', 'Title', maxLength: 120),
                        Fields::bilingual('subtitle', 'Short text', 'textarea', rows: 2, tap: fn ($field) => $field->maxLength(240)),
                    ]),
            ]);
    }

    public function save(): void
    {
        $before = ['source' => $this->record->getFirstMedia('source')?->id, 'start' => (float) $this->record->teaser_start];
        $state = $this->form->getState(); // also saves the upload (media relationship)

        $this->record->fill([
            'title' => $state['title'] ?? null,
            'subtitle' => $state['subtitle'] ?? null,
            'is_enabled' => (bool) ($state['is_enabled'] ?? false),
            'teaser_start' => (float) ($state['teaser_start'] ?? 0),
        ])->save();

        $this->record->refresh();
        $source = $this->record->getFirstMedia('source');
        $changed = $source !== null && ($source->id !== $before['source'] || (float) $this->record->teaser_start !== $before['start']);

        if ($source === null) {
            $this->record->forceFill(['status' => Showreel::STATUS_EMPTY, 'error' => null, 'source_media_id' => null])->save();
        } elseif ($changed) {
            $this->queue();
        }

        Notification::make()->success()->title(__('Showreel saved'))
            ->body($changed ? __('Processing started. It can take a few minutes; this page updates itself.') : null)
            ->send();
    }

    /** Re-run processing for the current master (e.g. after a failure). */
    public function reprocess(): void
    {
        if ($this->record->getFirstMedia('source') === null) {
            return;
        }
        $this->queue();
        Notification::make()->success()->title(__('Processing started.'))->send();
    }

    private function queue(): void
    {
        $source = $this->record->getFirstMedia('source');
        if ($source === null) {
            return;
        }
        $this->record->forceFill(['status' => Showreel::STATUS_QUEUED, 'error' => null])->save();
        ProcessShowreel::dispatch($source->id);
    }

    /** Polled by the view while busy (refreshes the status box). */
    public function refreshStatus(): void
    {
        $this->record->refresh();
    }

    public function isBusy(): bool
    {
        return $this->record->isBusy();
    }

    private function statusHtml(): HtmlString
    {
        $r = $this->record;
        [$label, $class] = match ($r->status) {
            Showreel::STATUS_QUEUED => [__('Waiting to start'), 'px-status px-status--busy'],
            Showreel::STATUS_PROCESSING => [__('Processing: making the loop, full versions and poster'), 'px-status px-status--busy'],
            Showreel::STATUS_READY => [__('Ready'), 'px-status px-status--ok'],
            Showreel::STATUS_FAILED => [__('Processing failed'), 'px-status px-status--fail'],
            default => [__('No video yet'), 'px-status'],
        };
        $html = '<span class="'.$class.'">'.e($label).'</span>';

        if ($r->status === Showreel::STATUS_READY && $r->duration) {
            $size = collect(Showreel::OUTPUTS)
                ->mapWithKeys(fn (string $c): array => [$c => $r->getFirstMedia($c)?->size ?? 0]);
            $mb = fn (int $bytes): string => number_format($bytes / 1048576, 1).' MB';
            $html .= '<p class="px-muted">'.e(sprintf(
                '%s | %s×%s | %s %s, 1080p %s, 720p %s',
                gmdate($r->duration >= 3600 ? 'H:i:s' : 'i:s', (int) round($r->duration)),
                $r->width ?? '?', $r->height ?? '?',
                __('loop'), $mb((int) $size['teaser_mp4']), $mb((int) $size['full_1080']), $mb((int) $size['full_720']),
            )).'</p>';
        }
        if ($r->status === Showreel::STATUS_FAILED && $r->error) {
            $html .= '<p class="px-muted">'.e(__('Try again with “Process again”, or upload another file.')).'</p>'
                .'<pre class="px-error">'.e(mb_substr($r->error, -600)).'</pre>';
        }
        if ($r->is_enabled && ! $r->isPlayable()) {
            $html .= '<p class="px-muted">'.e(__('The section is switched on but stays hidden until processing is ready.')).'</p>';
        }

        return new HtmlString($html);
    }

    private function youtubeHtml(): HtmlString
    {
        $url = (string) Setting::get('showreel_url');
        $text = VideoUrl::parse($url) !== null
            ? '<a href="'.e($url).'" target="_blank" rel="noopener" class="px-link" dir="ltr">'.e($url).'</a>'
            : '<span class="px-muted">'.e(__('Not set.')).'</span>';
        $settings = ManageSettings::getUrl();

        return new HtmlString($text.'<p class="px-muted">'.e(__('Shown under the video when set: Site settings → General → Showreel link.'))
            .' <a href="'.e($settings).'" class="px-link">'.e(__('Site settings')).'</a></p>');
    }

    /** @return list<Action> */
    protected function getFormActions(): array
    {
        return [Action::make('save')->label(__('Save'))->submit('save')];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('reprocess')
                ->label(__('Process again'))
                ->icon('heroicon-m-arrow-path')
                ->color('gray')
                ->requiresConfirmation()
                ->visible(fn (): bool => $this->record->getFirstMedia('source') !== null && ! $this->record->isBusy())
                ->action(fn () => $this->reprocess()),
        ];
    }
}
