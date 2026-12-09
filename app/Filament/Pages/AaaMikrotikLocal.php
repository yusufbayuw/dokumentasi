<?php

namespace App\Filament\Pages;

use App\Models\AaaBackend;
use App\Models\AaaInventoryEntry;
use App\Services\AaaLocalChangeService;
use App\Support\AaaInventoryException;
use App\Support\AaaLocalPolicy;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Tables;
use Filament\Tables\Table;
use Throwable;

class AaaMikrotikLocal extends AaaInventoryPage
{
    protected static ?string $title = 'MikroTik Local';
    protected static ?string $slug = 'aaa/mikrotik-local';
    protected static ?string $navigationIcon = 'heroicon-o-wifi';
    protected static ?int $navigationSort = 2;
    protected static string $mode = 'mikrotik_local';
    protected static string $view = 'filament.pages.aaa-local-table';
    protected static array $categories = ['hotspot_user','hotspot_profile','ppp_secret','ppp_profile','system_user','system_group'];

    private static function ready(AaaBackend $backend): bool
    {
        return AaaLocalPolicy::configured($backend,auth()->user())
            && AaaLocalChangeService::fresh($backend)
            && $backend->localWriter?->enabled === true;
    }

    private static function backends(): array
    {
        return AaaBackend::query()->select(['id','name','mode','endpoint_key','username','enabled','last_status','last_success_at'])
            ->with('localWriter:aaa_backend_id,username,enabled')->where('mode','mikrotik_local')
            ->where('enabled',true)->orderBy('name')->get()
            ->filter(fn (AaaBackend $backend)=>self::ready($backend))->pluck('name','id')->all();
    }

    private static function assignments(?AaaBackend $backend, string $category): array
    {
        if (! $backend || ! AaaLocalPolicy::configured($backend,auth()->user())) {
            return [];
        }
        try {
            $names = AaaLocalPolicy::rules($backend)['assignments'][$category] ?? [];
            return array_combine($names,$names);
        } catch (AaaInventoryException $e) {
            return [];
        }
    }

    private static function passwordField(): TextInput
    {
        return TextInput::make('new_password')->label('Password baru')->password()->autocomplete('new-password')
            ->required()->minLength(12)->maxLength(128)
            ->helperText('Tidak ditampilkan kembali. Login tidak diuji otomatis setelah perubahan.');
    }

    private static function rateFields(): array
    {
        return [
            TextInput::make('upload_kbps')->label('Upload (kbit/s)')->integer()->minValue(1)->maxValue(1000000)->required(),
            TextInput::make('download_kbps')->label('Download (kbit/s)')->integer()->minValue(1)->maxValue(1000000)->required(),
        ];
    }

    private static function formFor(AaaInventoryEntry $record): array
    {
        if (in_array($record->category,AaaLocalPolicy::USER_CATEGORIES,true)) {
            return [
                Placeholder::make('previous')->label('Profile / group sebelumnya')->content($record->profile ?? '—'),
                Select::make('profile')->label($record->category==='system_user'?'System Group':'Profile')
                    ->options(self::assignments($record->backend,$record->category))->searchable()->required(),
            ];
        }
        return [
            Placeholder::make('previous_rate')->label('Rate limit sebelumnya')->content($record->rate_limit ?: 'Tidak dibatasi'),
            ...self::rateFields(),
        ];
    }

    private static function rowAllowed(AaaInventoryEntry $record,string $operation): bool
    {
        $backend = $record->backend;
        if (! $backend || ! self::ready($backend)) {
            return false;
        }
        try {
            AaaLocalPolicy::assertTarget($backend,$backend->localWriter,$record->category,$operation,$record->name);
            if (in_array($record->category,AaaLocalPolicy::USER_CATEGORIES,true)) {
                AaaLocalPolicy::assertAssignment($backend,$record->category,$record->profile);
                return $record->disabled !== null && match($operation){
                    'suspend'=>!$record->disabled,'resume','delete'=>$record->disabled,default=>true,
                };
            }
            return $operation==='edit' && (($record->rate_limit ?? '')==='' || AaaLocalPolicy::rateBits($record->rate_limit)!==null);
        } catch (AaaInventoryException $e) {
            return false;
        }
    }

