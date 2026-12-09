<?php

namespace App\Filament\Pages;

use App\Models\FingerprintFleetRun;
use App\Services\FingerprintFleetService;
use Filament\Notifications\Notification;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Throwable;

class FingerprintHistory extends FingerprintBasePage implements HasTable
{
    use InteractsWithTable;

    protected static ?string $title = 'Riwayat Operasi Fingerprint';
    protected static ?string $slug = 'fingerprint/history';
    protected static string $view = 'filament.pages.fingerprint-table';

    public function table(Table $table): Table
    {
        return $table->query(FingerprintFleetRun::query()->with('actor')->withCount([
            'items as total_count',
            'items as active_count' => fn ($q) => $q->whereIn('status', FingerprintFleetService::ACTIVE),
            'items as success_count' => fn ($q) => $q->where('status', 'success'),
            'items as sent_count' => fn ($q) => $q->where('status', 'sent'),
            'items as error_count' => fn ($q) => $q->whereIn('status', ['failed', 'timeout', 'uncertain']),
            'items as skipped_count' => fn ($q) => $q->where('status', 'skipped'),
            'items as retryable_count' => fn ($q) => $q->whereIn('status', FingerprintFleetService::RETRYABLE),
        ]))->headerActions(\App\Support\MenuXlsx::actions(
                'fingerprinthistory', ['id', 'created_at', 'operation', 'source', 'actor.name', 'total_count', 'active_count', 'success_count', 'sent_count', 'error_count', 'skipped_count'],
                fn (): bool => static::canAccess(),
            ))
            ->columns([
            Tables\Columns\TextColumn::make('id')->label('Run')->sortable(),
            Tables\Columns\TextColumn::make('created_at')->label('Waktu')->dateTime('d/m/Y H:i:s')->sortable(),
            Tables\Columns\TextColumn::make('operation')->label('Operasi')->formatStateUsing(fn ($state) => FingerprintFleetService::OPERATIONS[$state] ?? $state)->badge(),
            Tables\Columns\TextColumn::make('source')->label('Sumber')->badge(),
            Tables\Columns\TextColumn::make('actor.name')->label('Operator')->placeholder('Sistem'),
            Tables\Columns\TextColumn::make('progress')->label('Progres')->state(fn (FingerprintFleetRun $record) => ($record->total_count - $record->active_count).'/'.$record->total_count),
            Tables\Columns\TextColumn::make('success_count')->label('Berhasil')->color('success'),
            Tables\Columns\TextColumn::make('sent_count')->label('Reboot dikirim')->color('info'),
            Tables\Columns\TextColumn::make('error_count')->label('Bermasalah')->color('danger'),
            Tables\Columns\TextColumn::make('skipped_count')->label('Dilewati'),
        ])->filters([
            Tables\Filters\SelectFilter::make('operation')->options(FingerprintFleetService::OPERATIONS),
            Tables\Filters\SelectFilter::make('source')->options(['manual'=>'Manual','individual'=>'Individual','scheduled'=>'Terjadwal','legacy'=>'Legacy','retry'=>'Retry']),
        ])->actions([
            Tables\Actions\Action::make('details')->label('Detail')->icon('heroicon-o-eye')->tooltip('Lihat hasil dan status per mesin.')
                ->modalHeading(fn ($record) => 'Run #'.$record->id)
                ->modalContent(function (FingerprintFleetRun $record) {
                    abort_unless(static::canAccess(), 403);
                    return view('filament.pages.modals.fingerprint-run', ['run' => $record]);
                })->modalWidth('7xl')->modalSubmitAction(false)->modalCancelActionLabel('Tutup'),
            Tables\Actions\Action::make('retry')->label('Retry Failed')->icon('heroicon-o-arrow-path')->tooltip('Ulangi operasi non-reboot pada perangkat gagal saja.')
                ->visible(fn ($record) => $record->operation !== 'reboot' && $record->retryable_count > 0)
                ->requiresConfirmation()->action(function (FingerprintFleetRun $record): void {
                    abort_unless(static::canAccess(), 403);
                    try {
                        $result = app(FingerprintFleetService::class)->retry($record->id, auth()->user());
                        Notification::make()->title('Retry dicatat')->body("{$result['queued']} diantrikan, {$result['skipped']} dilewati.")->success()->send();
                    } catch (Throwable $e) {
                        report($e);
                        Notification::make()->title('Retry tidak dapat dijadwalkan')->danger()->send();
                    }
                }),
        ])->defaultSort('id', 'desc')->poll('10s')->paginated([10,25,50]);
    }
}
