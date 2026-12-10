<?php

namespace App\Filament\Pages;

use App\Models\CctvViewGroup;
use App\Support\CctvDevice;
use App\Support\CctvGroups;
use App\Support\MenuXlsx;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

class CctvViewGroups extends Page implements HasTable
{
    use InteractsWithTable;

    protected static bool $shouldRegisterNavigation = false;
    protected static ?string $title = 'Kelompok Live View';
    protected static ?string $slug = 'cctv/groups';
    protected static string $view = 'filament.pages.cctv-table';

    public static function canAccess(): bool
    {
        return CctvDevice::canAccess(auth()->user());
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(),403);
    }

    protected function getHeaderActions(): array
    {
        return [Action::make('back')->label('Kembali ke CCTV Center')->icon('heroicon-o-arrow-left')->url(CctvCenter::getUrl())];
    }

    private static function fields(): array
    {
        return [
            TextInput::make('name')->label('Nama kelompok')->required()->maxLength(100),
            Select::make('device_ids')->label('Kamera')->multiple()->required()->minItems(1)->maxItems(16)
                ->searchable()->preload()->options(fn ()=>CctvGroups::options())
                ->helperText('Pilih 1–16 kamera. Nama, unit, gedung, lantai dan ruangan membantu pencarian.'),
        ];
    }

    public function table(Table $table): Table
    {
        abort_unless(static::canAccess(),403);
        return $table->query(CctvViewGroup::query()->where('user_id',auth()->id()))
            ->headerActions([
                Tables\Actions\Action::make('createGroup')->label('Buat kelompok')->icon('heroicon-o-plus')
                    ->form(self::fields())->action(fn (array $data)=>CctvGroups::save(auth()->user(),$data)),
                ...MenuXlsx::actions('cctv-view-groups',['id','name','camera_ids','created_at','updated_at'],fn ()=>static::canAccess(),
                    fn ()=>static::canAccess(),['name','camera_ids'],function (array $rows): void {
                        foreach ($rows as $row) {
                            $ids = preg_split('/\s*,\s*/',trim((string)($row['camera_ids']??'')));
                            CctvGroups::save(auth()->user(),['name'=>$row['name']??'','device_ids'=>$ids]);
                        }
                    }),
            ])->columns([
                Tables\Columns\TextColumn::make('name')->label('Nama kelompok')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('count')->label('Kamera tersimpan')->state(fn (CctvViewGroup $record)=>count($record->device_ids ?? []))->badge(),
                Tables\Columns\TextColumn::make('updated_at')->label('Diperbarui')->dateTime('d/m H:i')->sortable(),
            ])->actions([
                Tables\Actions\Action::make('openGroup')->label('Live View')->icon('heroicon-o-video-camera')
                    ->action(function (CctvViewGroup $record): void {
                        $ids = CctvGroups::open(auth()->user(),$record);
                        if ($ids === []) {
                            Notification::make()->title('Tidak ada kamera aktif dalam kelompok')->warning()->send();
                            return;
                        }
                        if (count($ids) < count($record->device_ids)) {
                            Notification::make()->title('Sebagian kamera tidak lagi tersedia')->warning()->send();
                        }
                        $this->redirect(CctvLiveView::getUrl(['cameras'=>implode(',',$ids)]));
                    }),
                Tables\Actions\Action::make('editGroup')->label('Edit')->icon('heroicon-o-pencil-square')
                    ->fillForm(fn (CctvViewGroup $record)=>['name'=>$record->name,'device_ids'=>$record->device_ids])
                    ->form(self::fields())->action(fn (CctvViewGroup $record,array $data)=>CctvGroups::save(auth()->user(),$data,$record)),
                Tables\Actions\Action::make('deleteGroup')->label('Hapus')->icon('heroicon-o-trash')->color('danger')->requiresConfirmation()
                    ->modalDescription('Hanya menghapus kelompok tersimpan, bukan kamera atau pengaturannya.')
                    ->action(function (CctvViewGroup $record): void {
                        abort_unless(static::canAccess() && (int) $record->user_id === (int) auth()->id(),403);
                        $record->delete();
                    }),
            ])->defaultSort('name')->paginated([10,25,50]);
    }
}
