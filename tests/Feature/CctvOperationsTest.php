<?php

namespace Tests\Feature;

use App\Filament\Pages\CctvCenter;
use App\Filament\Pages\CctvOperations;
use App\Filament\Pages\CctvViewGroups;
use App\Filament\Pages\NvrCenter;
use App\Jobs\ProcessCctvOperation;
use App\Models\CctvOperation;
use App\Models\CctvProfile;
use App\Models\CctvViewGroup;
use App\Models\Device;
use App\Models\DeviceCredential;
use App\Models\User;
use App\Services\CctvFleetService;
use App\Services\CctvIsapi;
use App\Services\CctvSettings;
use App\Services\ServerClockHealth;
use App\Support\CctvDevice;
use App\Support\CctvGroups;
use App\Support\CctvHealth;
use App\Support\CctvRecorderHealth;
use App\Support\CctvRecorderInventory;
use App\Support\CctvRecordingAudit;
use App\Support\CctvProtocolException;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Mockery;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CctvOperationsTest extends TestCase
{
    private User $admin;
    private int $cameraType;
    private int $recorderType;
    private int $network;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:',
            'cache.default'=>'array','queue.default'=>'database','cmdb.cctv.health_enabled'=>false,
            'cmdb.cctv.alerts_enabled'=>false,'cmdb.cctv.health_interval_minutes'=>120,
            'cmdb.cctv.health_max_per_cycle'=>1]);
        DB::purge('sqlite');
        Artisan::call('migrate',['--force'=>true]);
        $this->admin = User::create(['name'=>'CCTV QA','username'=>'cctv-ops-qa','is_active'=>true]);
        $this->admin->assignRole(Role::findOrCreate('super_admin','web'));
        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getDefaultPanel());
        $this->cameraType = DB::table('type_devices')->insertGetId(['nama'=>'IP Camera','kode'=>'CAM','keterangan'=>'QA']);
        $this->recorderType = DB::table('type_devices')->insertGetId(['nama'=>'CCTV NVR','kode'=>'NVR','keterangan'=>'QA']);
        $this->network = DB::table('networks')->insertGetId(['address'=>'192.168.42.0','netmask'=>'255.255.255.0','netmask_original'=>24,
            'network'=>'192.168.42.0','broadcast'=>'192.168.42.255','hostMin'=>'192.168.42.1','hostMax'=>'192.168.42.254','hostPerNet'=>'254']);
        Queue::fake([ProcessCctvOperation::class]);
        Http::preventStrayRequests();
        $clock = Mockery::mock(ServerClockHealth::class);
        $clock->shouldReceive('status')->andReturn(['synchronized'=>true,'message'=>'Synthetic']);
        $clock->shouldReceive('assertSynchronized')->andReturnNull();
        $this->app->instance(ServerClockHealth::class,$clock);
    }

    private function camera(int $suffix, bool $recorder = false, array $profile = [], array $device = []): Device
    {
        $ip = DB::table('ip_addresses')->insertGetId(['network_id'=>$this->network,'nama'=>'192.168.42.'.$suffix,'status'=>true]);
        $d = Device::findOrFail(DB::table('devices')->insertGetId(array_replace([
            'nama'=>($recorder?'NVR ':'Camera ').$suffix,'type_device_id'=>$recorder?$this->recorderType:$this->cameraType,
            'ip_address_id'=>$ip,'monitoring_enabled'=>true,'monitoring_status'=>'online','last_checked_at'=>now(),
        ],$device)));
        CctvProfile::create(array_replace([
            'device_id'=>$d->id,'enabled'=>true,'live_enabled'=>!$recorder,'scheme'=>'http','port'=>80,
            'verify_tls'=>true,'rtsp_port'=>554,'channel'=>1,'revision'=>(string)Str::uuid(),
            'summary'=>['identity'=>['model'=>'QA']], 'state'=>'connected','checked_at'=>now(),
        ],$profile));
        $credential = new DeviceCredential(['device_id'=>$d->id,'credential_type'=>'cctv-isapi']);
        $credential->username='synthetic-user';
        $credential->secret='synthetic-password';
        $credential->save();
        return $d->fresh();
    }

    public function test_nvr_channel_inventory_reconciles_fresh_ipv4_without_mutating_inventory(): void
    {
        $legacy = $this->camera(50);
        $interfaceOnly = $this->camera(51,false,[],['ip_address_id'=>null]);
        $shared = $this->camera(52);
        $otherRecorder = $this->camera(53,true);
        $ip51 = DB::table('ip_addresses')->where('nama','192.168.42.51')->value('id');
        DB::table('device_interfaces')->insert([
            ['device_id'=>$legacy->id,'ip_address_id'=>$legacy->ip_address_id,'name'=>'eth0','is_management'=>true],
            ['device_id'=>$interfaceOnly->id,'ip_address_id'=>$ip51,'name'=>'eth0','is_management'=>false],
            ['device_id'=>$interfaceOnly->id,'ip_address_id'=>$shared->ip_address_id,'name'=>'eth1','is_management'=>false],
        ]);
        $inventory = [
            ['id'=>1,'name'=>'Lobby','ip'=>'192.168.42.50'],
            ['id'=>2,'name'=>'Hall','ip'=>'192.168.42.51'],
            ['id'=>3,'name'=>'Shared','ip'=>'192.168.42.52'],
            ['id'=>4,'name'=>'Recorder','ip'=>'192.168.42.53'],
            ['id'=>5,'name'=>'Unmapped','ip'=>'192.168.42.250'],
            ['id'=>6,'name'=>'Duplicate A','ip'=>'192.168.42.50'],
            ['id'=>7,'name'=>'Duplicate B','ip'=>'192.168.42.50'],
            ['id'=>8,'name'=>'No IP','ip'=>null],
        ];
        // Use a different assigned IP for the unique legacy + interface test.
        $extra = $this->camera(54);
        DB::table('device_interfaces')->insert(['device_id'=>$extra->id,'ip_address_id'=>$extra->ip_address_id,'name'=>'eth0','is_management'=>true]);
        $inventory[0]['ip'] = '192.168.42.54';
        $d = $this->camera(55,true,['summary'=>['recorder'=>['inventory'=>$inventory,'channels'=>[['id'=>9,'online'=>true]]]]]);
        $before = [];
        foreach (['devices','device_interfaces','ip_addresses'] as $table) {
            $before[$table] = DB::table($table)->orderBy('id')->get()->toArray();
        }
        Http::fake();

        $audit = CctvRecorderInventory::compare($d,$this->admin);
        $this->assertTrue($audit['fresh']);
        $rows = collect($audit['rows'])->keyBy('id');
        $this->assertSame(['candidate','candidate','ambiguous','other','unmapped','duplicate','duplicate','unknown','unknown'],
            $rows->pluck('inventory_status')->values()->all());
        $this->assertSame('Camera 54',$rows[1]['inventory_name']);
        $this->assertSame(1,$rows[1]['inventory_count']);
        $this->assertSame('Camera 51',$rows[2]['inventory_name']);
        $this->assertSame(2,$rows[3]['inventory_count']);
        $this->assertNull($rows[3]['inventory_name']);
        $this->assertSame($otherRecorder->nama,$rows[4]['inventory_name']);
        $this->assertNull($rows[6]['inventory_name']);
        $this->assertSame(2,$audit['counts']['duplicate']);
        $this->assertSame(2,$audit['counts']['unknown']);

        Livewire::test(NvrCenter::class)->mountTableAction('details',$d)
            ->assertSee('Kandidat kamera (IP)')->assertSee('IP berulang di NVR ini')->assertSee('Camera 54');
        Livewire::test(NvrCenter::class)->callTableAction('exportChannels',$d)
            ->assertFileDownloaded('nvr-kanal-'.$d->id.'.xlsx');

        foreach ($before as $table=>$records) {
            $this->assertEquals($records,DB::table($table)->orderBy('id')->get()->toArray());
        }
        Http::assertNothingSent();

        foreach ([['checked_at'=>now()->subHours(5)],['checked_at'=>now(),'state'=>'failed'],['state'=>'connected','enabled'=>false]] as $changes) {
            $d->cctvProfile()->update($changes);
            $stale = CctvRecorderInventory::compare($d->fresh(),$this->admin);
            $this->assertFalse($stale['fresh']);
            $this->assertSame(9,$stale['counts']['stale']);
            $this->assertNull($stale['rows'][0]['inventory_name']);
            $this->assertNull($stale['rows'][0]['inventory_count']);
        }
        Livewire::test(NvrCenter::class)->assertTableActionHidden('exportChannels',$d->fresh());
        Http::assertNothingSent();
    }

    public function test_nvr_inventory_reconciliation_rejects_unauthorized_actor_and_non_recorder(): void
    {
        $recorder = $this->camera(56,true);
        $camera = $this->camera(57);
        $operator = User::create(['name'=>'Operator QA','username'=>'operator-inventory-qa','is_active'=>true]);
        foreach ([[$recorder,$operator],[$camera,$this->admin],[$recorder,null]] as [$device,$actor]) {
            try {
                CctvRecorderInventory::compare($device,$actor);
                $this->fail('Reconciliation should reject access.');
            } catch (HttpException $e) {
                $this->assertSame(403,$e->getStatusCode());
            }
        }
    }

    private function recordingFixture(int $suffix = 70): Device
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-17T00:00:00Z'));
        return $this->camera($suffix,true,['summary'=>['recorder'=>[
            'inventory'=>[['id'=>1,'name'=>'Lab','ip'=>'192.168.42.1']],
            'streams'=>[101,201],
        ]]]);
    }

    private function searchResponse(string $id,string $status,array $intervals,int $track=101): string
    {
        $matches = '';
        foreach ($intervals as [$a,$b]) {
            $matches .= '<searchMatchItem><trackID>'.$track.'</trackID><timeSpan><startTime>'.$a.'</startTime><endTime>'.$b.'</endTime></timeSpan>'
                .'<mediaSegmentDescriptor><contentType>video</contentType><playbackURI>rtsp://synthetic:secret@192.0.2.1/video</playbackURI></mediaSegmentDescriptor></searchMatchItem>';
        }
        return '<?xml version="1.0"?><CMSearchResult xmlns="http://www.isapi.org/ver20/XMLSchema"><searchID>'.$id.'</searchID>'
            .'<responseStatus>'.($status==='NO MATCHES'?'false':'true').'</responseStatus><responseStatusStrg>'.$status.'</responseStatusStrg>'
            .'<numOfMatches>'.count($intervals).'</numOfMatches><matchList>'.$matches.'</matchList></CMSearchResult>';
    }

    private function searchId($request): string
    {
        $this->assertSame('POST',$request->method());
        $this->assertStringContainsString('/ISAPI/ContentMgmt/search',$request->url());
        $this->assertMatchesRegularExpression('~<trackID>101</trackID>~',$request->body());
        $this->assertStringContainsString('<maxResults>100</maxResults>',$request->body());
        preg_match('~<searchID>([0-9a-f-]+)</searchID>~',$request->body(),$matches);
        $this->assertNotEmpty($matches[1] ?? null);
        return $matches[1];
    }

    public function test_recording_audit_merges_index_intervals_and_reports_gaps_without_reading_video(): void
    {
        $d = $this->recordingFixture();
        $before = $d->cctvProfile->getAttributes();
        $queries = [];
        Http::fake(['http://192.168.42.70/ISAPI/ContentMgmt/search'=>function ($request) use (&$queries) {
            $id = $this->searchId($request);
            $queries[] = $id;
            $this->assertStringContainsString('<startTime>2026-12-16T00:00:00Z</startTime>',$request->body());
            $this->assertStringContainsString('<endTime>2026-12-17T00:00:00Z</endTime>',$request->body());
            if (count($queries)===1) {
                $this->assertStringContainsString('<searchResultPostion>0</searchResultPostion>',$request->body());
                return Http::response($this->searchResponse(strtoupper($id),'MORE',[
                    ['2026-12-15T23:30:00Z','2026-12-16T01:00:00Z'],
                    ['2026-12-16T00:30:00Z','2026-12-16T02:00:00Z'],
                ]));
            }
            $this->assertStringContainsString('<searchResultPostion>2</searchResultPostion>',$request->body());
            return Http::response($this->searchResponse($id,'OK',[
                ['2026-12-16T10:00:00+07:00','2026-12-16T23:00:00Z'],
            ]));
        }]);
        $audit = app(CctvIsapi::class)->recorderRecordingAudit($d,$this->admin,101,1);
        $this->assertSame('complete',$audit['status']);
        $this->assertSame(79200,$audit['covered_seconds']);
        $this->assertSame(91.67,$audit['coverage']);
        $this->assertSame(1.0,$audit['age_days']);
        $this->assertSame('2026-12-16T00:00:00Z',$audit['first']);
        $this->assertSame('2026-12-16T23:00:00Z',$audit['last']);
        $this->assertSame(2,$audit['gap_count']);
        $this->assertSame([3600,3600],array_column($audit['gaps'],'seconds'));
        $this->assertSame($queries[0],$queries[1]);
        $this->assertStringNotContainsString('rtsp',json_encode($audit));
        $this->assertStringNotContainsString('secret',json_encode($audit));
        $this->assertSame($before,$d->fresh()->cctvProfile->getAttributes());
        $this->assertDatabaseHas('activity_logs',['action'=>'cctv.nvr_recording_audit','subject_id'=>$d->id]);
        Http::assertSentCount(2);
        Queue::assertNothingPushed();
    }

    public function test_recording_audit_empty_index_is_explicit_and_report_can_be_exported(): void
    {
        $d = $this->recordingFixture(71);
        Http::fake(['http://192.168.42.71/ISAPI/ContentMgmt/search'=>fn ($request)=>Http::response($this->searchResponse($this->searchId($request),'NO MATCHES',[]))]);
        $page = Livewire::test(NvrCenter::class)
            ->callTableAction('recordingAudit',$d,['track'=>101,'days'=>1])
            ->assertHasNoTableActionErrors()
            ->assertSet('recordingAudit.status','empty')
            ->assertSet('recordingAudit.gap_count',1)
            ->assertSet('recordingAudit.covered_seconds',0)
            ->assertSee('Tidak ada hasil indeks')
            ->assertSee('86400 detik');
        $page->call('exportRecordingAudit')->assertFileDownloaded('nvr-audit-rekaman-'.$d->id.'.xlsx');
        $page->call('clearRecordingAudit')->assertSet('recordingAudit',null);
        Http::assertSentCount(1);
    }

    public function test_recording_audit_never_assigns_gaps_to_partial_or_repeated_pages(): void
    {
        $d = $this->recordingFixture(72);
        $repeated = false;
        $calls = 0;
        Http::fake(['http://192.168.42.72/ISAPI/ContentMgmt/search'=>function ($request) use (&$repeated,&$calls) {
            $id = $this->searchId($request);
            $hour = $repeated ? 1 : ++$calls;
            return Http::response($this->searchResponse($id,'MORE',[
                [sprintf('2026-12-16T%02d:00:00Z',$hour),sprintf('2026-12-16T%02d:30:00Z',$hour)],
            ]));
        }]);
        $partial = app(CctvIsapi::class)->recorderRecordingAudit($d,$this->admin,101,1);
        $this->assertSame('partial',$partial['status']);
        $this->assertSame(5400,$partial['covered_seconds']);
        $this->assertNull($partial['gap_count']);
        $this->assertSame([],$partial['gaps']);
        Http::assertSentCount(CctvRecordingAudit::MAX_PAGES);

        $repeated = true;
        $partial = app(CctvIsapi::class)->recorderRecordingAudit($d,$this->admin,101,1);
        $this->assertSame('partial',$partial['status']);
        $this->assertSame(1800,$partial['covered_seconds']);
        $this->assertNull($partial['gap_count']);
        Http::assertSentCount(CctvRecordingAudit::MAX_PAGES+2);
    }

    public function test_recording_audit_rejects_invalid_index_and_http_failure_instead_of_reporting_empty(): void
    {
        $d = $this->recordingFixture(73);
        $mode = '';
        Http::fake(['http://192.168.42.73/ISAPI/ContentMgmt/search'=>function ($request) use (&$mode) {
            $id = $this->searchId($request);
            $valid = $this->searchResponse($id,'OK',[['2026-12-16T01:00:00Z','2026-12-16T02:00:00Z']]);
            return match ($mode) {
                'id'=>Http::response(str_replace($id,'wrong-id',$valid)),
                'track'=>Http::response(str_replace('<trackID>101','<trackID>201',$valid)),
                'bad-time'=>Http::response(str_replace('2026-12-16T01:00:00Z','2026-02-30T01:00:00Z',$valid)),
                'no-zone'=>Http::response(str_replace('2026-12-16T01:00:00Z','2026-12-16T01:00:00',$valid)),
                'count'=>Http::response(str_replace('<numOfMatches>1','<numOfMatches>2',$valid)),
                'media'=>Http::response(str_replace('<contentType>video','<contentType>picture',$valid)),
                'dtd'=>Http::response('<!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><x>&e;</x>'),
                'denied'=>Http::response('',403),
                default=>Http::response('',404),
            };
        }]);
        foreach (['id','track','bad-time','no-zone','count','media','dtd','denied','unsupported'] as $mode) {
            try {
                app(CctvIsapi::class)->recorderRecordingAudit($d,$this->admin,101,1);
                $this->fail('Invalid or denied search must not be reported as an empty index: '.$mode);
            } catch (CctvProtocolException $e) {
                $this->assertStringNotContainsString('synthetic:secret',$e->getMessage());
            }
        }
        Http::assertSentCount(9);
        $this->assertDatabaseMissing('activity_logs',['action'=>'cctv.nvr_recording_audit','subject_id'=>$d->id]);
    }

    public function test_recording_audit_checks_actor_track_freshness_and_revision_before_network_access(): void
    {
        $d = $this->recordingFixture(74);
        $other = User::create(['name'=>'Operator QA','username'=>'recording-operator-qa','is_active'=>true]);
        Http::fake();
        foreach ([[$other,101,1,403],[$this->admin,301,1,422],[$this->admin,101,31,422]] as [$actor,$track,$days,$status]) {
            try {
                app(CctvIsapi::class)->recorderRecordingAudit($d,$actor,$track,$days);
                $this->fail('Unauthorized recording search.');
            } catch (HttpException $e) {
                $this->assertSame($status,$e->getStatusCode());
            }
        }
        $d->cctvProfile()->update(['checked_at'=>now()->subHours(5)]);
        try {
            app(CctvIsapi::class)->recorderRecordingAudit($d,$this->admin,101,1);
            $this->fail('Stale recording search.');
        } catch (HttpException $e) {
            $this->assertSame(422,$e->getStatusCode());
        }
        Http::assertNothingSent();
        Livewire::test(NvrCenter::class)->assertTableActionHidden('recordingAudit',$d->fresh());
    }

    public function test_recording_audit_rejects_concurrency_unapproved_address_and_untrusted_clock(): void
    {
        $d = $this->recordingFixture(76);
        Http::fake();
        $lock = Cache::lock('cctv:nvr-recording-search:'.$d->id,30);
        $this->assertTrue($lock->get());
        try {
            app(CctvIsapi::class)->recorderRecordingAudit($d,$this->admin,101,1);
            $this->fail('Concurrent recording query.');
        } catch (CctvProtocolException $e) {
            $this->assertStringContainsString('sedang berjalan',$e->getMessage());
        } finally {
            $lock->release();
        }
        DB::table('ip_addresses')->where('id',$d->ip_address_id)->update(['nama'=>'192.0.2.10']);
        try {
            app(CctvIsapi::class)->recorderRecordingAudit($d,$this->admin,101,1);
            $this->fail('Unapproved NVR address.');
        } catch (CctvProtocolException $e) {
            $this->assertStringContainsString('subnet',$e->getMessage());
        }
        DB::table('ip_addresses')->where('id',$d->ip_address_id)->update(['nama'=>'192.168.42.76']);
        $clock = Mockery::mock(ServerClockHealth::class);
        $clock->shouldReceive('status')->andReturn(['synchronized'=>false,'message'=>'Synthetic']);
        $this->app->instance(ServerClockHealth::class,$clock);
        try {
            app(CctvIsapi::class)->recorderRecordingAudit($d,$this->admin,101,1);
            $this->fail('Untrusted server clock.');
        } catch (CctvProtocolException $e) {
            $this->assertStringContainsString('Jam server',$e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_recording_audit_stops_when_profile_changes_during_query(): void
    {
        $d = $this->recordingFixture(75);
        Http::fake(['http://192.168.42.75/ISAPI/ContentMgmt/search'=>function ($request) use ($d) {
            $d->cctvProfile()->update(['revision'=>(string)Str::uuid()]);
            return Http::response($this->searchResponse($this->searchId($request),'MORE',[
                ['2026-12-16T01:00:00Z','2026-12-16T02:00:00Z'],
            ]));
        }]);
        try {
            app(CctvIsapi::class)->recorderRecordingAudit($d,$this->admin,101,1);
            $this->fail('Profile changed during query.');
        } catch (CctvProtocolException $e) {
            $this->assertStringContainsString('berubah',$e->getMessage());
        }
        Http::assertSentCount(1);
    }

    private function fleet(): CctvFleetService
    {
        return app(CctvFleetService::class);
    }

    private function runItem(CctvOperation $item): void
    {
        (new ProcessCctvOperation($item->id))->handle($this->fleet(),app(CctvIsapi::class));
    }

    public function test_bulk_check_is_queued_idempotent_and_measures_clock_without_writes(): void
    {
        $d = $this->camera(10);
        $time = gmdate('Y-m-d\TH:i:s\Z',time()+120);
        Http::fake([
            'http://192.168.42.10/ISAPI/System/deviceInfo'=>Http::response('<DeviceInfo><model>QA-camera</model></DeviceInfo>'),
            'http://192.168.42.10/ISAPI/System/time'=>Http::response('<Time><localTime>'.$time.'</localTime></Time>'),
        ]);
        $result = $this->fleet()->start('check',$this->admin,[$d->id]);
        $this->assertSame(1,$result['queued']);
        $this->assertSame(0,$this->fleet()->start('check',$this->admin,[$d->id])['queued']);
        Queue::assertPushed(ProcessCctvOperation::class,1);
        Http::assertNothingSent();
        $item = CctvOperation::where('batch_id',$result['batch'])->sole();
        $this->runItem($item);
        $this->assertSame('success',$item->fresh()->status);
        $this->assertGreaterThan(100,CctvHealth::drift($d->fresh()));
        $this->assertSame(1,CctvHealth::snapshot()['drift']);
        $this->runItem($item);
        Http::assertSentCount(2);
        Http::assertNotSent(fn ($r)=>$r->method()!=='GET');
    }

    public function test_scheduled_health_is_opt_in_bounded_and_stops_after_failed_auth(): void
    {
        $a = $this->camera(11,false,['checked_at'=>now()->subHours(3)]);
        $b = $this->camera(12,false,['checked_at'=>now()->subHours(3)]);
        Http::fake(['http://192.168.42.11/ISAPI/System/deviceInfo'=>Http::response('',401)]);
        $this->fleet()->tick();
        Queue::assertNothingPushed();
        config(['cmdb.cctv.health_enabled'=>true]);
        $this->fleet()->tick();
        $this->assertSame(1,CctvOperation::count());
        $item = CctvOperation::sole();
        $this->assertSame($a->id,$item->device_id);
        $this->assertSame('scheduled',$item->source);
        $this->runItem($item);
        $this->assertSame('failed',$item->fresh()->status);
        $this->assertSame('failed',CctvHealth::isapi($a->fresh()));
        Http::assertSentCount(1);
        $this->fleet()->tick();
        $this->assertSame(2,CctvOperation::count());
        $this->assertSame($b->id,CctvOperation::orderByDesc('id')->first()->device_id);
        $this->travel(3)->hours();
        $a->forceFill(['last_checked_at'=>now()])->save();
        $this->fleet()->tick();
        $this->assertSame(1,CctvOperation::where('device_id',$a->id)->count());
    }

    public function test_queued_job_revalidates_actor_revision_and_scheduled_opt_in(): void
    {
        $a = $this->camera(13);
        $b = $this->camera(14);
        $this->fleet()->start('check',$this->admin,[$a->id,$b->id]);
        $a->cctvProfile->update(['revision'=>(string)Str::uuid()]);
        $item = CctvOperation::where('device_id',$a->id)->sole();
        $this->runItem($item);
        $this->assertSame('skipped',$item->fresh()->status);
        $this->admin->removeRole('super_admin');
        $item = CctvOperation::where('device_id',$b->id)->sole();
        $this->runItem($item);
        $this->assertSame('skipped',$item->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_reboot_is_explicit_staggered_and_not_repeated_on_delayed_delivery(): void
    {
        $a = $this->camera(15);
        $b = $this->camera(16);
        try {
            $this->fleet()->start('reboot',$this->admin);
            $this->fail('Reboot all without selected IDs must fail.');
        } catch (ValidationException) {}
        Http::fake(['http://192.168.42.15/ISAPI/System/reboot'=>Http::response('<ResponseStatus><statusCode>1</statusCode></ResponseStatus>')]);
        $this->assertSame(2,$this->fleet()->start('reboot',$this->admin,[$a->id,$b->id])['queued']);
        $one = CctvOperation::where('device_id',$a->id)->sole();
        $two = CctvOperation::where('device_id',$b->id)->sole();
        $this->assertGreaterThanOrEqual(20,$two->available_at->timestamp-$one->available_at->timestamp);
        $this->runItem($two);
        $this->assertSame('queued',$two->fresh()->status);
        $this->travel(21)->seconds();
        $this->runItem($one->fresh());
        $this->runItem($two->fresh());
        $this->assertSame('sent',$one->fresh()->status);
        $this->assertSame('skipped',$two->fresh()->status);
        $this->runItem($one->fresh());
        Http::assertSentCount(1);
        Http::assertSent(fn ($r)=>$r->method()==='PUT');
    }

    public function test_clock_sync_does_not_send_when_server_clock_is_untrusted(): void
    {
        $d = $this->camera(17);
        $clock = Mockery::mock(ServerClockHealth::class);
        $clock->shouldReceive('assertSynchronized')->andThrow(new \App\Support\ServerClockUntrusted('Untrusted'));
        $this->app->instance(ServerClockHealth::class,$clock);
        $this->fleet()->start('clock',$this->admin,[$d->id]);
        $item = CctvOperation::sole();
        $this->runItem($item);
        $this->assertSame('skipped',$item->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_duplicate_endpoint_and_stale_queue_are_not_contacted(): void
    {
        $a = $this->camera(18);
        $b = $this->camera(19,false,[],['ip_address_id'=>$a->ip_address_id]);
        $this->assertSame(0,$this->fleet()->start('check',$this->admin,[$a->id,$b->id])['queued']);
        $c = $this->camera(20);
        $this->fleet()->start('check',$this->admin,[$c->id]);
        $item = CctvOperation::sole();
        $item->update(['available_at'=>now()->subHours(2)]);
        $this->fleet()->tick();
        $this->assertSame('skipped',$item->fresh()->status);
        $this->runItem($item->fresh());
        Http::assertNothingSent();
    }

    public function test_saved_view_groups_are_private_and_revalidate_current_cameras(): void
    {
        $a = $this->camera(21);
        $b = $this->camera(22);
        $nvr = $this->camera(23,true);
        $group = CctvGroups::save($this->admin,['name'=>'Gedung A','device_ids'=>[$b->id,$a->id]]);
        $this->assertSame([$b->id,$a->id],CctvGroups::open($this->admin,$group));
        $a->cctvProfile->update(['live_enabled'=>false]);
        $this->assertSame([$b->id],CctvGroups::open($this->admin,$group));
        try {
            CctvGroups::save($this->admin,['name'=>'Invalid','device_ids'=>[$nvr->id]]);
            $this->fail('NVR is not a live view camera.');
        } catch (ValidationException) {}
        $other = User::create(['name'=>'Other QA','username'=>'cctv-other-qa','is_active'=>true]);
        $other->assignRole('super_admin');
        try {
            CctvGroups::open($other,$group);
            $this->fail('Group belongs to another admin.');
        } catch (HttpException $e) {
            $this->assertSame(403,$e->getStatusCode());
        }
        Livewire::test(CctvViewGroups::class)->assertCanSeeTableRecords([$group]);
        $this->actingAs($other);
        Livewire::test(CctvViewGroups::class)->assertCanNotSeeTableRecords([$group]);
        Http::assertNothingSent();
    }

    public function test_nvr_read_only_storage_and_recording_status_are_allowlisted(): void
    {
        $d = $this->camera(24,true);
        Http::fake([
            'http://192.168.42.24/ISAPI/System/deviceInfo'=>Http::response('<DeviceInfo><model>DS-NVR-QA</model><password>ignore</password></DeviceInfo>'),
            'http://192.168.42.24/ISAPI/ContentMgmt/Storage/hdd'=>Http::response('<hddList><hdd><id>1</id><status>ok</status><capacity>1048576</capacity><freeSpace>524288</freeSpace><hddPath>ignore</hddPath></hdd><hdd><id>2</id><status>error</status><capacity>1048576</capacity><freeSpace>0</freeSpace></hdd></hddList>'),
            'http://192.168.42.24/ISAPI/ContentMgmt/InputProxy/channels/status'=>Http::response('<InputProxyChannelStatusList><InputProxyChannelStatus><id>1</id><online>true</online><srcLogin>ignore</srcLogin></InputProxyChannelStatus><InputProxyChannelStatus><id>2</id><online>false</online></InputProxyChannelStatus></InputProxyChannelStatusList>'),
            'http://192.168.42.24/ISAPI/ContentMgmt/InputProxy/channels'=>Http::response('<InputProxyChannelList xmlns="http://www.isapi.org/ver20/XMLSchema"><InputProxyChannel><id>1</id><name>Lab kamera</name><sourceInputPortDescriptor><ipAddress>192.168.254.2</ipAddress><userName>ignore</userName><password>ignore</password></sourceInputPortDescriptor></InputProxyChannel><InputProxyChannel><id>2</id><name>Gerbang</name><sourceInputPortDescriptor><ipAddress>invalid</ipAddress></sourceInputPortDescriptor></InputProxyChannel></InputProxyChannelList>'),
            'http://192.168.42.24/ISAPI/ContentMgmt/StreamingProxy/channels'=>Http::response('<StreamingChannelList><StreamingChannel><id>101</id></StreamingChannel><StreamingChannel><id>102</id></StreamingChannel><StreamingChannel><id>201</id></StreamingChannel><StreamingChannel><id>../../bad</id></StreamingChannel></StreamingChannelList>'),
            'http://192.168.42.24/ISAPI/System/workingstatus/chanStatus?format=json'=>Http::response(['ChanStatus'=>[
                ['chanNo'=>1,'record'=>1,'recordStatus'=>0],['chanNo'=>2,'record'=>0,'recordStatus'=>1,'secret'=>'ignore'],
            ]]),
        ]);
        $this->assertFalse(CctvDevice::supported($d));
        $this->assertTrue(CctvDevice::isRecorder($d));
        $this->assertSame(0,$this->fleet()->start('check',$this->admin,[$d->id])['queued']);
        $this->assertSame(1,$this->fleet()->start('recorder',$this->admin,[$d->id])['queued']);
        $this->runItem(CctvOperation::sole());
        $s = CctvRecorderHealth::summary($d->fresh());
        $this->assertSame('problem',$s['storage']);
        $this->assertEquals(2097152,$s['capacity_mb']);
        $this->assertSame(1,$s['online']);
        $this->assertSame(1,$s['recording']);
        $this->assertSame(1,$s['recording_faults']);
        $this->assertStringNotContainsString('ignore',json_encode($d->fresh()->cctvProfile->summary));
        $this->assertSame(1,CctvHealth::snapshot()['nvr_issues']);
        $channels = CctvRecorderHealth::channelDetails($d->fresh());
        $this->assertSame(['id'=>1,'name'=>'Lab kamera','ip'=>'192.168.254.2','online'=>true,'recording'=>true,'exception'=>0,'stream'=>101],$channels[0]);
        $this->assertNull($channels[1]['ip']);
        $this->assertSame([101=>'Kanal 1 - Lab kamera',201=>'Kanal 2 - Gerbang'],CctvRecorderHealth::snapshotOptions($d->fresh()));
        Http::assertSentCount(6);
        Http::assertNotSent(fn ($r)=>$r->method()!=='GET');
        $this->get(route('cctv.snapshot',['device'=>$d]))->assertForbidden();
        Livewire::test(NvrCenter::class)->assertSee('NVR 24')->mountTableAction('details',$d)
            ->assertSee('DS-NVR-QA')->assertSee('Lab kamera')->assertSee('192.168.254.2')->assertSee('Exception HDD',false);
    }

    public function test_nvr_unsupported_data_does_not_report_health_and_auth_failure_stops(): void
    {
        $d = $this->camera(25,true);
        Http::fake([
            'http://192.168.42.25/ISAPI/System/deviceInfo'=>Http::sequence()
                ->push('<DeviceInfo><model>QA-NVR</model></DeviceInfo>')
                ->push('<DeviceInfo><model>QA-NVR</model></DeviceInfo>'),
            'http://192.168.42.25/ISAPI/ContentMgmt/Storage/hdd'=>Http::sequence()->push('',404)->push('',401),
            'http://192.168.42.25/ISAPI/ContentMgmt/InputProxy/channels/status'=>Http::response('',404),
            'http://192.168.42.25/ISAPI/ContentMgmt/InputProxy/channels'=>Http::response('',404),
            'http://192.168.42.25/ISAPI/ContentMgmt/StreamingProxy/channels'=>Http::response('',404),
            'http://192.168.42.25/ISAPI/System/workingstatus/chanStatus?format=json'=>Http::response('',404),
        ]);
        app(CctvIsapi::class)->inspectRecorder($d,$this->admin);
        $s = CctvRecorderHealth::summary($d->fresh());
        $this->assertSame('unknown',$s['storage']);
        $this->assertNull($s['capacity_mb']);
        $this->assertNull($s['recording_faults']);
        Http::assertSentCount(6);
        try {
            app(CctvIsapi::class)->inspectRecorder($d->fresh(),$this->admin);
            $this->fail('NVR must stop after auth failure.');
        } catch (\App\Support\CctvProtocolException) {}
        $this->assertSame('failed',CctvHealth::isapi($d->fresh()));
        Http::assertSentCount(8);
    }

    public function test_nvr_snapshot_is_advertised_fresh_revision_bound_and_private(): void
    {
        $d = $this->camera(31,true,['summary'=>['recorder'=>[
            'inventory'=>[['id'=>1,'name'=>'Lab','ip'=>'192.168.254.2']],
            'streams'=>[101,201],
        ]]]);
        $camera = $this->camera(32);
        $revision = $d->cctvProfile->revision;
        $url = fn ($device,$stream,$rev) => route('cctv.nvr-snapshot',['device'=>$device,'stream'=>$stream,'revision'=>$rev]);
        $jpeg = "\xFF\xD8\xFFsynthetic\xFF\xD9";
        Http::fake([
            'http://192.168.42.31/ISAPI/ContentMgmt/StreamingProxy/channels/101/picture?videoResolutionWidth=1920&videoResolutionHeight=1080'=>Http::sequence()->push($jpeg)->push('not-jpeg'),
        ]);
        $this->get($url($d,102,$revision))->assertNotFound();
        $this->get($url($d,301,$revision))->assertNotFound();
        $this->get($url($d,101,'wrong-revision'))->assertNotFound();
        $this->get($url($camera,101,$camera->cctvProfile->revision))->assertForbidden();
        Http::assertNothingSent();
        Livewire::test(NvrCenter::class)->mountTableAction('channelSnapshot',$d)
            ->setTableActionData(['stream'=>201])->assertSee('nvr-snapshot/201',false)
            ->setTableActionData(['stream'=>101])->assertSee('Snapshot NVR')->assertSee('nvr-snapshot/101',false)->assertDontSee('nvr-snapshot/201',false);
        Http::assertNothingSent();
        $response = $this->get($url($d,101,$revision))->assertOk()->assertHeader('Content-Type','image/jpeg')
            ->assertHeader('X-Content-Type-Options','nosniff');
        $this->assertSame($jpeg,$response->getContent());
        $this->assertStringContainsString('no-store',$response->headers->get('Cache-Control'));
        $this->get($url($d,101,$revision))->assertStatus(503);
        Http::assertSentCount(2);
        Http::assertNotSent(fn ($r) => $r->method() !== 'GET' || str_contains($r->url(),'192.168.254.2'));
        $d->cctvProfile()->update(['checked_at'=>now()->subDays(2)]);
        $this->get($url($d,101,$revision))->assertNotFound();
        $reader = User::create(['name'=>'NVR reader','username'=>'nvr-snapshot-reader','is_active'=>true]);
        $this->actingAs($reader)->get($url($d,101,$revision))->assertForbidden();
        Http::assertSentCount(2);
    }

    public function test_nvr_channel_metadata_rejects_duplicates_and_unsafe_stream_ids(): void
    {
        $isapi = app(CctvIsapi::class);
        $this->assertNull(CctvRecorderHealth::channelInventory($isapi->parse('<InputProxyChannelList><InputProxyChannel><id>1</id></InputProxyChannel><InputProxyChannel><id>1</id></InputProxyChannel></InputProxyChannelList>')));
        $this->assertSame([101,409601],CctvRecorderHealth::streams($isapi->parse('<StreamingChannelList><StreamingChannel><id>101</id></StreamingChannel><StreamingChannel><id>102</id></StreamingChannel><StreamingChannel><id>101</id></StreamingChannel><StreamingChannel><id>409601</id></StreamingChannel><StreamingChannel><id>409701</id></StreamingChannel><StreamingChannel><id>../101</id></StreamingChannel></StreamingChannelList>')));
    }

    public function test_nvr_settings_never_enable_streaming_and_non_admin_cannot_access_pages(): void
    {
        $d = $this->camera(26,true);
        $settings = app(CctvSettings::class);
        $settings->save($d,$this->admin,array_replace($settings->form($d,$this->admin,true),['live_enabled'=>true]),true);
        $this->assertFalse($d->fresh()->cctvProfile->live_enabled);
        $reader = User::create(['name'=>'Reader QA','username'=>'cctv-ops-reader','is_active'=>true]);
        $this->actingAs($reader);
        foreach ([CctvCenter::class,CctvViewGroups::class,CctvOperations::class,NvrCenter::class] as $page) {
            Livewire::test($page)->assertForbidden();
        }
        Http::assertNothingSent();
    }

    public function test_health_alerts_are_opt_in_and_do_not_repeat_same_incident(): void
    {
        config(['queue.default'=>'sync']);
        $this->camera(27,false,[],['monitoring_status'=>'offline']);
        CctvHealth::notify();
        $this->assertSame(0,DB::table('notifications')->count());
        config(['cmdb.cctv.alerts_enabled'=>true]);
        CctvHealth::notify();
        $this->assertSame(1,DB::table('notifications')->count());
        CctvHealth::notify();
        $this->assertSame(1,DB::table('notifications')->count());
        $this->travel(2)->hours();
        DB::table('devices')->update(['last_checked_at'=>now()]);
        CctvHealth::notify();
        $this->assertSame(1,DB::table('notifications')->count());
    }

    public function test_auto_job_rechecks_toggle_and_does_not_contact_camera_after_opt_out(): void
    {
        $this->camera(28,false,['checked_at'=>now()->subHours(3)]);
        config(['cmdb.cctv.health_enabled'=>true]);
        $this->fleet()->tick();
        $item = CctvOperation::sole();
        config(['cmdb.cctv.health_enabled'=>false]);
        $this->runItem($item);
        $this->assertSame('skipped',$item->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_nvr_uses_the_same_bounded_read_only_schedule(): void
    {
        $d = $this->camera(29,true,['checked_at'=>now()->subHours(3)]);
        config(['cmdb.cctv.health_enabled'=>true]);
        $this->fleet()->tick();
        $item = CctvOperation::sole();
        $this->assertSame('recorder',$item->operation);
        $this->assertSame('scheduled',$item->source);
        $this->assertSame($d->id,$item->device_id);
        $this->assertNull($item->requested_by);
        Http::assertNothingSent();
    }

    public function test_refresh_details_stops_on_auth_failure_after_identity(): void
    {
        $d = $this->camera(30);
        Http::fake([
            'http://192.168.42.30/ISAPI/System/deviceInfo'=>Http::response('<DeviceInfo><model>QA</model></DeviceInfo>'),
            'http://192.168.42.30/ISAPI/System/status'=>Http::response('',401),
        ]);
        $this->fleet()->start('details',$this->admin,[$d->id]);
        $item = CctvOperation::sole();
        $this->runItem($item);
        $this->assertSame('failed',$item->fresh()->status);
        $this->assertSame('failed',CctvHealth::isapi($d->fresh()));
        Http::assertSentCount(2);
    }

    public function test_clock_write_is_aborted_when_management_address_changes_during_read(): void
    {
        $d = $this->camera(31);
        $replacement = DB::table('ip_addresses')->insertGetId(['network_id'=>$this->network,'nama'=>'192.168.42.32']);
        Http::fake([
            'http://192.168.42.31/ISAPI/System/time'=>function () use ($d,$replacement) {
                DB::table('devices')->where('id',$d->id)->update(['ip_address_id'=>$replacement]);
                return Http::response('<Time><timeMode>manual</timeMode><localTime>2026-12-10T09:00:00+07:00</localTime></Time>');
            },
        ]);
        $this->fleet()->start('clock',$this->admin,[$d->id]);
        $item = CctvOperation::sole();
        $this->runItem($item);
        $this->assertSame('uncertain',$item->fresh()->status);
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($r)=>$r->method()==='PUT');
    }
}
