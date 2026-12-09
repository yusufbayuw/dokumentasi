<?php

namespace App\Filament\Pages;

use App\Models\AaaBackend;
use App\Models\AaaInventoryEntry;
use App\Services\AaaLocalChangeService;
use App\Support\AaaInventoryException;
use App\Support\AaaUserManagerPolicy as Policy;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Tables;
use Filament\Tables\Table;
use Throwable;

class AaaUserManager extends AaaInventoryPage
{
    protected static ?string $title = 'MikroTik User Manager';
    protected static ?string $slug = 'aaa/user-manager';
    protected static ?string $navigationIcon = 'heroicon-o-user-group';
    protected static ?int $navigationSort = 3;
    protected static string $mode = 'user_manager';
    protected static string $view = 'filament.pages.aaa-user-manager';
    protected static array $categories = ['um_user','um_group','um_profile','um_limitation','um_assignment','um_profile_limitation'];

    private static function ready(AaaBackend $backend): bool
    {
        return Policy::configured($backend,auth()->user()) && AaaLocalChangeService::fresh($backend)
            && $backend->localWriter?->enabled===true;
    }

    private static function backends(): array
    {
        return AaaBackend::query()->select(['id','name','mode','endpoint_key','username','enabled','last_status','last_success_at'])
            ->with('localWriter:aaa_backend_id,username,enabled')->where('mode','user_manager')
            ->where('enabled',true)->orderBy('name')->get()->filter(fn($backend)=>self::ready($backend))->pluck('name','id')->all();
    }

    private static function options(?AaaBackend $backend,string $key): array
    {
        if (! $backend || ! Policy::configured($backend,auth()->user())) {
            return [];
        }
        $names = Policy::rules($backend)[$key]??[];
        return array_combine($names,$names);
    }

    private static function selectBackend(Get $get): ?AaaBackend
    {
        $id = $get('backend_id');
        return is_scalar($id) ? AaaBackend::query()->where('mode','user_manager')->find($id) : null;
    }

    private static function password(): TextInput
    {
        return TextInput::make('new_password')->label('Password baru')->password()->autocomplete('new-password')->minLength(12)->maxLength(128)
            ->helperText('Tidak ditampilkan kembali. Password tidak diuji dengan login otomatis.');
    }

    private static function enqueue(int $backendId,string $category,string $operation,?int $entryId,#[\SensitiveParameter] array $data): void
    {
        abort_unless(static::canAccess(),403);
        if (! AaaBackend::query()->where('id',$backendId)->where('mode','user_manager')->exists()) {
            throw new AaaInventoryException('Backend User Manager tidak valid.');
        }
        $id = app(AaaLocalChangeService::class)->request(auth()->user(),$backendId,$category,$operation,$entryId,$data);
        Notification::make()->title('Perubahan diantrikan')->body('Change #'.$id.' — lihat Provisioning History.')->success()->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            ...parent::getHeaderActions(),
            Action::make('createUserManager')->label('Tambah User / Group / Profile / Limitation')->icon('heroicon-o-plus')
                ->visible(fn():bool=>static::canAccess() && count(self::backends())>0)
                ->modalDescription('Akun baru disabled. Group memakai preset yang disetujui operator; profile dan limitation dihubungkan melalui tindakan terpisah.')
                ->form([
                    Select::make('backend_id')->label('User Manager')->options(fn()=>self::backends())->required()->searchable()->live(),
                    Select::make('category')->label('Jenis')->options(array_intersect_key(AaaInventoryEntry::CATEGORIES,array_flip(Policy::OBJECTS)))->required()->live(),
                    TextInput::make('name')->label('Nama')->required()->maxLength(64)->helperText(fn(Get $get)=>self::selectBackend($get) && Policy::configured(self::selectBackend($get),auth()->user())
                        ? 'Prefix wajib: '.Policy::rules(self::selectBackend($get))['prefix'] : 'Pilih backend terlebih dahulu.'),
                    Select::make('group')->label('Group')->options(fn(Get $get)=>self::options(self::selectBackend($get),'groups'))
                        ->searchable()->visible(fn(Get $get)=>$get('category')==='um_user')->required(fn(Get $get)=>$get('category')==='um_user'),
                    TextInput::make('shared_users')->label('Jumlah sesi bersamaan')->integer()->minValue(1)->maxValue(10)->default(1)
                        ->visible(fn(Get $get)=>$get('category')==='um_user')->required(fn(Get $get)=>$get('category')==='um_user'),
                    self::password()->visible(fn(Get $get)=>$get('category')==='um_user')->required(fn(Get $get)=>$get('category')==='um_user'),
                    Select::make('preset')->label('Preset autentikasi')->options(fn(Get $get)=>array_intersect_key([
                            'ttls'=>'EAP-TTLS / PAP (di dalam tunnel TLS)','peap'=>'PEAP / MSCHAPv2',
                        ], self::options(self::selectBackend($get),'group_presets')))
                        ->visible(fn(Get $get)=>$get('category')==='um_group')->required(fn(Get $get)=>$get('category')==='um_group'),
                    TextInput::make('validity_days')->label('Masa berlaku (hari)')->integer()->minValue(1)->maxValue(365)->default(1)
                        ->visible(fn(Get $get)=>$get('category')==='um_profile')->required(fn(Get $get)=>$get('category')==='um_profile'),
                    Select::make('starts_when')->label('Mulai berlaku')->options(['first-auth'=>'Login pertama','assigned'=>'Saat ditugaskan'])->default('first-auth')
                        ->visible(fn(Get $get)=>$get('category')==='um_profile')->required(fn(Get $get)=>$get('category')==='um_profile'),
                    TextInput::make('transfer_mb')->label('Kuota total (MB desimal)')->integer()->minValue(0)->maxValue(1000000)->default(0)
                        ->helperText('0 = tanpa batas transfer; minimal satu jenis batas harus nonnol.')
                        ->visible(fn(Get $get)=>$get('category')==='um_limitation')->required(fn(Get $get)=>$get('category')==='um_limitation'),
                    TextInput::make('uptime_minutes')->label('Batas uptime (menit)')->integer()->minValue(0)->maxValue(525600)->default(0)
                        ->helperText('0 = tanpa batas uptime.')
                        ->visible(fn(Get $get)=>$get('category')==='um_limitation')->required(fn(Get $get)=>$get('category')==='um_limitation'),
                ])->action(function(array $data,Action $action):void {
                    try {
                        self::enqueue((int)($data['backend_id']??0),(string)($data['category']??''),'create',null,$data);
                    } catch(AaaInventoryException $e) {
                        Notification::make()->title('Perubahan tidak diantrikan')->body(e($e->getMessage()))->warning()->send();
                        $action->halt();
                    } catch(Throwable $e) {
                        Notification::make()->title('Perubahan tidak dapat diantrikan')->danger()->send();
                        $action->halt();
                    }
                }),
        ];
    }

