<?php

namespace App\Services;

use App\Models\AaaBackend;
use App\Models\AaaInventoryEntry;
use App\Models\User;
use App\Support\AaaAccess;
use App\Support\AaaEndpoint;
use App\Support\AaaFreeRadiusPolicy;
use App\Support\AaaInventoryException;
use App\Support\AaaSqlConnection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Throwable;

class AaaFreeRadiusManager
{
    private function backend(User $actor, int $id): AaaBackend
    {
        abort_unless(AaaAccess::allowed($actor), 403);
        $backend = AaaBackend::query()->with('localWriter')->find($id);
        if (! $backend || ! AaaFreeRadiusPolicy::ready($backend, $actor)) {
            throw new AaaInventoryException('Write FreeRADIUS belum aktif atau snapshot perlu Test & Refresh.');
        }

        return $backend;
    }

    protected function connect(AaaBackend $backend): AaaFreeRadiusSql
    {
        return new AaaFreeRadiusSql(AaaSqlConnection::open(
            AaaEndpoint::resolve($backend->mode, $backend->endpoint_key),
            $backend->localWriter->username, $backend->localWriter->password,
        ));
    }

    private function assertName(AaaBackend $backend, string $name): void
    {
        if (! preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.@-]{0,63}\z/', $name)
            || in_array(strtolower($name), ['admin', 'root', 'default', strtolower($backend->username), strtolower($backend->localWriter->username)], true)) {
            throw new AaaInventoryException('Nama akun atau grup tidak valid atau dilindungi.');
        }
    }

    private function record(AaaBackend $backend, string $category, int $entryId): AaaInventoryEntry
    {
        $record = AaaInventoryEntry::query()->where('aaa_backend_id', $backend->id)
            ->where('category', $category)->find($entryId);
        if (! $record) {
            throw new AaaInventoryException('Target tidak ditemukan dalam snapshot backend.');
        }
        $this->assertName($backend, $record->name);

        return $record;
    }

    public function details(User $actor, int $backendId, string $category, int $entryId): array
    {
        $backend = $this->backend($actor, $backendId);
        if (! in_array($category, ['radius_user', 'radius_group'], true)) {
            throw new AaaInventoryException('Jenis target tidak didukung.');
        }
        $name = $this->record($backend, $category, $entryId)->name;
        try {
            $sql = $this->connect($backend);

            return $category === 'radius_user' ? $sql->user($name) : $sql->group($name);
        } catch (AaaInventoryException $e) {
            throw $e;
        } catch (Throwable) {
            throw new AaaInventoryException('Detail FreeRADIUS tidak dapat dibaca.');
        }
    }

    private function prepare(AaaBackend $backend, string $category, string $operation, ?int $entryId,
        #[\SensitiveParameter] array $data): array
    {
        if (($operation === 'create') !== ($entryId === null)) {
            throw new AaaInventoryException('Target perubahan tidak valid.');
        }
        $name = $entryId === null ? ($data['name'] ?? null) : $this->record($backend, $category, $entryId)->name;
        if (! is_string($name)) {
            throw new AaaInventoryException('Nama wajib diisi.');
        }
        $this->assertName($backend, $name);
        $rules = [];
        if ($category === 'radius_user') {
            if (in_array($operation, ['create', 'reset_password'], true)) {
                $rules['new_password'] = ['required', 'string', 'min:12', 'max:128', 'regex:/\A[ -~]+\z/'];
            }
            if (in_array($operation, ['create', 'edit'], true)) {
                $rules['group'] = ['nullable', 'string', 'max:64'];
            }
            if (in_array($operation, ['create', 'edit'], true)) {
                $rules['enabled'] = ['required', 'boolean'];
            }
        } elseif ($category === 'radius_membership') {
            if (! AaaInventoryEntry::query()->where('aaa_backend_id', $backend->id)
                ->where('category', 'radius_user')->where('name', $name)->exists()) {
                throw new AaaInventoryException('User belum tersedia pada snapshot backend.');
            }
            $rules['group'] = ['required', 'string', 'max:64'];
        } elseif (in_array($operation, ['create', 'edit'], true)) {
            $rules = ['upload' => ['required', 'integer', 'min:1', 'max:100000'],
                'download' => ['required', 'integer', 'min:1', 'max:100000'],
                'session_timeout' => ['nullable', 'integer', 'min:60', 'max:31536000']];
        }
        $validator = Validator::make($data, $rules);
        if ($validator->fails()) {
            throw new AaaInventoryException('Isian FreeRADIUS tidak valid.');
        }
        $input = $validator->validated();
        if (isset($input['group']) && $input['group'] !== '') {
            $this->assertName($backend, $input['group']);
            if (! AaaInventoryEntry::query()->where('aaa_backend_id', $backend->id)
                ->where('category', 'radius_group')->where('name', $input['group'])->exists()) {
                throw new AaaInventoryException('Grup tidak ada pada snapshot backend.');
            }
        } elseif (array_key_exists('group', $input)) {
            $input['group'] = null;
        }
        if (array_key_exists('session_timeout', $input) && $input['session_timeout'] === '') {
            $input['session_timeout'] = null;
        }
        return [$name, $input];
    }

    /** Mutate only the selected endpoint. Return whether inventory refresh was queued. */
    public function change(User $actor, int $backendId, string $category, string $operation, ?int $entryId,
        #[\SensitiveParameter] array $data): bool
    {
        abort_unless(AaaAccess::allowed($actor), 403);
        if (! in_array($category, ['radius_user', 'radius_group'], true)
            || ! in_array($operation, $category === 'radius_user'
                ? ['create', 'edit', 'suspend', 'resume', 'reset_password', 'delete']
                : ['create', 'edit', 'delete'], true)) {
            throw new AaaInventoryException('Operasi FreeRADIUS tidak didukung.');
        }

        return $this->write($actor, $backendId, $category, $operation, $entryId, [$data]);
    }

    public function importCreates(User $actor, int $backendId, string $category, #[\SensitiveParameter] array $rows): bool
    {
        abort_unless(AaaAccess::allowed($actor), 403);
        if (! in_array($category, ['radius_user', 'radius_group', 'radius_membership'], true) || $rows === [] || count($rows) > \App\Support\AaaWorkbook::maxRows()) {
            throw new AaaInventoryException('Impor FreeRADIUS memerlukan 1–'.\App\Support\AaaWorkbook::maxRows().' baris dengan jenis yang didukung.');
        }
        if ($category === 'radius_user') {
            $rows = array_map(fn (array $row) => array_replace($row, ['enabled'=>false]), $rows);
        }
        return $this->write($actor, $backendId, $category, 'create', null, $rows);
    }

    private function write(User $actor, int $backendId, string $category, string $operation, ?int $entryId,
        #[\SensitiveParameter] array $rows): bool
    {
        $lock = Cache::lock(AaaInventoryService::lockKey($backendId), 220);
        if (! $lock->get()) {
            throw new AaaInventoryException('Backend sedang diproses.');
        }
        try {
            $backend = $this->backend($actor, $backendId);
            if (DB::table('aaa_inventory_runs')->where('aaa_backend_id', $backendId)
                ->whereIn('status', ['queued', 'running'])->exists()) {
                throw new AaaInventoryException('Tunggu refresh inventaris selesai.');
            }
            $prepared = [];
            foreach ($rows as $row) {
                [$name, $input] = $this->prepare($backend, $category, $operation, $entryId, $row);
                $prepared[] = ['name'=>$name, 'input'=>$input];
            }
            $audit = AaaFreeRadiusPolicy::rules($backend)['manager_audit'];
            $event = 'aaa.freeradius.'.$category.'.'.$operation;
            $metadata = ['targets' => array_column($prepared, 'name'), 'operation' => $operation];
            if (count($prepared) === 1) {
                $metadata['target'] = $prepared[0]['name'];
            }
            // Audit intent locally before the external transaction; no credentials in history.
            app(ActivityLogger::class)->log($event.'.requested', $backend, [], $metadata, 'Perubahan FreeRADIUS diminta.', $actor->id);
            // Snapshot is no longer authoritative once a mutation is attempted.
            // Require a new refresh even if a network failure leaves commit outcome unknown.
            $previousStatus = $backend->last_status;
            $previousSuccess = $backend->last_success_at;
            $backend->last_status = null;
            $backend->last_success_at = null;
            $backend->save();
            try {
                $sql = $this->connect($backend);
                $sql->transaction(function () use ($sql, $category, $operation, $prepared, $audit, $actor): void {
                    foreach ($prepared as $row) {
                        $name = $row['name'];
                        $input = $row['input'];
                        if ($category === 'radius_user') {
                            $sql->changeUser($operation, $name, $input);
                        } elseif ($category === 'radius_membership') {
                            $sql->assignNewMembership($name, $input['group']);
                        } else {
                            $sql->changeGroup($operation, $name, $input);
                        }
                        if ($audit) {
                            $sql->audit('dokumentasi:'.$actor->id, $category.'.'.$operation, $name);
                        }
                    }
                }, $audit);
            } catch (AaaInventoryException $e) {
                // A domain rejection is raised before writing or after a successful
                // rollback. Preserve the previous snapshot so the operator can correct the input.
                $backend->last_status = $previousStatus;
                $backend->last_success_at = $previousSuccess;
                $backend->save();
                app(ActivityLogger::class)->log($event.'.rejected', $backend, [], $metadata, 'Perubahan FreeRADIUS ditolak.', $actor->id);
                throw $e;
            } catch (Throwable) {
                // No exception details are logged: SQL bindings can contain passwords.
                throw new AaaInventoryException('Perubahan tidak terkonfirmasi. Jalankan Test & Refresh dan periksa hasil sebelum mengulang.');
            }
            try {
                app(ActivityLogger::class)->log($event.'.committed', $backend, [], $metadata, 'Perubahan FreeRADIUS tersimpan.', $actor->id);
            } catch (Throwable) {
                // The external commit already succeeded; never encourage retry.
                return false;
            }
        } finally {
            $lock->release();
        }
        try {
            app(AaaInventoryService::class)->request($actor, $backendId);

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