    private static function enqueue(int $backendId,string $category,string $operation,?int $entryId,array $data): void
    {
        abort_unless(static::canAccess(),403);
        $id = app(AaaLocalChangeService::class)->request(auth()->user(),$backendId,$category,$operation,$entryId,$data);
        Notification::make()->title('Perubahan diantrikan')->body('Change #'.$id.' — lihat Provisioning History.')->success()->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            ...parent::getHeaderActions(),
            Action::make('createLocal')->label('Tambah User / Profile')->icon('heroicon-o-plus')
                ->visible(fn (): bool => static::canAccess() && count(self::backends())>0)
                ->modalHeading('Tambah akun atau profile lokal')
                ->modalDescription('Akun baru dibuat dalam keadaan disabled. Gunakan prefix yang diizinkan operator. Profile baru hanya mengatur rate limit; tidak membuat konfigurasi VPN/IP pool.')
                ->form([
                    Select::make('backend_id')->label('Router')->options(fn ()=>self::backends())->searchable()->required()->live(),
                    Select::make('category')->label('Jenis')->options(array_intersect_key(AaaInventoryEntry::CATEGORIES,array_flip(AaaLocalPolicy::WRITABLE)))->required()->live(),
                    TextInput::make('name')->label('Nama')->required()->maxLength(64)
                        ->helperText(function(Get $get): string {
                            $backend = AaaBackend::find($get('backend_id'));
                            if (! $backend || ! AaaLocalPolicy::configured($backend,auth()->user())) {
                                return 'Gunakan prefix yang diizinkan operator server.';
                            }
                            return 'Prefix wajib: '.AaaLocalPolicy::rules($backend)['prefix'];
                        }),
                    Select::make('profile')->label('Profile / Group')->options(fn(Get $get)=>self::assignments(AaaBackend::find($get('backend_id')),(string)$get('category')))
                        ->searchable()->visible(fn(Get $get)=>in_array($get('category'),AaaLocalPolicy::USER_CATEGORIES,true))
                        ->required(fn(Get $get)=>in_array($get('category'),AaaLocalPolicy::USER_CATEGORIES,true)),
                    Select::make('service')->label('PPP Service')->options(['pppoe'=>'PPPoE','l2tp'=>'L2TP','sstp'=>'SSTP','ovpn'=>'OpenVPN'])
                        ->visible(fn(Get $get)=>$get('category')==='ppp_secret')->required(fn(Get $get)=>$get('category')==='ppp_secret'),
                    self::passwordField()->visible(fn(Get $get)=>in_array($get('category'),AaaLocalPolicy::USER_CATEGORIES,true))
                        ->required(fn(Get $get)=>in_array($get('category'),AaaLocalPolicy::USER_CATEGORIES,true)),
                    TextInput::make('upload_kbps')->label('Upload (kbit/s)')->integer()->minValue(1)->maxValue(1000000)
                        ->visible(fn(Get $get)=>in_array($get('category'),['hotspot_profile','ppp_profile'],true))
                        ->required(fn(Get $get)=>in_array($get('category'),['hotspot_profile','ppp_profile'],true)),
                    TextInput::make('download_kbps')->label('Download (kbit/s)')->integer()->minValue(1)->maxValue(1000000)
                        ->visible(fn(Get $get)=>in_array($get('category'),['hotspot_profile','ppp_profile'],true))
                        ->required(fn(Get $get)=>in_array($get('category'),['hotspot_profile','ppp_profile'],true)),
                ])->action(function(array $data,Action $action): void {
                    try {
                        self::enqueue((int)($data['backend_id']??0),(string)($data['category']??''),'create',null,$data);
                    } catch (AaaInventoryException $e) {
                        Notification::make()->title('Perubahan tidak diantrikan')->body(e($e->getMessage()))->warning()->send();
                        $action->halt();
                    } catch(Throwable $e) {
                        Notification::make()->title('Perubahan tidak dapat diantrikan')->danger()->send();
                        $action->halt();
                    }
                }),
        ];
    }

    public function table(Table $table): Table
    {
        $actions = [];
        foreach ([
            'edit'=>['Edit','heroicon-o-pencil-square','primary'],
            'suspend'=>['Suspend','heroicon-o-pause','warning'],
            'resume'=>['Aktifkan','heroicon-o-play','success'],
            'reset_password'=>['Reset Password','heroicon-o-key','warning'],
            'delete'=>['Hapus Akun','heroicon-o-trash','danger'],
        ] as $operation=>[$label,$icon,$color]) {
            $action = Tables\Actions\Action::make($operation)->label($label)->icon($icon)->color($color)
                ->visible(fn(?AaaInventoryEntry $record)=>$record!==null && self::rowAllowed($record,$operation))
                ->modalHeading(fn(AaaInventoryEntry $record)=>$label.': '.$record->name)
                ->modalDescription(match($operation){
                    'edit'=>'Perubahan profile dapat memengaruhi akses jaringan; rate limit profile berlaku untuk semua penggunanya.',
                    'suspend'=>'Menonaktifkan akun untuk autentikasi berikutnya. Tidak memutus sesi aktif secara otomatis.',
                    'resume'=>'Mengizinkan kembali akun untuk autentikasi berikutnya.',
                    'reset_password'=>'Password lama tidak disalin atau ditampilkan. Aplikasi hanya memeriksa konfirmasi router dan metadata.',
                    'delete'=>'Hapus permanen akun Hotspot/PPP yang sudah disabled. Tidak menghapus profile atau System User.',
                })
                ->requiresConfirmation()
                ->action(function(AaaInventoryEntry $record,array $data,Tables\Actions\Action $action) use ($operation): void {
                    try {
                        self::enqueue((int)$record->aaa_backend_id,$record->category,$operation,(int)$record->id,$data);
                    } catch(AaaInventoryException $e) {
                        Notification::make()->title('Perubahan tidak diantrikan')->body(e($e->getMessage()))->warning()->send();
                        $action->halt();
                    } catch(Throwable $e) {
                        Notification::make()->title('Perubahan tidak dapat diantrikan')->danger()->send();
                        $action->halt();
                    }
                });
            if ($operation==='edit') {
                $action->form(fn(AaaInventoryEntry $record)=>self::formFor($record))
                    ->fillForm(function(AaaInventoryEntry $record): array {
                        $rate = AaaLocalPolicy::rateBits($record->rate_limit);
                        return ['profile'=>$record->profile,'upload_kbps'=>$rate ? $rate[0]/1000 : null,
                            'download_kbps'=>$rate ? $rate[1]/1000 : null];
                    });
            } elseif ($operation==='reset_password') {
                $action->form([self::passwordField()]);
            }
            $actions[] = $action;
        }
        return parent::table($table)->actions([Tables\Actions\ActionGroup::make($actions)])->poll('15s');
    }
}