    private static function rowAllowed(AaaInventoryEntry $record,string $operation): bool
    {
        $backend = $record->backend;
        if (! $backend || ! self::ready($backend)) {
            return false;
        }
        try {
            Policy::assertTarget($backend,$backend->localWriter,$record->category,$operation,$record->name);
            if ($record->category==='um_user') {
                Policy::assertAllowed($backend,'groups',$record->profile);
                return $record->disabled!==null && match($operation) {
                    'suspend'=>!$record->disabled,
                    'resume','delete','assign_profile'=>$record->disabled,
                    'edit'=>isset($record->um_details['shared-users']),
                    default=>true,
                };
            }
            if ($operation==='attach_limitation') {
                Policy::assertAllowed($backend,'profiles',$record->name);
                return count(self::options($backend,'limitations'))>0;
            }
            return false;
        } catch(AaaInventoryException $e) {
            return false;
        }
    }

    public function table(Table $table): Table
    {
        $actions=[];
        foreach ([
            'edit'=>['Edit User','heroicon-o-pencil-square','primary','Perubahan group atau jumlah sesi dapat memengaruhi akses.'],
            'suspend'=>['Suspend','heroicon-o-pause','warning','Nonaktifkan autentikasi berikutnya; tidak memutus sesi aktif.'],
            'resume'=>['Aktifkan','heroicon-o-play','success','Pastikan group, profile, dan kebijakan NAS sudah benar.'],
            'reset_password'=>['Reset Password','heroicon-o-key','warning','Password lama dan OTP tidak dibaca; OTP tidak diubah.'],
            'delete'=>['Hapus User','heroicon-o-trash','danger','Hanya user disabled tanpa penugasan profile. Periksa dampak histori di router.'],
            'assign_profile'=>['Assign Profile','heroicon-o-link','primary','Akun harus disabled. Tidak mengaktifkan profile secara paksa. Masa berlaku mengikuti pengaturan profile.'],
            'attach_limitation'=>['Attach Limitation','heroicon-o-link','primary','Hanya profile namespace khusus tanpa penugasan ke user. Limitation berlaku setiap hari.'],
        ] as $operation=>[$label,$icon,$color,$description]) {
            $action = Tables\Actions\Action::make($operation)->label($label)->icon($icon)->color($color)
                ->visible(fn(?AaaInventoryEntry $record)=>$record!==null && self::rowAllowed($record,$operation))
                ->modalHeading(fn(AaaInventoryEntry $record)=>$label.': '.$record->name)
                ->modalDescription($description)->requiresConfirmation()
                ->action(function(AaaInventoryEntry $record,array $data,Tables\Actions\Action $action) use($operation):void {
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
                $action->form(fn(AaaInventoryEntry $record)=>[
                    Placeholder::make('previous_sessions')->label('Jumlah sesi sebelumnya')->content($record->um_details['shared-users']??'—'),
                    Select::make('group')->label('Group')->options(self::options($record->backend,'groups'))->required()->searchable(),
                    TextInput::make('shared_users')->label('Jumlah sesi bersamaan')->integer()->minValue(1)->maxValue(10)->required(),
                ])->fillForm(fn(AaaInventoryEntry $record)=>['group'=>$record->profile,'shared_users'=>ctype_digit((string)($record->um_details['shared-users']??''))?$record->um_details['shared-users']:null]);
            } elseif ($operation==='reset_password') {
                $action->form([self::password()->required()]);
            } elseif ($operation==='assign_profile') {
                $action->form(fn(AaaInventoryEntry $record)=>[
                    Select::make('profile')->label('Profile')->options(self::options($record->backend,'profiles'))->required()->searchable(),
                ]);
            } elseif ($operation==='attach_limitation') {
                $action->form(fn(AaaInventoryEntry $record)=>[
                    Select::make('limitation')->label('Limitation')->options(self::options($record->backend,'limitations'))->required()->searchable(),
                ]);
            }
            $actions[]=$action;
        }
        return parent::table($table)->actions([Tables\Actions\ActionGroup::make($actions)])->poll('15s');
    }
}
