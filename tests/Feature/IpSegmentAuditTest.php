<?php

namespace Tests\Feature;

use App\Filament\Pages\IpSegmentAudit;
use App\Jobs\RunIpAudit;
use App\Models\IpAuditRun;
use App\Models\Network;
use App\Models\User;
use App\NetworkMonitoring\TargetGuard;
use App\Services\IpAuditProbe;
use App\Services\IpAuditService;
use App\Services\IpAuditIntelligence;
use App\Support\OperationalSettings;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class IpSegmentAuditTest extends TestCase
{
    private $queueManager;
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:', 'cache.default'=>'array',
            'network_quality.allowed_cidrs'=>['10.0.0.0/8'], 'ip_audit.scheduled'=>false]);
        DB::purge('sqlite');
        foreach ([
            '2014_10_12_000000_create_users_table.php',
            '2023_11_05_061128_create_permission_tables.php',
            '2023_12_29_203154_create_pengaturans_table.php',
            '2026_10_07_070000_create_breezy_sessions_table.php',
            '2024_01_15_092925_create_networks_table.php',
            '2024_01_15_105654_add_netmask_slash_to_networks_table.php',
            '2024_01_15_092940_create_ip_addresses_table.php',
            '2026_12_15_000001_create_ip_audit_tables.php',
            '2026_09_18_012000_create_activity_logs_table.php',
        ] as $migration) {
            (require database_path('migrations/'.$migration))->up();
        }
        foreach (['type_devices','ruangans'] as $table) {
            Schema::create($table, fn (Blueprint $t) => [$t->id(), $t->string('nama')]);
        }
        Schema::create('devices', function (Blueprint $t) {
            $t->id(); $t->string('nama'); $t->unsignedBigInteger('ip_address_id')->nullable();
            $t->unsignedBigInteger('type_device_id')->nullable(); $t->unsignedBigInteger('ruangan_id')->nullable();
        });
        Schema::create('device_interfaces', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('device_id'); $t->unsignedBigInteger('ip_address_id')->nullable();
            $t->string('name'); $t->boolean('is_management')->default(false);
        });
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        Filament::setCurrentPanel(Filament::getDefaultPanel());
        $this->queueManager = Queue::getFacadeRoot();
        Queue::fake();
    }

    private function segment(string $ip, int $prefix): Network
    {
        return Network::create(['address'=>$ip,'netmask_original'=>$prefix]);
    }

    private function operator(bool $write = true): User
    {
        $user = User::create(['name'=>'QA audit','username'=>'qa-'.uniqid()]);
        foreach (array_merge(['view_any_network','view_any_ip::address','view_any_device'], $write ? ['update_network','update_ip::address'] : []) as $name) {
            $user->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        return $user;
    }

    private function complete(IpAuditRun $run, IpAuditProbe $probe): IpAuditRun
    {
        $iterations = 0;
        while (in_array($run->fresh()->status, IpAuditRun::ACTIVE, true) && $iterations++ < 30) {
            (new RunIpAudit($run->id))->handle(app(IpAuditService::class), $probe, app(TargetGuard::class));
        }
        $run->refresh();
        $this->assertSame('completed', $run->status);
        $this->assertSame($run->total, $run->results()->count());
        return $run;
    }

    private function fixture(): IpAuditRun
    {
        $network = $this->segment('10.30.0.1', 29);
        $this->segment('192.0.2.1', 30);
        $ips = DB::table('ip_addresses')->where('network_id',$network->id)->pluck('id','nama');
        DB::table('type_devices')->insert(['id'=>1,'nama'=>'Switch']);
        DB::table('ruangans')->insert(['id'=>1,'nama'=>'Lab']);
        DB::table('devices')->insert([
            ['id'=>1,'nama'=>'=literal','ip_address_id'=>$ips['10.30.0.1'],'type_device_id'=>1,'ruangan_id'=>1],
            ['id'=>2,'nama'=>'Access point','ip_address_id'=>null,'type_device_id'=>1,'ruangan_id'=>1],
        ]);
        DB::table('device_interfaces')->insert([
            ['device_id'=>1,'ip_address_id'=>$ips['10.30.0.1'],'name'=>'mgmt','is_management'=>true],
            ['device_id'=>2,'ip_address_id'=>$ips['10.30.0.2'],'name'=>'ether2','is_management'=>false],
        ]);
        DB::table('ip_addresses')->where('id',$ips['10.30.0.6'])->delete();
        $before = DB::table('ip_addresses')->orderBy('id')->get()->toArray();
        $probe = new class extends IpAuditProbe {
            public function probe(array $ips): array {
                if (count($ips) !== 6 || in_array('192.0.2.1',$ips,true)) {
                    throw new \RuntimeException('Unexpected probe targets');
                }
                $results=[];
                foreach($ips as $ip) {
                    $status = match ($ip) {'10.30.0.1','10.30.0.3'=>'reply','10.30.0.5'=>'error',default=>'no_reply'};
                    $results[$ip]=['status'=>$status,'latency'=>$status==='reply'?1.25:null,'message'=>null];
                }
                return $results;
            }
        };
        $run = app(IpAuditService::class)->start();
        Queue::assertPushedOn('ip-audit', RunIpAudit::class);
        $run = $this->complete($run,$probe);
        $this->assertEquals($before, DB::table('ip_addresses')->orderBy('id')->get()->toArray());
        return $run;
    }

    public function test_all_segments_classification_includes_non_management_interfaces_and_missing_pool_rows(): void
    {
        $run = $this->fixture();
        $this->assertSame(8,$run->total);
        $this->assertSame(['known_active'=>1,'known_no_reply'=>1,'unknown_active'=>1,'unassigned_no_reply'=>2,'pending'=>0,'error'=>1,'not_allowed'=>2],$run->counts());
        $this->assertSame(1,$run->results()->where('ip','10.30.0.1')->sole()->device_count);
        $this->assertSame('ether2',$run->results()->where('ip','10.30.0.2')->sole()->interfaces);
        $this->assertNull($run->results()->where('ip','10.30.0.6')->sole()->ip_address_id);
        DB::table('devices')->where('id',1)->update(['nama'=>'Changed']);
        $this->assertSame('=literal',$run->results()->where('ip','10.30.0.1')->sole()->device_names);
    }

    public function test_intelligence_comparison_capacity_filters_and_reports_are_read_only(): void
    {
        $baseline = $this->fixture();
        $run = $baseline->replicate();
        $run->save();
        foreach ($baseline->results()->get() as $row) {
            $copy = $row->replicate();
            $copy->ip_audit_run_id = $run->id;
            $copy->save();
        }
        $run->results()->where('ip', '10.30.0.1')->update(['ping_status'=>'no_reply','classification'=>'known_no_reply']);
        $run->results()->where('ip', '10.30.0.2')->update(['ping_status'=>'reply','classification'=>'known_active','device_names'=>'Renamed']);
        $run->results()->where('ip', '10.30.0.3')->update(['ping_status'=>'error','classification'=>'error']);
        $run->results()->where('ip', '10.30.0.5')->update(['ping_status'=>'no_reply','classification'=>'unassigned_no_reply']);
        $before = DB::table('ip_audit_results')->orderBy('id')->get()->toArray();
        $inventory = DB::table('ip_addresses')->orderBy('id')->get()->toArray();
        $service = app(IpAuditIntelligence::class);
        $this->assertTrue($service->comparable($run, $baseline));
        $this->assertSame(['new_reply'=>1,'lost_reply'=>1,'unchanged'=>2,'unknown'=>4,'assignment'=>1], $service->changes($run, $baseline));
        $this->assertSame('10.30.0.1', $service->results($run, $baseline)->where('reachability_change','lost_reply')->sole()->ip);
        $this->assertSame('10.30.0.2', $service->results($run, $baseline)->where('assignment_change',1)->sole()->ip);
        $this->assertNull($service->results($run, $baseline)->where('ip','10.30.0.3')->sole()->assignment_change);
        $capacity = $service->capacity($run);
        $this->assertSame(['segment'=>'10.30.0.0/29','total'=>6,'assigned'=>2,'active_unassigned'=>0,'candidate'=>3,'unverified'=>1,'unchecked'=>1,'usage'=>33.3],$capacity[0]);
        $this->assertSame(2,$capacity[1]['unverified']);
        $this->assertSame(0.0,$capacity[1]['usage']);

        $this->actingAs($this->operator(false));
        Livewire::test(IpSegmentAudit::class)
            ->assertSet('baselineId',$baseline->id)->assertSee('Perubahan jaringan')
            ->assertSee('Kapasitas subnet')->assertActionVisible('compare')
            ->callAction('compare',['baseline'=>$baseline->id])->assertHasNoActionErrors()
            ->filterTable('reachability_change','lost_reply')->assertCanSeeTableRecords(
                $run->results()->where('ip','10.30.0.1')->get()
            )->assertCanNotSeeTableRecords($run->results()->where('ip','10.30.0.2')->get());
        $this->get(route('ip-audit.download',[$run->id,'pdf','baseline'=>$baseline->id]))->assertOk();
        $xlsx = $this->get(route('ip-audit.download',[$run->id,'xlsx','baseline'=>$baseline->id]))->assertOk();
        $path = $xlsx->baseResponse->getFile()->getPathname();
        try {
            $book = IOFactory::load($path);
            $this->assertSame(['Ringkasan','Semua IP','Rekap Segmen','Temuan','Kapasitas Subnet','Ringkasan Perubahan','Perubahan IP'],$book->getSheetNames());
            $this->assertSame(7,$book->getSheetByName('Perubahan IP')->getHighestRow());
            $book->disconnectWorksheets();
        } finally { @unlink($path); }
        $this->assertEquals($before, DB::table('ip_audit_results')->orderBy('id')->get()->toArray());
        $this->assertEquals($inventory, DB::table('ip_addresses')->orderBy('id')->get()->toArray());
        $this->actingAs(User::create(['name'=>'Denied intelligence','username'=>'denied-intelligence']));
        $this->get(route('ip-audit.download',[$run->id,'xlsx','baseline'=>$baseline->id]))->assertForbidden();
    }

    public function test_recurring_findings_prioritize_current_valid_observations_only(): void
    {
        $first = $this->fixture();
        $service = app(IpAuditIntelligence::class);
        $this->assertSame(['repeat'=>0,'review'=>2,'none'=>6], $service->findingSummary($first));

        $copyRun = function (IpAuditRun $source): IpAuditRun {
            $copy = $source->replicate();
            $copy->save();
            foreach ($source->results()->get() as $row) {
                $new = $row->replicate();
                $new->ip_audit_run_id = $copy->id;
                $new->save();
            }
            return $copy;
        };

        $older = $first;
        $first = $copyRun($older);
        $second = $copyRun($first);
        $second->results()->where('ip','10.30.0.2')->update(['ping_status'=>'error','classification'=>'error']);
        $second->results()->where('ip','10.30.0.3')->delete();
        $unrelated = $copyRun($first);
        $unrelated->update(['probe_host'=>'another-probe']);
        $incomplete = $copyRun($first);
        $incomplete->update(['status'=>'cancelled']);
        $run = $copyRun($first);
        $run->results()->where('ip','10.30.0.1')->update(['ping_status'=>'no_reply','classification'=>'known_no_reply']);
        $run->results()->where('ip','10.30.0.4')->update(['ping_status'=>'reply','classification'=>'unknown_active']);

        $before = DB::table('ip_audit_results')->orderBy('id')->get()->toArray();
        $this->assertSame([$second->id, $first->id], $service->findingHistory($run));
        $this->assertSame(['repeat'=>2,'review'=>2,'none'=>4], $service->findingSummary($run));
        $rows = $service->findingsResults($run, $first)->get()->keyBy('ip');
        foreach (['10.30.0.2','10.30.0.3'] as $ip) {
            $this->assertSame('repeat', $rows[$ip]->finding_priority);
            $this->assertEquals(2, $rows[$ip]->finding_observations);
        }
        foreach (['10.30.0.1','10.30.0.4'] as $ip) {
            $this->assertSame('review', $rows[$ip]->finding_priority);
            $this->assertEquals(1, $rows[$ip]->finding_observations);
        }
        $this->assertSame('none', $rows['10.30.0.5']->finding_priority);
        $this->assertSame('none', $rows['192.0.2.1']->finding_priority);
        $this->assertSame([], $service->findingSummary($incomplete));
        $this->assertEquals(0, $service->findingsResults($incomplete)->orderBy('finding_observations')->first()->finding_observations);

        $this->actingAs($this->operator(false));
        Livewire::test(IpSegmentAudit::class)
            ->assertSee('Prioritas tindak lanjut')
            ->filterTable('finding_priority','repeat')
            ->assertCanSeeTableRecords($run->results()->whereIn('ip',['10.30.0.2','10.30.0.3'])->get())
            ->assertCanNotSeeTableRecords($run->results()->whereIn('ip',['10.30.0.1','10.30.0.4'])->get())
            ->sortTable('finding_observations', 'desc');
        $this->assertEquals($before, DB::table('ip_audit_results')->orderBy('id')->get()->toArray());
    }

    public function test_intelligence_rejects_incompatible_baselines_and_single_host_capacity(): void
    {
        $baseline = $this->fixture();
        $run = $baseline->replicate();
        $run->save();
        $service = app(IpAuditIntelligence::class);
        $this->assertTrue($service->comparable($run,$baseline));
        $this->assertFalse($service->comparable($baseline,$run));
        $run->probe_host = 'different-probe';
        $this->assertFalse($service->comparable($run,$baseline));
        $run->probe_host = $baseline->probe_host;
        $run->status = 'failed';
        $this->assertFalse($service->comparable($run,$baseline));
        $this->assertSame([], $service->capacity($run));
        $run->status = 'completed';
        $scope = $run->scope;
        $scope[0]['last'] = $scope[0]['first'];
        $run->scope = $scope;
        $run->scope_type = 'ip';
        $run->save();
        $this->assertFalse($service->comparable($run,$baseline));
        $this->assertSame([], $service->capacity($run));
        $this->assertNull($service->baseline($run,$baseline->id));
        $this->actingAs($this->operator(false));
        $this->get(route('ip-audit.download',[$run->id,'pdf','baseline'=>$baseline->id]))->assertStatus(422);
    }

    public function test_segment_22_covers_every_host_in_bounded_batches_and_rejects_overlap(): void
    {
        $network=$this->segment('10.40.0.1',22);
        $probe = new class extends IpAuditProbe {
            public int $calls=0;
            public function probe(array $ips): array {
                if (count($ips)>96) { throw new \RuntimeException('Batch exceeded'); }
                $this->calls++;
                return array_fill_keys($ips,['status'=>'no_reply','latency'=>null,'message'=>null]);
            }
        };
        $run=app(IpAuditService::class)->start($network->id);
        try { app(IpAuditService::class)->start(); $this->fail('Concurrent audit accepted'); }
        catch (ValidationException) {}
        $this->complete($run,$probe);
        $this->assertSame(1022,$run->total);
        $this->assertSame(1022,$run->counts()['unassigned_no_reply']);
        $this->assertSame('10.40.0.1',$run->results()->orderBy('ip_numeric')->first()->ip);
        $this->assertSame('10.40.3.254',$run->results()->orderByDesc('ip_numeric')->first()->ip);
        $this->assertSame(11,$probe->calls);
        $single=app(IpAuditService::class)->start($network->id,'10.40.3.254');
        $this->assertSame(1,$single->total);
        app(IpAuditService::class)->cancel($single);
        try {
            app(IpAuditService::class)->start($network->id,'10.40.3.255');
            $this->fail('Broadcast must not be scanned.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('ip', $e->errors());
        }
    }

    public function test_reports_download_and_preserve_text_and_permissions(): void
    {
        $run=$this->fixture();
        $this->actingAs($this->operator(false));
        $pdf=$this->get(route('ip-audit.download',[$run->id,'pdf']))->assertOk()->assertHeader('Content-Type','application/pdf');
        $this->assertStringStartsWith('%PDF-',$pdf->getContent());
        $this->assertMatchesRegularExpression('/\/MediaBox\s*\[\s*0(?:\.0+)?\s+0(?:\.0+)?\s+841\.\d+\s+595\.\d+\s*\]/',$pdf->getContent());
        $this->assertGreaterThanOrEqual(3, preg_match_all('/\/Type\s*\/Page\b/', $pdf->getContent()));
        $xlsx=$this->get(route('ip-audit.download',[$run->id,'xlsx']))->assertOk();
        $path=$xlsx->baseResponse->getFile()->getPathname();
        try {
            $book=IOFactory::load($path);
            $this->assertSame(['Ringkasan','Semua IP','Rekap Segmen','Temuan','Kapasitas Subnet'],$book->getSheetNames());
            $sheet=$book->getSheetByName('Semua IP');
            $this->assertSame(9,$sheet->getHighestRow());
            $this->assertSame('=literal',(string) $sheet->getCell('E2')->getValue());
            $this->assertContains($sheet->getCell('E2')->getDataType(), [DataType::TYPE_STRING, DataType::TYPE_INLINE]);
            $this->assertSame('10.30.0.1',(string) $sheet->getCell('B2')->getValue());
            $this->assertSame(6,$book->getSheetByName('Temuan')->getHighestRow());
            $book->disconnectWorksheets();
        } finally { @unlink($path); }
        $this->assertFalse(IpAuditService::canScan(auth()->user()));
        $this->actingAs(User::create(['name'=>'No access','username'=>'no-access']));
        $this->get(route('ip-audit.download',[$run->id,'xlsx']))->assertForbidden();
        $this->get(IpSegmentAudit::getUrl())->assertForbidden();
    }

    public function test_pdf_paginated_with_all_hosts_and_long_inventory_fields(): void
    {
        $network = $this->segment('10.81.0.1', 24);
        $probe = new class extends IpAuditProbe {
            public function probe(array $ips): array {
                return array_fill_keys($ips, ['status'=>'no_reply', 'latency'=>null, 'message'=>null]);
            }
        };
        $run = $this->complete(app(IpAuditService::class)->start($network->id), $probe);
        $run->results()->where('ip','10.81.0.1')->update([
            'device_names'=>str_repeat('Perangkat-Jaringan ',500),
            'device_types'=>'Switch',
            'locations'=>'Ruang server',
            'interfaces'=>'ether1',
            'device_count'=>1,
            'classification'=>'known_no_reply',
        ]);
        $before = $run->results()->count();
        $this->actingAs($this->operator(false));
        $pdf = $this->get(route('ip-audit.download',[$run->id,'pdf']))->assertOk();
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->assertGreaterThan(10, preg_match_all('/\/Type\s*\/Page\b/', $pdf->getContent()));
        $this->assertSame(254, $before);
        $this->assertSame($before, $run->results()->count());
    }

    public function test_filament_page_read_only_and_scan_actions(): void
    {
        $network = $this->segment('10.50.0.1',30);
        $this->actingAs($this->operator());
        Livewire::test(IpSegmentAudit::class)
            ->assertActionVisible('scanAll')->assertActionVisible('scanSelected')
            ->callAction('scanSelected',['network'=>$network->id,'ip'=>'10.50.0.1'])->assertHasNoActionErrors()
            ->assertSee('Audit #');
        $run=IpAuditRun::sole();
        $this->assertSame(1,$run->total);
        $this->actingAs($this->operator(false));
        Livewire::test(IpSegmentAudit::class)->assertActionHidden('scanAll')->assertActionHidden('scanSelected');
    }

    public function test_real_database_queue_chains_batches_and_cancellation(): void
    {
        Queue::swap($this->queueManager);
        (require database_path('migrations/2024_04_02_105858_create_jobs_table.php'))->up();
        $network = $this->segment('10.70.0.1',25);
        $probe = new class extends IpAuditProbe {
            public int $calls = 0;
            public function probe(array $ips): array {
                $this->calls++;
                return array_fill_keys($ips,['status'=>'reply','latency'=>0.25,'message'=>null]);
            }
        };
        $this->app->instance(IpAuditProbe::class, $probe);
        $service = app(IpAuditService::class);
        $run = $service->start($network->id);
        $this->assertSame(1, DB::table('jobs')->where('queue','ip-audit')->count());
        for ($i=0; $i<2; $i++) {
            $this->artisan('queue:work', ['connection'=>'ip-audit','--queue'=>'ip-audit','--once'=>true,'--sleep'=>0,'--tries'=>3,'--timeout'=>180])->assertSuccessful();
        }
        $this->assertSame('completed', $run->fresh()->status);
        $this->assertSame(126, $run->fresh()->counts()['unknown_active']);
        $this->assertSame(2, $probe->calls);
        $this->assertSame(0,DB::table('jobs')->count());

        $cancelled = $service->start($network->id);
        $service->cancel($cancelled);
        $this->artisan('queue:work', ['connection'=>'ip-audit','--queue'=>'ip-audit','--once'=>true,'--sleep'=>0])->assertSuccessful();
        $this->assertSame('cancelled', $cancelled->fresh()->status);
        $this->assertSame(2, $probe->calls);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_snapshot_preparation_resumes_across_jobs_without_duplicates(): void
    {
        $network = $this->segment('10.80.0.1',19);
        $service = app(IpAuditService::class);
        $run = $service->start($network->id);
        $this->assertFalse($service->prepare($run));
        $this->assertSame(4000,$run->results()->count());
        $this->assertFalse($service->prepare($run));
        $this->assertSame(8000,$run->results()->count());
        $this->assertTrue($service->prepare($run));
        $this->assertSame(8190,$run->results()->count());
        $this->assertTrue($service->prepare($run));
        $this->assertSame(8190,$run->results()->count());
        $this->assertSame(8190,$run->counts()['pending']);
    }

    public function test_probe_error_distinct_from_no_reply_and_schedule_opt_in(): void
    {
        $this->assertSame('reply',IpAuditProbe::interpret(0,'time=0.31 ms')['status']);
        $this->assertSame('no_reply',IpAuditProbe::interpret(1,'100% packet loss')['status']);
        $this->assertSame('error',IpAuditProbe::interpret(1,'Destination Host Unreachable')['status']);
        $this->assertSame('error',IpAuditProbe::interpret(2,'Permission denied')['status']);
        $this->assertFalse(config('ip_audit.scheduled'));
        $this->assertArrayHasKey('ip_audit.schedule_at',OperationalSettings::catalog());
        $this->segment('10.60.0.1',30);
        app(IpAuditService::class)->schedule();
        $this->assertSame(0, IpAuditRun::count());
        config(['ip_audit.scheduled'=>true]);
        app(IpAuditService::class)->schedule();
        $this->assertSame('Scheduler',IpAuditRun::sole()->requested_by);
    }
}
