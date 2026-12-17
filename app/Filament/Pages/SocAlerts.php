<?php

namespace App\Filament\Pages;

use App\Services\WazuhAlertsClient;
use App\Support\WazuhAgentInventory;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Livewire\Attributes\Locked;

class SocAlerts extends Page
{
    protected static ?string $title = 'Security Alerts';
    protected static ?string $slug = 'soc/alerts';
    protected static ?string $navigationGroup = 'Infrastruktur';
    protected static ?string $navigationIcon = 'heroicon-o-shield-exclamation';
    protected static string $view = 'filament.pages.soc-alerts';

    #[Locked]
    public ?array $snapshot = null;

    public static function canAccess(): bool
    {
        return WazuhAlertsClient::allowed(auth()->user());
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('search')->label('Cari alert')->icon('heroicon-o-magnifying-glass')
                ->fillForm(fn (): array => $this->snapshot['filters'] ?? WazuhAlertsClient::DEFAULT_FILTERS)
                ->form([
                    Select::make('window')->label('Rentang waktu')->options(['1h' => '1 jam', '24h' => '24 jam', '7d' => '7 hari'])->required()->native(),
                    Select::make('severity')->label('Severity')->options([
                        'all' => 'Semua', 'low' => 'Low (0–5)', 'medium' => 'Medium (6–9)',
                        'high' => 'High (10–13)', 'critical' => 'Critical (14–16)',
                    ])->required()->native(),
                    TextInput::make('agent_id')->label('Agent ID (opsional)')->placeholder('001')->regex('/^[0-9]{3,8}$/D')->maxLength(8),
                    TextInput::make('rule_id')->label('Rule ID (opsional)')->placeholder('5710')->regex('/^[0-9]{1,10}$/D')->maxLength(10),
                ])->action(fn (array $data) => $this->searchAlerts($data)),
        ];
    }

    public function searchAlerts(array $filters = []): void
    {
        abort_unless(static::canAccess(), 403);
        $this->snapshot = app(WazuhAlertsClient::class)->search(auth()->user(), $filters);
        if ($this->snapshot['status'] !== 'connected') {
            return;
        }
        $agents = array_map(static fn (array $row) => $row['agent']['id'] === null
            ? ['id' => null, 'name' => null, 'ip' => null] : $row['agent'], $this->snapshot['alerts']);
        $reconciled = WazuhAgentInventory::reconcile($agents, auth()->user());
        foreach ($this->snapshot['alerts'] as $i => &$alert) {
            $alert['cmdb'] = $reconciled[$i]['cmdb'];
        }
        unset($alert);
    }
}
