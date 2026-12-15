<?php

namespace App\Filament\Resources\PengaturanResource\Pages;

use App\Filament\Resources\PengaturanResource;
use App\Support\AaaInventoryException;
use App\Support\AaaWorkbook;
use App\Support\BrandingAssets;
use App\Support\MenuXlsx;
use App\Support\OperationalSettings;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Throwable;

class ManagePengaturans extends Page
{
    protected static string $resource = PengaturanResource::class;
    protected static string $view = 'filament.pages.operational-settings';
    protected static ?string $title = 'Pengaturan';

    public ?array $data = [];

    public function mount(): void
    {
        abort_unless(OperationalSettings::canView(auth()->user()),403);
        $this->form->fill(app(OperationalSettings::class)->formData());
    }

    public function form(Form $form): Form
    {
        $settings = app(OperationalSettings::class);
        $defaults = $settings->defaults();
        $groups = [];
        foreach (OperationalSettings::catalog() as $key=>$spec) {
            $field = OperationalSettings::field($key);
            $type = $spec['type'];
            $component = match ($type) {
                'bool' => Forms\Components\Toggle::make($field),
                'timezone' => Forms\Components\Select::make($field)
                    ->options(array_combine(timezone_identifiers_list(),timezone_identifiers_list()))
                    ->searchable()->required(),
                'int','mib' => Forms\Components\TextInput::make($field)->integer()
                    ->minValue($spec['min'])->maxValue($spec['max'])->required(),
                'decimal' => Forms\Components\TextInput::make($field)->numeric()
                    ->minValue($spec['min'])->maxValue($spec['max'])->required(),
                default => Forms\Components\TextInput::make($field)->maxLength(200)
                    ->required(! in_array($type,['csv','ports','emails','approved'],true)),
            };
            if ($key === 'network_quality.allowed_cidrs') {
                $component = Forms\Components\Textarea::make($field)->rows(4)->maxLength(30000)
                    ->columnSpanFull()
                    ->hintAction(Forms\Components\Actions\Action::make('syncSubnet')
                        ->label('Sync Subnet')->icon('heroicon-o-arrow-path')
                        ->visible(fn () => OperationalSettings::canEdit(auth()->user())
                            && config('network_quality.allow_subnet_sync', true))
                        ->modalHeading('Sync Subnet dari Jaringan')
                        ->modalDescription('Pilih subnet yang benar-benar dikelola organisasi dan dapat dirutekan secara internal, termasuk subnet non-RFC1918 bila relevan. Konfirmasi akan langsung menambahkan subnet terpilih ke daftar tersimpan tanpa memindai jaringan. CIDR lama tetap dipertahankan; perubahan formulir lain tidak ikut disimpan. Perubahan CIDR yang belum disimpan akan digantikan oleh hasil sinkronisasi.')
                        ->modalSubmitActionLabel('Izinkan & Sync')
                        ->form([
                            Forms\Components\CheckboxList::make('subnets')->label('Subnet terdaftar')
                                ->options(fn () => app(OperationalSettings::class)->registeredSubnetOptions())
                                ->columns(2)->searchable()->bulkToggleable()->required(),
                        ])
                        ->fillForm(fn () => ['subnets'=>array_keys(app(OperationalSettings::class)->registeredSubnetOptions())])
                        ->action(function (array $data, Forms\Set $set): void {
                            abort_unless(OperationalSettings::canEdit(auth()->user()), 403);
                            $cidrs = app(OperationalSettings::class)->syncNetworkCidrs(auth()->user(), $data['subnets'] ?? []);
                            $set(OperationalSettings::field('network_quality.allowed_cidrs'), implode(',', $cidrs));
                            Notification::make()->title('Subnet berhasil disinkronkan')
                                ->body(count($cidrs).' CIDR diizinkan. Jalankan audit baru untuk memeriksa jaringan.')->success()->send();
                        }));
            }
            $locked = ($spec['ceiling'] ?? false) && ! $defaults[$key];
            $help = $locked ? 'Belum diizinkan oleh operator server.' : ($spec['help'] ?? null);
            if (isset($spec['approval_key'])) {
                $approved = $settings->approvedValues($key);
                $help .= ' Diizinkan server: '.($approved === [] ? 'belum ada' : implode(', ', $approved)).'.';
            }
            $groups[$spec['tab']][] = $component->label($spec['label'])
                ->helperText($help)
                ->disabled($locked || ! OperationalSettings::canEdit(auth()->user()))
                ->dehydrated(true);
        }
        $tabs = [];
        foreach ($groups as $title=>$components) {
            $tabs[] = Forms\Components\Tabs\Tab::make($title)->schema($components)->columns(2);
        }
        return $form->statePath('data')->schema([
            Forms\Components\Tabs::make('Konfigurasi')->tabs($tabs)->persistTabInQueryString(),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            ActionGroup::make([
                Action::make('exportSettingsXlsx')->label('Ekspor / Template XLSX')->icon('heroicon-o-arrow-down-tray')
                    ->action(function () {
                        abort_unless(OperationalSettings::canView(auth()->user()),403);
                        return MenuXlsx::downloadRows('pengaturan',['key','value'],app(OperationalSettings::class)->exportRows());
                    }),
                Action::make('importSettingsXlsx')->label('Impor XLSX')->icon('heroicon-o-arrow-up-tray')
                    ->visible(fn () => OperationalSettings::canEdit(auth()->user()) && MenuXlsx::localUploads())
                    ->modalDescription('Gunakan hasil ekspor sebagai template. Impor hanya mengisi formulir; periksa lalu Simpan.')
                    ->form([Forms\Components\FileUpload::make('file')->label('File XLSX')
                        ->storeFiles(false)->disk('local')->visibility('private')
                        ->acceptedFileTypes(['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                        ->maxSize(AaaWorkbook::maxKib())->previewable(false)->required()])
                    ->action(function (array $data): void {
                        abort_unless(OperationalSettings::canEdit(auth()->user()) && MenuXlsx::localUploads(),403);
                        $file = $data['file'] ?? null;
                        try {
                            if (! $file instanceof TemporaryUploadedFile || strtolower($file->getClientOriginalExtension()) !== 'xlsx') {
                                throw new AaaInventoryException('Gunakan file XLSX dari ekspor Pengaturan.');
                            }
                            $rows = AaaWorkbook::readFields($file->getRealPath(),['key','value'],maxRows:count(OperationalSettings::catalog()));
                            $this->form->fill(app(OperationalSettings::class)->preview($rows));
                            Notification::make()->title('Pengaturan dimuat ke formulir')->body('Belum disimpan.')->success()->send();
                        } catch (AaaInventoryException|ValidationException) {
                            Notification::make()->title('Impor ditolak')->body('Periksa kunci, nilai, dan batas keamanan.')->warning()->send();
                        } catch (Throwable) {
                            Notification::make()->title('Impor gagal')->danger()->send();
                        } finally {
                            if ($file instanceof TemporaryUploadedFile) {
                                try {$file->delete();} catch (Throwable) {}
                            }
                        }
                    }),
            ])->label('Excel (XLSX)')->icon('heroicon-o-document-text')->button(),
            Action::make('uploadBranding')->label('Unggah logo / favicon')->icon('heroicon-o-photo')
                ->visible(fn () => OperationalSettings::canEdit(auth()->user()) && MenuXlsx::localUploads())
                ->modalDescription('Gambar baru langsung diterapkan. Simpan perubahan formulir lainnya terlebih dahulu. PNG, JPEG atau WebP maksimal 1 MiB, 2048 × 2048 piksel.')
                ->modalSubmitActionLabel('Unggah & terapkan')
                ->form([
                    Forms\Components\Select::make('kind')->label('Jenis aset')
                        ->options(['app.brand_logo'=>'Logo','app.favicon'=>'Favicon'])->required(),
                    Forms\Components\FileUpload::make('file')->label('Gambar')
                        ->storeFiles(false)->disk('local')->visibility('private')
                        ->acceptedFileTypes(['image/png','image/jpeg','image/webp'])
                        ->maxSize(1024)->previewable(false)->required(),
                ])
                ->action(function (array $data): void {
                    abort_unless(OperationalSettings::canEdit(auth()->user()) && MenuXlsx::localUploads(),403);
                    $file = $data['file'] ?? null;
                    $path = null;
                    $saved = false;
                    try {
                        if (! $file instanceof TemporaryUploadedFile
                            || ! in_array($data['kind'] ?? null,['app.brand_logo','app.favicon'],true)) {
                            throw new AaaInventoryException('Jenis aset atau file tidak valid.');
                        }
                        $path = BrandingAssets::store($file->getRealPath());
                        app(OperationalSettings::class)->saveBranding(auth()->user(),$data['kind'],$path);
                        $saved = true;
                        Notification::make()->title('Aset branding tersimpan')->success()->send();
                        $this->redirect(PengaturanResource::getUrl());
                    } catch (AaaInventoryException $e) {
                        Notification::make()->title('Unggah ditolak')->body(e($e->getMessage()))->warning()->send();
                    } catch (Throwable) {
                        Notification::make()->title('Aset tidak dapat disimpan')->danger()->send();
                    } finally {
                        if ($path !== null && ! $saved) {
                            \Illuminate\Support\Facades\Storage::disk('local')->delete($path);
                        }
                        if ($file instanceof TemporaryUploadedFile) {
                            try {$file->delete();} catch (Throwable) {}
                        }
                    }
                }),
            Action::make('resetDefaults')->label('Pulihkan default server')->color('gray')
                ->visible(fn () => OperationalSettings::canEdit(auth()->user()))
                ->requiresConfirmation()->modalDescription('Hanya mengisi ulang formulir. Perubahan baru berlaku setelah Simpan.')
                ->action(function (): void {
                    abort_unless(OperationalSettings::canEdit(auth()->user()),403);
                    $settings = app(OperationalSettings::class);
                    $this->form->fill($settings->formData($settings->defaults()));
                }),
        ];
    }

    public function save(): void
    {
        abort_unless(OperationalSettings::canEdit(auth()->user()),403);
        app(OperationalSettings::class)->save(auth()->user(),$this->form->getState());
        Notification::make()->title('Pengaturan tersimpan')->success()->send();
        $this->redirect(PengaturanResource::getUrl());
    }
}
