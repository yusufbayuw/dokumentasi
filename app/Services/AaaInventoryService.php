<?php

namespace App\Services;

use App\Jobs\RefreshAaaInventory;
use App\Models\AaaBackend;
use App\Models\AaaInventoryRun;
use App\Models\User;
use App\Support\AaaAccess;
use App\Support\AaaEndpoint;
use App\Support\AaaInventoryException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Validator;

final class AaaInventoryService
{
    public static function autoRefreshMinutes(): int
    {
        return (int) config('aaa.auto_refresh_minutes');
    }

    public static function lockKey(int $id): string
    {
        return 'aaa-inventory-backend-'.$id;
    }

    public function save(User $actor, #[\SensitiveParameter] array $data, ?int $id = null): AaaBackend
    {
        abort_unless(AaaAccess::allowed($actor), 403);
        // A single config lock serializes create/edit with a per-backend refresh.
        $lock = Cache::lock($id === null ? 'aaa-inventory-create' : self::lockKey($id), 220);
        if (! $lock->get()) {
            throw new AaaInventoryException('Backend sedang diproses. Coba lagi setelah selesai.');
        }
        try {
            return DB::transaction(function () use ($actor, $data, $id): AaaBackend {
                $backend = $id === null ? new AaaBackend() : AaaBackend::query()->findOrFail($id);
                $v = Validator::make($data, [
                    'name'=>['required','string','max:120'],
                    'device_id'=>['nullable','integer','exists:devices,id'],
                    'mode'=>['required','in:'.implode(',', array_keys(AaaBackend::MODES))],
                    'endpoint_key'=>['required','string','max:80'],
                    'username'=>['required','string','max:191'],
                    'new_password'=>[$id === null ? 'required' : 'nullable','string','max:1024'],
                    'enabled'=>['required','boolean'],
                    'auto_refresh'=>['sometimes','boolean'],
                ]);
                if ($v->fails()) {
                    throw new AaaInventoryException('Konfigurasi backend tidak valid.');
                }
                $input = $v->validated();
                AaaEndpoint::resolve($input['mode'], $input['endpoint_key']);
                if ($id !== null && ($backend->mode !== $input['mode'] || $backend->endpoint_key !== $input['endpoint_key'])) {
                    throw new AaaInventoryException('Mode dan endpoint tidak dapat diganti; buat backend baru.');
                }
                if ($id === null && AaaBackend::query()->where('mode',$input['mode'])->where('endpoint_key',$input['endpoint_key'])->exists()) {
                    throw new AaaInventoryException('Backend untuk mode dan endpoint ini sudah tersedia.');
                }
                if ($id !== null && in_array($backend->mode,['mikrotik_local','user_manager','freeradius'],true)) {
                    $writer = \App\Models\AaaLocalWriter::query()->find($id);
                    if ($writer && strcasecmp($writer->username,$input['username'])===0) {
                        throw new AaaInventoryException('Akun inventory harus berbeda dari akun provisioning.');
                    }
                }
                foreach (['name','device_id','mode','endpoint_key','username','enabled'] as $field) {
                    $backend->{$field} = $input[$field] ?? null;
                }
                // Existing backends stay manual unless explicitly opted in.
                // Saving the toggle on is the current administrator's approval.
                if (! $backend->enabled) {
                    $backend->auto_refresh_by = null;
                } elseif (array_key_exists('auto_refresh', $input)) {
                    $backend->auto_refresh_by = $input['auto_refresh'] ? $actor->id : null;
                }
                if (isset($input['new_password']) && $input['new_password'] !== '') {
                    $backend->password = $input['new_password'];
                }
                $backend->revision = (string) Str::uuid();
                $backend->last_status = null;
                $backend->last_success_at = null;
                $backend->save();
                if ($id !== null) {
                    AaaLocalChangeService::cancelQueued($id,'Konfigurasi backend berubah.');
                    // Explicit cancellation lets an edited backend be refreshed
                    // immediately without waiting for a stale queue delivery.
                    DB::table('aaa_inventory_runs')->where('aaa_backend_id',$id)
                        ->where('status','queued')->update(['status'=>'cancelled',
                            'message'=>'Konfigurasi backend berubah.','updated_at'=>now()]);
                }
                // Retain the inventory for reference but mark it unverified.
                app(ActivityLogger::class)->log('aaa.backend_saved', $backend, [], ['mode'=>$backend->mode,'endpoint_key'=>$backend->endpoint_key,'enabled'=>$backend->enabled,'auto_refresh'=>$backend->auto_refresh_by !== null],
                    'Konfigurasi backend AAA disimpan.', $actor->id);
                return $backend;
            });
        } finally {
            $lock->release();
        }
    }

    public function request(User $actor, int $id): int
    {
        return $this->enqueue($actor, $id, false);
    }

    public function schedule(): int
    {
        if (! config('aaa.enabled', false)) {
            return 0;
        }

        $cutoff = now()->subMinutes(self::autoRefreshMinutes());
        $due = AaaBackend::query()->select(['id', 'auto_refresh_by'])
            ->where('enabled', true)->whereNotNull('auto_refresh_by')
            ->whereNotExists(function ($query) use ($cutoff): void {
                $query->selectRaw('1')->from('aaa_inventory_runs')
                    ->whereColumn('aaa_inventory_runs.aaa_backend_id', 'aaa_backends.id')
                    ->whereColumn('aaa_inventory_runs.backend_revision', 'aaa_backends.revision')
                    ->where('aaa_inventory_runs.created_at', '>', $cutoff);
            });

        $dispatched = 0;
        foreach ($due->lazyById(50) as $backend) {
            $actor = User::find($backend->auto_refresh_by);
            if (! AaaAccess::allowed($actor)) {
                continue;
            }

            try {
                $this->enqueue($actor, $backend->id, true);
                if (++$dispatched >= (int) config('aaa.refresh_max_per_cycle')) {
                    break;
                }
            } catch (AaaInventoryException $e) {
                // Busy, not due, or configuration changed: leave the existing
                // snapshot intact and let the next scheduler tick reconsider.
            }
        }

        return $dispatched;
    }

    private function enqueue(User $actor, int $id, bool $scheduled): int
    {
        abort_unless(AaaAccess::allowed($actor), 403);
        $queue = config('queue.connections.aaa');
        if (($queue['driver'] ?? null) !== 'database' || ($queue['after_commit'] ?? true)
            || ($queue['connection'] ?? config('database.default')) !== DB::connection()->getName()) {
            throw new AaaInventoryException('Queue AAA harus menggunakan database aplikasi.');
        }
        $lock = Cache::lock(self::lockKey($id), 220);
        if (! $lock->get()) {
            throw new AaaInventoryException('Backend sedang diproses.');
        }
        try {
            return DB::transaction(function () use ($actor, $id, $scheduled): int {
                $backend = AaaBackend::query()->findOrFail($id);
                if (! $backend->enabled) {
                    throw new AaaInventoryException('Backend dinonaktifkan.');
                }
                if ($scheduled && ((int) $backend->auto_refresh_by !== (int) $actor->id
                    || ! AaaAccess::allowed(User::find($actor->id)))) {
                    throw new AaaInventoryException('Persetujuan refresh otomatis tidak berlaku.');
                }
                $digest = AaaEndpoint::digest($backend->mode, $backend->endpoint_key);
                AaaLocalChangeService::expire();
                if (DB::table('aaa_local_changes')->where('aaa_backend_id',$id)->whereIn('status',AaaLocalChangeService::ACTIVE)->exists()) {
                    throw new AaaInventoryException('Masih ada perubahan MikroTik aktif.');
                }
                $runs = DB::table('aaa_inventory_runs')->where('aaa_backend_id',$id);
                (clone $runs)->where('status','queued')->where('created_at','<',now()->subHour())
                    ->update(['status'=>'failed','message'=>'Antrean kedaluwarsa.','updated_at'=>now()]);
                (clone $runs)->where('status','running')->where('updated_at','<',now()->subMinutes(5))
                    ->update(['status'=>'failed','message'=>'Worker berhenti; snapshot sebelumnya dipertahankan.','updated_at'=>now()]);
                if ((clone $runs)->whereIn('status',['queued','running'])->exists()) {
                    throw new AaaInventoryException('Refresh inventaris masih aktif.');
                }
                if ($scheduled && (clone $runs)->where('backend_revision', $backend->revision)
                    ->where('created_at', '>', now()->subMinutes(self::autoRefreshMinutes()))->exists()) {
                    throw new AaaInventoryException('Refresh otomatis belum jatuh tempo.');
                }
                $run = DB::table('aaa_inventory_runs')->insertGetId([
                    'aaa_backend_id'=>$id,'requested_by'=>$actor->id,'backend_revision'=>$backend->revision,
                    'endpoint_digest'=>$digest,'status'=>'queued','source'=>$scheduled ? 'scheduled' : 'manual','created_at'=>now(),'updated_at'=>now(),
                ]);
                $backend->forceFill(['last_status'=>'queued'])->save();
                Bus::dispatch(new RefreshAaaInventory($run));
                app(ActivityLogger::class)->log('aaa.inventory_requested', $backend, [], ['run_id'=>$run,'source'=>$scheduled ? 'scheduled' : 'manual'],
                    'Pembacaan inventaris AAA diantrikan.', $actor->id);
                return $run;
            });
        } finally {
            $lock->release();
        }
    }

    public function execute(int $runId, AaaInventoryReader $reader): bool
    {
        $run = AaaInventoryRun::query()->find($runId);
        if (! $run || $run->status !== 'queued') {
            return true;
        }
        $lock = Cache::lock(self::lockKey($run->aaa_backend_id), 220);
        if (! $lock->get()) {
            // Release a still-queued delivery for bounded retry. Never
            // mark a concurrent running delivery failed.
            return false;
        }
        try {
            $run->refresh();
            if ($run->status !== 'queued') {
                return true;
            }
            $backend = AaaBackend::query()->find($run->aaa_backend_id);
            $actor = $run->requested_by ? User::find($run->requested_by) : null;
            if (! AaaAccess::allowed($actor) || ! $backend?->enabled || $backend->revision !== $run->backend_revision
                || ($run->source === 'scheduled' && (int) $backend->auto_refresh_by !== (int) $run->requested_by)
                || $run->created_at->lt(now()->subHour())) {
                $this->finish($run, 'cancelled', 'Hak akses, konfigurasi atau masa berlaku antrean berubah.');
                return true;
            }
            if (AaaEndpoint::digest($backend->mode,$backend->endpoint_key) !== $run->endpoint_digest) {
                $this->finish($run, 'cancelled', 'Endpoint berubah; jalankan refresh baru.');
                return true;
            }
            if (DB::table('aaa_inventory_runs')->where('id',$runId)->where('status','queued')
                ->update(['status'=>'running','updated_at'=>now()]) !== 1) {
                return true;
            }
            $backend->forceFill(['last_status'=>'running'])->save();
            $rows = $reader->read($backend);
            $actor = $run->requested_by ? User::find($run->requested_by) : null;
            if (! AaaAccess::allowed($actor) || AaaEndpoint::digest($backend->mode,$backend->endpoint_key) !== $run->endpoint_digest) {
                $this->finish($run, 'cancelled', 'Hak akses atau endpoint berubah; snapshot lama dipertahankan.');
                return true;
            }
            DB::transaction(function () use ($run,$backend,$rows): void {
                // Refuse to publish a result if a stale/failed run or changed
                // profile was recorded before commit.
                $current = AaaBackend::query()->lockForUpdate()->find($backend->id);
                $currentRun = AaaInventoryRun::query()->lockForUpdate()->find($run->id);
                if (! $current?->enabled || $current->revision !== $run->backend_revision || $currentRun?->status !== 'running'
                    || ($run->source === 'scheduled' && (int) $current->auto_refresh_by !== (int) $run->requested_by)) {
                    throw new AaaInventoryException('Konfigurasi atau status refresh berubah; snapshot lama dipertahankan.');
                }
                // Entire snapshot succeeds or the previous snapshot remains.
                DB::table('aaa_inventory_entries')->where('aaa_backend_id',$backend->id)->delete();
                foreach (array_chunk($rows, 200) as $chunk) {
                    DB::table('aaa_inventory_entries')->insert(array_map(fn ($row)=>[
                        'category'=>$row['category'],'external_key'=>$row['external_key'],'name'=>$row['name'],
                        'profile'=>$row['profile'],'disabled'=>$row['disabled'],'rate_limit'=>$row['rate_limit'] ?? null,
                        'um_details'=>isset($row['um_details']) ? json_encode($row['um_details'], JSON_THROW_ON_ERROR) : null,
                        'accounting_updated_at'=>$row['accounting_updated_at'] ?? null,
                        'aaa_backend_id'=>$backend->id,'created_at'=>now(),'updated_at'=>now(),
                    ], $chunk));
                }
                $run->forceFill(['status'=>'success','records'=>count($rows),'message'=>'Inventaris read-only diperbarui.'])->save();
                $backend->forceFill(['last_status'=>'success','last_success_at'=>now()])->save();
            });
        } catch (AaaInventoryException $e) {
            $this->finish($run, 'failed', $e->getMessage());
        } catch (\Throwable $e) {
            $this->finish($run, 'failed', 'Refresh gagal. Snapshot sebelumnya dipertahankan.');
        } finally {
            $lock->release();
        }
        return true;
    }

    private function finish(AaaInventoryRun $run, string $status, string $message): void
    {
        $changed = DB::table('aaa_inventory_runs')->where('id',$run->id)->whereIn('status',['queued','running'])
            ->update(['status'=>$status,'message'=>$message,'updated_at'=>now()]);
        if ($changed) {
            DB::table('aaa_backends')->where('id',$run->aaa_backend_id)->where('revision',$run->backend_revision)
                ->update(['last_status'=>$status,'updated_at'=>now()]);
        }
    }

    public function failed(int $runId): void
    {
        $run = AaaInventoryRun::query()->find($runId);
        if ($run) {
            $this->finish($run, 'failed', 'Worker gagal atau timeout; snapshot sebelumnya dipertahankan.');
        }
    }
}
