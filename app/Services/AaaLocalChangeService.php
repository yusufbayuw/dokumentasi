<?php

namespace App\Services;

use App\Jobs\ApplyAaaLocalChange;
use App\Models\AaaBackend;
use App\Models\AaaInventoryEntry;
use App\Models\AaaLocalChange;
use App\Models\AaaLocalWriter;
use App\Models\User;
use App\Support\AaaAccess;
use App\Support\AaaFreeRadiusPolicy;
use App\Support\AaaInventoryException;
use App\Support\AaaLocalPolicy;
use App\Support\AaaUserManagerPolicy;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;

final class AaaLocalChangeService
{
    public const ACTIVE = ['queued','preflight','sending'];

    public function configureWriter(User $actor, int $backendId, #[\SensitiveParameter] array $data): void
    {
        abort_unless(AaaAccess::allowed($actor),403);
        $lock = Cache::lock(AaaInventoryService::lockKey($backendId),220);
        if (! $lock->get()) {
            throw new AaaInventoryException('Backend sedang diproses.');
        }
        try {
            DB::transaction(function () use ($actor,$backendId,$data): void {
                $backend = AaaBackend::findOrFail($backendId);
                self::policy($backend)::rules($backend);
                $writer = AaaLocalWriter::query()->find($backendId);
                $v = Validator::make($data,[
                    'username'=>['required','string','max:191'],
                    'new_password'=>[$writer===null?'required':'nullable','string','max:1024'],
                    'enabled'=>['required','boolean'],
                ]);
                if ($v->fails()) {
                    throw new AaaInventoryException('Konfigurasi akun layanan write tidak valid.');
                }
                $input = $v->validated();
                if (strcasecmp($input['username'],$backend->username)===0 || strcasecmp($input['username'],'admin')===0 || ($backend->mode === 'freeradius' && strcasecmp($input['username'],'root')===0)) {
                    throw new AaaInventoryException('Gunakan akun layanan write terpisah; jangan gunakan akun inventory atau admin.');
                }
                $writer ??= new AaaLocalWriter();
                $writer->aaa_backend_id = $backendId;
                $writer->username = $input['username'];
                if (isset($input['new_password']) && $input['new_password'] !== '') {
                    $writer->password = $input['new_password'];
                }
                $writer->enabled = (bool)$input['enabled'];
                $writer->revision = (string)Str::uuid();
                $writer->save();
                self::cancelQueued($backendId,'Konfigurasi akun layanan write berubah.');
                app(ActivityLogger::class)->log('aaa.local_writer_saved',$backend,[],[
                    'enabled'=>$writer->enabled,
                ],'Konfigurasi layanan provisioning diperbarui.',$actor->id);
            });
        } finally {
            $lock->release();
        }
    }

    public static function cancelQueued(int $id,string $message): void
    {
        DB::table('aaa_local_changes')->where('aaa_backend_id',$id)->where('status','queued')->update([
            'status'=>'cancelled','secret'=>null,'message'=>$message,'updated_at'=>now(),
        ]);
    }

    public static function fresh(AaaBackend $backend): bool
    {
        return $backend->enabled && $backend->last_status==='success'
            && $backend->last_success_at?->gte(now()->subMinutes((int) config('aaa.snapshot_max_age_minutes')));
    }

    private function writer(AaaBackend $backend): AaaLocalWriter
    {
        $writer = AaaLocalWriter::query()->find($backend->id);
        if (! $writer?->enabled || strcasecmp($writer->username,$backend->username)===0
            || strcasecmp($writer->username,'admin')===0) {
            throw new AaaInventoryException('Akun layanan write terpisah belum aktif.');
        }
        return $writer;
    }

    public function request(User $actor,int $backendId,string $category,string $operation,?int $entryId,
        #[\SensitiveParameter] array $data): int
    {
        return $this->queueChanges($actor, $backendId, [[
            'category'=>$category,'operation'=>$operation,'entry_id'=>$entryId,'data'=>$data,
        ]])[0];
    }

    /** Create-only XLSX import. Every row is prepared using the same write policy. */
    public function importCreates(User $actor, int $backendId, string $category, #[\SensitiveParameter] array $rows): array
    {
        if ($rows === [] || count($rows) > \App\Support\AaaWorkbook::maxRows()) {
            throw new AaaInventoryException('Impor memerlukan 1–'.\App\Support\AaaWorkbook::maxRows().' baris.');
        }
        [$targetCategory, $operation] = match ($category) {
            'um_assignment' => ['um_user', 'assign_profile'],
            'um_profile_limitation' => ['um_profile', 'attach_limitation'],
            default => [$category, 'create'],
        };
        return $this->queueChanges($actor, $backendId, array_map(
            fn (array $row) => ['category'=>$targetCategory,'operation'=>$operation,'entry_id'=>null,'data'=>$row],
            $rows,
        ), true);
    }

    private function queueChanges(User $actor, int $backendId, #[\SensitiveParameter] array $rows, bool $import = false): array
    {
        abort_unless(AaaAccess::allowed($actor),403);
        $queue = config('queue.connections.aaa');
        if (($queue['driver'] ?? null)!=='database' || ($queue['after_commit'] ?? true)
            || ($queue['connection'] ?? config('database.default'))!==DB::connection()->getName()) {
            throw new AaaInventoryException('Queue AAA harus menggunakan database aplikasi.');
        }
        $lock = Cache::lock(AaaInventoryService::lockKey($backendId),220);
        if (! $lock->get()) {
            throw new AaaInventoryException('Backend sedang diproses.');
        }
        try {
            self::expire();
            return DB::transaction(function () use ($actor,$backendId,$rows,$import): array {
                $backend = AaaBackend::findOrFail($backendId);
                if ($backend->mode === 'freeradius') {
                    throw new AaaInventoryException('Gunakan pengelolaan FreeRADIUS.');
                }
                if (! self::fresh($backend)) {
                    throw new AaaInventoryException('Jalankan Test & Refresh terlebih dahulu; snapshot harus terbaru dan berhasil.');
                }
                $writer = $this->writer($backend);
                $digest = self::policy($backend)::digest($backend);
                if (DB::table('aaa_local_changes')->where('aaa_backend_id',$backendId)->whereIn('status',self::ACTIVE)->exists()
                    || DB::table('aaa_inventory_runs')->where('aaa_backend_id',$backendId)->whereIn('status',['queued','running'])->exists()) {
                    throw new AaaInventoryException('Masih ada operasi AAA aktif pada backend.');
                }
                $ids = [];
                $names = [];
                $batch = $import ? (string) Str::uuid() : null;
                foreach ($rows as $row) {
                    ['category'=>$category,'operation'=>$operation,'entry_id'=>$entryId,'data'=>$data] = $row;
                    if ($import && $operation !== 'create') {
                        if ($backend->mode !== 'user_manager' || ! is_string($data['name'] ?? null)) {
                            throw new AaaInventoryException('Target penugasan tidak valid.');
                        }
                        $entry = AaaInventoryEntry::query()->where('aaa_backend_id', $backendId)
                            ->where('category', $category)->where('name', $data['name'])->first();
                        if (! $entry || $entry->name !== $data['name']) {
                            throw new AaaInventoryException('Target penugasan tidak ditemukan; refresh terlebih dahulu.');
                        }
                        $entryId = (int) $entry->id;
                    }
                    if ($backend->mode==='user_manager') {
                        [$name,$payload,$secret] = AaaUserManagerPolicy::prepare($backend,$writer,$category,$operation,$entryId,$data);
                    } else {
                        $isUser = in_array($category,AaaLocalPolicy::USER_CATEGORIES,true);
                        $entry = null;
                        if ($operation === 'create') {
                            if ($entryId !== null || ! is_string($data['name'] ?? null)) {
                                throw new AaaInventoryException('Nama akun atau profile harus diisi.');
                            }
                            $name = $data['name'];
                        } else {
                            $entry = $entryId === null ? null : AaaInventoryEntry::query()->where('aaa_backend_id',$backendId)
                                ->where('category',$category)->find($entryId);
                            if (! $entry) {
                                throw new AaaInventoryException('Target snapshot tidak ditemukan pada backend ini.');
                            }
                            $name = $entry->name;
                        }
                        AaaLocalPolicy::assertTarget($backend,$writer,$category,$operation,$name);
                        $payload = ['name'=>$name];
                        if ($entry !== null) {
                            $payload['expected_key'] = $entry->external_key;
                            if ($isUser) {
                                AaaLocalPolicy::assertAssignment($backend,$category,$entry->profile);
                                if ($entry->disabled === null) {
                                    throw new AaaInventoryException('Status akun tidak diketahui.');
                                }
                                $payload['expected_profile'] = $entry->profile;
                                $payload['expected_disabled'] = $entry->disabled;
                                if (($operation==='suspend' && $entry->disabled) || ($operation==='resume' && ! $entry->disabled)
                                    || ($operation==='delete' && ! $entry->disabled)) {
                                    throw new AaaInventoryException('Status akun tidak sesuai operasi yang diminta.');
                                }
                            } else {
                                $payload['expected_rate'] = $entry->rate_limit ?? '';
                                if ($payload['expected_rate']!=='' && AaaLocalPolicy::rateBits($payload['expected_rate'])===null) {
                                    throw new AaaInventoryException('Rate limit kompleks harus dikelola langsung di RouterOS.');
                                }
                            }
                        }
                        if (in_array($operation,['create','edit'],true)) {
                            if ($isUser) {
                                $profile = $data['profile'] ?? null;
                                AaaLocalPolicy::assertAssignment($backend,$category,$profile);
                                $payload['profile'] = $profile;
                                if ($category==='ppp_secret' && $operation==='create') {
                                    $kind = $data['service'] ?? null;
                                    if (! in_array($kind,['pppoe','l2tp','sstp','ovpn'],true)) {
                                        throw new AaaInventoryException('Jenis layanan PPP belum diizinkan.');
                                    }
                                    $payload['service'] = $kind;
                                }
                            } else {
                                $upload = $data['upload_kbps'] ?? '';
                                $download = $data['download_kbps'] ?? '';
                                if ((! is_string($upload) && ! is_int($upload)) || (! is_string($download) && ! is_int($download))) {
                                    throw new AaaInventoryException('Rate limit tidak valid.');
                                }
                                $payload['rate'] = AaaLocalPolicy::rate((string)$upload,(string)$download);
                            }
                        }
                        $secret = null;
                        if ($isUser && in_array($operation,['create','reset_password'],true)) {
                            $secret = $data['new_password'] ?? null;
                            if (! is_string($secret) || strlen($secret)<12 || strlen($secret)>128 || preg_match('/[\x00-\x1f\x7f]/',$secret)) {
                                throw new AaaInventoryException('Password akun harus 12–128 byte tanpa karakter kontrol.');
                            }
                        }
                    }
                    if ($batch !== null) {
                        $link = match ($operation) {
                            'assign_profile' => $payload['profile'],
                            'attach_limitation' => $payload['limitation'],
                            default => '',
                        };
                        $key = $category.':'.strtolower($name).':'.strtolower($link);
                        if (isset($names[$key]) || ($operation === 'create' && AaaInventoryEntry::query()->where('aaa_backend_id',$backendId)
                            ->where('category',$category)->whereRaw('LOWER(name) = ?', [strtolower($name)])->exists())) {
                            throw new AaaInventoryException('Nama duplikat atau sudah tercatat; impor tidak menimpa data.');
                        }
                        $names[$key] = true;
                        $payload['_batch'] = $batch;
                        $payload['_previous'] = $ids === [] ? null : end($ids);
                    }
                    $change = new AaaLocalChange();
                    $change->forceFill([
                        'aaa_backend_id'=>$backendId,'requested_by'=>$actor->id,'backend_revision'=>$backend->revision,
                        'writer_revision'=>$writer->revision,'policy_digest'=>$digest,'category'=>$category,'operation'=>$operation,
                        'target_name'=>$name,'payload'=>$payload,'secret'=>$secret,'status'=>'queued','expires_at'=>now()->addMinutes((int) config('aaa.provisioning_expiry_minutes')),
                    ])->save();
                    $ids[] = (int) $change->id;
                    app(ActivityLogger::class)->log('aaa.local_change_requested',$backend,[],[
                        'change_id'=>$change->id,'category'=>$category,'operation'=>$operation,'target'=>$name,
                    ],'Perubahan provisioning MikroTik diminta.',$actor->id);
                }
                // A single next-row job is dispatched only after its predecessor succeeds.
                Bus::dispatch(new ApplyAaaLocalChange($ids[0]));
                return $ids;
            });
        } finally {
            $lock->release();
        }
    }

    public static function policy(AaaBackend $backend): string
    {
        return match ($backend->mode) {
            'user_manager' => AaaUserManagerPolicy::class,
            'freeradius' => AaaFreeRadiusPolicy::class,
            default => AaaLocalPolicy::class,
        };
    }

    private function freshForChange(AaaBackend $backend, AaaLocalChange $change): bool
    {
        if (self::fresh($backend)) {
            return ! isset($change->payload['_previous']);
        }
        // Only a proven, immediately preceding operation from this same batch can
        // continue after its own snapshot invalidation. Every row rechecks the router.
        if (! $backend->enabled || $backend->last_status !== 'needs_refresh'
            || ! $backend->last_success_at?->gte(now()->subMinutes((int) config('aaa.snapshot_max_age_minutes')))
            || ! in_array($change->operation, ['create','assign_profile','attach_limitation'], true)
            || ! isset($change->payload['_batch'], $change->payload['_previous'])) {
            return false;
        }
        $previous = AaaLocalChange::find($change->payload['_previous']);

        return $previous && $previous->id < $change->id
            && $previous->aaa_backend_id === $change->aaa_backend_id
            && $previous->backend_revision === $change->backend_revision
            && $previous->writer_revision === $change->writer_revision
            && $previous->policy_digest === $change->policy_digest
            && ($previous->payload['_batch'] ?? null) === $change->payload['_batch']
            && in_array($previous->status, ['verified','acknowledged'], true);
    }

    private function remainingBatch(AaaLocalChange $change)
    {
        return DB::table('aaa_local_changes')->where('aaa_backend_id', $change->aaa_backend_id)
            ->where('payload->_batch', $change->payload['_batch'])->where('status', 'queued');
    }

    private function revalidate(AaaLocalChange $change): array
    {
        $actor = $change->requested_by ? User::find($change->requested_by) : null;
        $backend = AaaBackend::find($change->aaa_backend_id);
        if (! AaaAccess::allowed($actor) || ! $backend || ! $this->freshForChange($backend, $change)
            || $backend->revision!==$change->backend_revision || $change->expires_at->lte(now())) {
            throw new AaaInventoryException('Hak akses, snapshot, konfigurasi atau masa berlaku berubah.');
        }
        $writer = $this->writer($backend);
        if ($writer->revision!==$change->writer_revision || self::policy($backend)::digest($backend)!==$change->policy_digest) {
            throw new AaaInventoryException('Konfigurasi writer, endpoint atau policy berubah.');
        }
        self::policy($backend)::assertTarget($backend,$writer,$change->category,$change->operation,$change->target_name);
        return [$backend,$writer];
    }

    public function execute(int $id,AaaRouterLocalWriter $adapter): bool
    {
        $change = AaaLocalChange::find($id);
        if (! $change || $change->status!=='queued') {
            return true;
        }
        $lock = Cache::lock(AaaInventoryService::lockKey($change->aaa_backend_id),220);
        if (! $lock->get()) {
            return false;
        }
        try {
            $change->refresh();
            if ($change->status!=='queued') {
                return true;
            }
            [$backend,$writer] = $this->revalidate($change);
            $secret = $change->secret;
            // After claim the plaintext is only in process memory. A replay or
            // a worker crash must never send the mutation again.
            if (DB::table('aaa_local_changes')->where('id',$id)->where('status','queued')
                ->update(['status'=>'preflight','secret'=>null,'updated_at'=>now()])!==1) {
                return true;
            }
            $adapter = $backend->mode==='user_manager' ? app(AaaRouterUserManagerWriter::class) : $adapter;
            $result = $adapter->apply($backend,$writer,$change->category,$change->operation,$change->payload,$secret,
                function () use ($change,$id): void {
                    $this->revalidate($change);
                    DB::transaction(function () use ($change,$id): void {
                        if (DB::table('aaa_local_changes')->where('id',$id)->where('status','preflight')
                            ->update(['status'=>'sending','updated_at'=>now()])!==1) {
                            throw new AaaInventoryException('Operasi tidak lagi dapat dikirim.');
                        }
                        DB::table('aaa_backends')->where('id',$change->aaa_backend_id)->where('revision',$change->backend_revision)
                            ->update(['last_status'=>'needs_refresh','updated_at'=>now()]);
                    });
                });
            if (! in_array($result,['verified','acknowledged'],true)) {
                throw new AaaInventoryException('Hasil perubahan tidak dikenal.');
            }
            $message = $result==='verified'
                ? 'Perubahan metadata terverifikasi. Jalankan Test & Refresh.'
                : 'Router mengonfirmasi password; metadata terverifikasi, login belum diuji. Jalankan Test & Refresh.';
            DB::transaction(function () use ($change, $id, $result, $message): void {
                DB::table('aaa_local_changes')->where('id',$id)->where('status','sending')->update([
                    'status'=>$result,'secret'=>null,'message'=>$message,'updated_at'=>now(),
                ]);
                if (isset($change->payload['_batch'])) {
                    $next = $this->remainingBatch($change)->where('payload->_previous', $id)->value('id');
                    if ($next !== null) {
                        Bus::dispatch(new ApplyAaaLocalChange((int) $next));
                    }
                }
            });
        } catch (AaaInventoryException $e) {
            $this->finishFailure($id,$e->getMessage());
        } catch (Throwable $e) {
            // Never report request/response contents, SQL exception or trace.
            $this->finishFailure($id,'Operasi tidak dapat diselesaikan.');
        } finally {
            unset($secret);
            $lock->release();
        }
        if (isset($change->payload['_batch']) && in_array($change->fresh()?->status, ['verified','acknowledged'], true)
            && ! $this->remainingBatch($change)->exists()) {
            try {
                $actor = User::find($change->requested_by);
                if (AaaAccess::allowed($actor)) {
                    app(AaaInventoryService::class)->request($actor, $change->aaa_backend_id);
                }
            } catch (Throwable) {
                // Committed rows must not be replayed if refresh cannot be queued.
            }
        }
        return true;
    }

    private function finishFailure(int $id,string $safe): void
    {
        $row = DB::table('aaa_local_changes')->where('id',$id)->first(['status']);
        if (! $row || ! in_array($row->status,self::ACTIVE,true)) {
            return;
        }
        $sending = $row->status==='sending';
        DB::table('aaa_local_changes')->where('id',$id)->where('status',$row->status)->update([
            'status'=>$sending?'uncertain':'failed','secret'=>null,
            'message'=>$sending?'Perintah mungkin telah diterima; jangan ulangi otomatis. Periksa router dan refresh.':$safe,
            'updated_at'=>now(),
        ]);
        $change = AaaLocalChange::find($id);
        if ($change && isset($change->payload['_batch'])) {
            $this->remainingBatch($change)->update([
                'status'=>'cancelled','secret'=>null,'message'=>'Impor dihentikan; periksa hasil baris sebelumnya.','updated_at'=>now(),
            ]);
        }
    }

    public function failed(int $id): void
    {
        $row = DB::table('aaa_local_changes')->where('id',$id)->first(['aaa_backend_id']);
        if (! $row) {
            return;
        }
        $lock = Cache::lock(AaaInventoryService::lockKey((int)$row->aaa_backend_id),220);
        if (! $lock->get()) {
            // The active worker or the expiry sweep owns reconciliation.
            return;
        }
        try {
            $this->finishFailure($id,'Worker berhenti atau antrean gagal; tidak ada pengiriman yang dikonfirmasi.');
        } finally {
            $lock->release();
        }
    }

    public static function expire(): void
    {
        DB::table('aaa_local_changes')->where('status','queued')->where('expires_at','<=',now())->update([
            'status'=>'cancelled','secret'=>null,'message'=>'Antrean kedaluwarsa.','updated_at'=>now(),
        ]);
        DB::table('aaa_local_changes')->where('status','preflight')->where('updated_at','<',now()->subMinutes(5))->update([
            'status'=>'failed','secret'=>null,'message'=>'Worker berhenti sebelum pengiriman.','updated_at'=>now(),
        ]);
        DB::table('aaa_local_changes')->where('status','sending')->where('updated_at','<',now()->subMinutes(5))->update([
            'status'=>'uncertain','secret'=>null,'message'=>'Worker berhenti setelah send-intent; periksa router.','updated_at'=>now(),
        ]);
    }
}
