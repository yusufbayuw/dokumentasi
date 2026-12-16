<?php
namespace App\Filament\Pages;

use App\Models\{IpAuditRun, IpAuditResult, Network};
use App\Services\IpAuditService;
use App\Services\IpAuditIntelligence;
use Filament\Actions\Action;
use Filament\Forms\Components\{Select, TextInput};
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Table;
use Livewire\Attributes\Locked;

class IpSegmentAudit extends Page implements HasTable
{
    use InteractsWithTable;
    protected static string $view = 'filament.pages.ip-segment-audit';
    protected static ?string $navigationGroup = 'Infrastruktur';
    protected static ?string $navigationLabel = 'Audit IP & Segmen';
    protected static ?string $title = 'Audit IP & Segmen';
    protected static ?string $navigationIcon = 'heroicon-o-signal';
    protected static ?int $navigationSort = 4;
    #[Locked]
    public ?int $runId = null;
    #[Locked]
    public ?int $baselineId = null;

    public static function canAccess(): bool { return IpAuditService::canView(auth()->user()); }
    public function mount(): void { abort_unless(static::canAccess(), 403); if ($id = IpAuditRun::latest('id')->value('id')) { $this->selectRun($id); } }
    public function selectRun(int $id): void
    {
        abort_unless(static::canAccess(), 403);
        $run = IpAuditRun::findOrFail($id);
        $this->runId = $run->id;
        $this->baselineId = array_key_first(app(IpAuditIntelligence::class)->baselines($run));
        $this->resetTable();
    }
    public function run(): ?IpAuditRun
    {
        abort_unless(static::canAccess(), 403);
        return IpAuditRun::find($this->runId);
    }
    public function baseline(): ?IpAuditRun
    {
        $run = $this->run();
        return $run ? app(IpAuditIntelligence::class)->baseline($run, $this->baselineId) : null;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('scanAll')->label('Ping Semua Segmen')->requiresConfirmation()
                ->modalDescription('Memindai seluruh host pada segmen terdaftar yang diizinkan. Tidak mengubah status monitoring rutin.')
                ->visible(fn () => IpAuditService::canScan(auth()->user()))
                ->action(fn () => $this->start()),
            Action::make('scanSelected')->label('Ping Segmen / IP')
                ->visible(fn () => IpAuditService::canScan(auth()->user()))
                ->form([
                    Select::make('network')->label('Segmen')->options(fn () => Network::orderBy('id')->get()->mapWithKeys(fn ($n) => [$n->id => $n->network.'/'.$n->netmask_original]))->searchable()->required(),
                    TextInput::make('ip')->label('Satu IP (opsional)')->ipv4(),
                ])->action(fn (array $data) => $this->start((int) $data['network'], filled($data['ip'] ?? null) ? $data['ip'] : null)),
            Action::make('cancelAudit')->label('Batalkan audit')->color('danger')->requiresConfirmation()
                ->visible(fn () => IpAuditService::canScan(auth()->user()) && in_array($this->run()?->status, IpAuditRun::ACTIVE, true))
                ->action(function () {
                    abort_unless(IpAuditService::canScan(auth()->user()), 403);
                    if ($run = $this->run()) {
                        app(IpAuditService::class)->cancel($run);
                        Notification::make()->title('Audit dibatalkan')->warning()->send();
                    }
                }),
            Action::make('latest')->label('Audit terbaru')->action(function () {
                if ($id = IpAuditRun::latest('id')->value('id')) {
                    $this->selectRun($id);
                }
            }),
            Action::make('history')->label('Riwayat audit')->form([
                Select::make('run')->label('Audit')->options(fn () => IpAuditRun::latest('id')->limit(100)->get()->mapWithKeys(fn ($r) => [$r->id => '#'.$r->id.' - '.$r->created_at.' - '.IpAuditRun::LABELS[$r->status]]))->searchable()->required()
            ])->action(fn (array $data) => $this->selectRun((int) $data['run'])),
            Action::make('compare')->label('Bandingkan audit')
                ->visible(fn () => ($run = $this->run()) && app(IpAuditIntelligence::class)->baselines($run) !== [])
                ->form([Select::make('baseline')->label('Audit pembanding sebelumnya')
                    ->options(fn () => app(IpAuditIntelligence::class)->baselines($this->run()))
                    ->default(fn () => $this->baselineId)->searchable()->required()])
                ->action(function (array $data) {
                    abort_unless(static::canAccess(), 403);
                    $baseline = app(IpAuditIntelligence::class)->baseline($this->run(), (int) $data['baseline']);
                    abort_unless($baseline, 422);
                    $this->baselineId = $baseline->id;
                    $this->resetTable();
                }),
            ...array_map(fn ($format) => Action::make('download'.$format)->label('Unduh '.strtoupper($format))
                ->visible(fn () => $this->run()?->status === 'completed')
                ->url(fn () => $this->runId ? route('ip-audit.download', [$this->runId, $format, 'baseline' => $this->baseline()?->id]) : null), ['pdf', 'xlsx']),
        ];
    }
    private function start(?int $network = null, ?string $ip = null): void
    {
        abort_unless(IpAuditService::canScan(auth()->user()), 403);
        $run = app(IpAuditService::class)->start($network, $ip, auth()->user()->name);
        $this->selectRun($run->id);
        Notification::make()->title('Audit diantrikan')->success()->send();
    }
    public function table(Table $table): Table
    {
        return $table->query(fn () => ($run = $this->run())
            ? app(IpAuditIntelligence::class)->findingsResults($run, $this->baseline())
            : IpAuditResult::query()->whereRaw('1 = 0'))
            ->columns([
                Tables\Columns\TextColumn::make('segment')->label('Segmen')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('ip')->label('IP Address')->searchable()->sortable(query: fn ($query, $direction) => $query->orderBy('ip_numeric', $direction)),
                Tables\Columns\TextColumn::make('ping_status')->label('Ping')->badge()->formatStateUsing(fn ($state) => IpAuditResult::PING[$state])->color(fn ($state) => match($state) {'reply'=>'success','no_reply'=>'warning','error'=>'danger',default=>'gray'}),
                Tables\Columns\TextColumn::make('device_names')->label('Device')->searchable()->wrap()->placeholder('-'),
                Tables\Columns\TextColumn::make('device_types')->label('Tipe')->toggleable()->searchable(),
                Tables\Columns\TextColumn::make('locations')->label('Ruangan')->toggleable()->searchable(),
                Tables\Columns\TextColumn::make('interfaces')->label('Interface')->toggleable(isToggledHiddenByDefault:true),
                Tables\Columns\TextColumn::make('latency_ms')->label('Latency (ms)')->sortable(),
                Tables\Columns\TextColumn::make('classification')->label('Klasifikasi')->badge()->formatStateUsing(fn ($state) => IpAuditResult::CLASSES[$state])->color(fn ($state) => match($state) {'known_active'=>'success','known_no_reply','error'=>'danger','unknown_active'=>'warning',default=>'gray'}),
                Tables\Columns\TextColumn::make('finding_priority')->label('Prioritas temuan')->badge()
                    ->formatStateUsing(fn ($state) => IpAuditIntelligence::FINDING_PRIORITIES[$state] ?? '-')
                    ->color(fn ($state) => match ($state) {'repeat'=>'danger','review'=>'warning',default=>'gray'})
                    ->visible(fn () => $this->run()?->status === 'completed'),
                Tables\Columns\TextColumn::make('finding_observations')->label('Kemunculan temuan')
                    ->sortable()->visible(fn () => $this->run()?->status === 'completed'),
                Tables\Columns\TextColumn::make('previous_ping')->label('Ping sebelumnya')->badge()
                    ->formatStateUsing(fn ($state) => IpAuditResult::PING[$state] ?? '-')->placeholder('-')->toggleable(isToggledHiddenByDefault: true)
                    ->visible(fn () => $this->baseline() !== null),
                Tables\Columns\TextColumn::make('reachability_change')->label('Perubahan respons')->badge()
                    ->formatStateUsing(fn ($state) => IpAuditIntelligence::CHANGES[$state] ?? '-')
                    ->color(fn ($state) => match ($state) {'new_reply'=>'success','lost_reply'=>'warning',default=>'gray'})
                    ->visible(fn () => $this->baseline() !== null),
                Tables\Columns\TextColumn::make('assignment_change')->label('Perubahan dokumentasi')
                    ->formatStateUsing(fn ($state) => $state ? 'Berubah' : 'Tetap')->placeholder('Tidak dapat dibandingkan')
                    ->visible(fn () => $this->baseline() !== null),
                Tables\Columns\TextColumn::make('previous_device')->label('Device sebelumnya')->toggleable(isToggledHiddenByDefault: true)
                    ->visible(fn () => $this->baseline() !== null),
                Tables\Columns\TextColumn::make('checked_at')->label('Waktu')->dateTime()->sortable(),
                Tables\Columns\TextColumn::make('message')->label('Catatan')->wrap()->toggleable(isToggledHiddenByDefault:true),
            ])->filters([
                Tables\Filters\SelectFilter::make('segment')->label('Segmen')->options(fn () => collect($this->run()?->scope ?? [])->pluck('cidr','cidr')),
                Tables\Filters\SelectFilter::make('reachability_change')->label('Perubahan respons')
                    ->options(IpAuditIntelligence::CHANGES)->visible(fn () => $this->baseline() !== null)
                    ->query(fn ($query, array $data) => $this->baseline() && filled($data['value'] ?? null) ? $query->where('reachability_change', $data['value']) : $query),
                Tables\Filters\Filter::make('assignment_changed')->label('Dokumentasi berubah')
                    ->visible(fn () => $this->baseline() !== null)
                    ->query(fn ($query) => $this->baseline() ? $query->where('assignment_change', 1) : $query),
                Tables\Filters\SelectFilter::make('finding_priority')->label('Prioritas temuan')
                    ->options(IpAuditIntelligence::FINDING_PRIORITIES)
                    ->visible(fn () => $this->run()?->status === 'completed')
                    ->query(fn ($query, array $data) => $this->run()?->status === 'completed' && filled($data['value'] ?? null)
                        ? $query->where('finding_priority', $data['value']) : $query),
                Tables\Filters\SelectFilter::make('classification')->label('Klasifikasi')->options(IpAuditResult::CLASSES),
            ])->defaultSort('ip_numeric')->poll(fn () => in_array($this->run()?->status, IpAuditRun::ACTIVE, true) ? '10s' : null)->paginated([25,50,100]);
    }
}
