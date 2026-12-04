<?php

namespace Tests\Feature;

use App\Filament\Actions\FingerprintFleetActions;
use App\Filament\Resources\DeviceResource\Pages\ListDevices;
use Filament\Actions\ActionGroup;
use ReflectionMethod;
use Tests\TestCase;

class FingerprintRebootAllHeaderTest extends TestCase
{
    public function test_fingerprint_operations_are_grouped_with_tooltips_and_no_text_confirmation(): void
    {
        $groups = array_values(array_filter((new ReflectionMethod(ListDevices::class, 'getHeaderActions'))->invoke(new ListDevices()), fn ($action) => $action instanceof ActionGroup));
        $this->assertCount(1, $groups);
        $this->assertSame('Fingerprint', $groups[0]->getLabel());
        $actions = collect($groups[0]->getFlatActions())->keyBy(fn ($action) => $action->getName());
        foreach (FingerprintFleetActions::DETAILS as [$name]) {
            $this->assertTrue($actions->has($name));
            $this->assertNotEmpty($actions[$name]->getTooltip());
        }
        $this->assertSame('Reboot All', $actions['rebootAllFingerprint']->getLabel());
        $source = file_get_contents(app_path('Filament/Actions/FingerprintFleetActions.php'));
        $this->assertStringNotContainsString("TextInput::make('confirmation')", $source);
        $this->assertStringContainsString("Checkbox::make('post_reboot')", $source);
    }
}
