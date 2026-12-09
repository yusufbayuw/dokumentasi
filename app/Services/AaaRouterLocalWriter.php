<?php

namespace App\Services;

use App\Models\AaaBackend;
use App\Models\AaaLocalWriter;
use App\Support\AaaEndpoint;
use App\Support\AaaInventoryException;
use App\Support\AaaLocalPolicy;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * One explicit allowlisted change. Only metadata is read back. Once send is
 * entered any lost/negative response or failed verification is uncertain.
 * Never retry a mutation or expose a response body containing credentials.
 */
class AaaRouterLocalWriter
{
    protected function client(AaaBackend $backend, AaaLocalWriter $writer): PendingRequest
    {
        $endpoint = AaaEndpoint::resolve($backend->mode,$backend->endpoint_key);
        return Http::baseUrl($endpoint['url'])->withBasicAuth($writer->username,$writer->password)
            ->acceptJson()->asJson()->connectTimeout(3)->timeout(8)
            ->withOptions(['verify'=>$endpoint['ca'] ?? true,'allow_redirects'=>false,'stream'=>true,'read_timeout'=>3]);
    }

    private function read(PendingRequest $client, string $category, string $name): ?array
    {
        $spec = AaaLocalPolicy::SPECS[$category];
        $fields = ['.id','name','dynamic','default'];
        if ($spec['profile']) {
            $fields[] = $spec['profile'];
            $fields[] = 'disabled';
            if ($category === 'ppp_secret') {
                $fields[] = 'service';
            }
        } elseif ($category === 'system_group') {
            $fields[] = 'policy';
        } else {
            $fields[] = 'rate-limit';
        }
        $response = $client->get($spec['path'], ['.proplist'=>implode(',',$fields)]);
        $stream = $response->toPsrResponse()->getBody();
        try {
            if (! $response->successful()) {
                throw new AaaInventoryException('Pembacaan target router ditolak.');
            }
            $body = '';
            $deadline = microtime(true)+8;
            while (! $stream->eof()) {
                $chunk = $stream->read(8192);
                $body .= $chunk;
                if (strlen($body)>AaaInventoryReader::maxBytes() || microtime(true)>$deadline || ($chunk==='' && ! $stream->eof())) {
                    throw new AaaInventoryException('Pembacaan target tidak lengkap.');
                }
            }
            $records = json_decode($body,true,32,JSON_THROW_ON_ERROR);
            if (! is_array($records) || ! array_is_list($records) || count($records)>AaaInventoryReader::maxRows()) {
                throw new AaaInventoryException('Daftar target router tidak valid.');
            }
            $match = null;
            foreach ($records as $row) {
                if (! is_array($row) || ! is_string($row['name'] ?? null) || ! is_string($row['.id'] ?? null)
                    || ! preg_match('/\A\*[A-Za-z0-9]+\z/',$row['.id'])) {
                    throw new AaaInventoryException('Identitas target router tidak valid.');
                }
                if (strcasecmp($row['name'],$name) !== 0) {
                    continue;
                }
                if ($match !== null || $row['name'] !== $name) {
                    throw new AaaInventoryException('Nama target ambigu atau berbeda kapitalisasi.');
                }
                // Retain only explicitly requested metadata even if RouterOS
                // returns additional properties. Do not retain password fields.
                $match = array_intersect_key($row,array_flip($fields));
            }
            return $match;
        } finally {
            $stream->close();
        }
    }

    private function boolValue(mixed $value): ?bool
    {
        return match($value){true,'true'=>true,false,'false'=>false,default=>null};
    }

    private function assertMutable(array $row): void
    {
        foreach (['dynamic','default'] as $field) {
            if (array_key_exists($field,$row) && $this->boolValue($row[$field]) !== false) {
                throw new AaaInventoryException('Record dinamis, bawaan atau flag tidak dikenal tidak dapat diubah.');
            }
        }
    }

    private function assertLiveAssignment(PendingRequest $client, AaaBackend $backend, string $category, string $profile): void
    {
        AaaLocalPolicy::assertAssignment($backend,$category,$profile);
        $target = $this->read($client,AaaLocalPolicy::SPECS[$category]['profile_category'],$profile);
        if ($target === null) {
            throw new AaaInventoryException('Profile atau group tidak ditemukan pada router.');
        }
        if ($category === 'system_user') {
            AaaLocalPolicy::assertSafeSystemGroup($target['policy'] ?? null);
        }
    }

    public function apply(AaaBackend $backend, AaaLocalWriter $writer, string $category, string $operation,
        array $payload, #[\SensitiveParameter] ?string $password, callable $beforeSend): string
    {
        $name = $payload['name'];
        AaaLocalPolicy::assertTarget($backend,$writer,$category,$operation,$name);
        $spec = AaaLocalPolicy::SPECS[$category];
        $isUser = in_array($category,AaaLocalPolicy::USER_CATEGORIES,true);
        $client = $this->client($backend,$writer);
        $current = $this->read($client,$category,$name);
        if ($operation === 'create') {
            if ($current !== null) {
                throw new AaaInventoryException('Nama sudah ada; tidak ada overwrite otomatis.');
            }
        } else {
            if ($current === null || ! hash_equals($payload['expected_key'],hash('sha256',$current['.id']))) {
                throw new AaaInventoryException('Identitas router berbeda dari snapshot; lakukan refresh.');
            }
            $this->assertMutable($current);
            if ($isUser) {
                $profile = $current[$spec['profile']] ?? null;
                $disabled = $this->boolValue($current['disabled'] ?? null);
                if ($profile !== $payload['expected_profile'] || $disabled === null || $disabled !== $payload['expected_disabled']) {
                    throw new AaaInventoryException('Profile atau status akun berubah sejak snapshot.');
                }
                $this->assertLiveAssignment($client,$backend,$category,$profile);
                if ($operation === 'delete' && $disabled !== true) {
                    throw new AaaInventoryException('Akun harus dinonaktifkan sebelum dihapus.');
                }
            } else {
                $currentRate = $current['rate-limit'] ?? '';
                if ($currentRate !== '' && AaaLocalPolicy::rateBits($currentRate) === null) {
                    throw new AaaInventoryException('Rate limit kompleks harus dikelola langsung di RouterOS.');
                }
                if ($currentRate !== ($payload['expected_rate'] ?? '')) {
                    throw new AaaInventoryException('Rate limit berubah sejak snapshot; lakukan refresh.');
                }
            }
        }
        $data = [];
        if ($operation === 'create') {
            $data['name'] = $name;
        }
        if (in_array($operation,['create','edit'],true)) {
            if ($isUser) {
                $this->assertLiveAssignment($client,$backend,$category,$payload['profile']);
                $data[$spec['profile']] = $payload['profile'];
                if ($operation === 'create') {
                    // Create disabled; operator must explicitly enable after verification.
                    $data['disabled'] = 'true';
                    if ($category === 'ppp_secret') {
                        $data['service'] = $payload['service'];
                    }
                }
            } else {
                $data['rate-limit'] = $payload['rate'];
            }
        }
        if ($operation === 'suspend' || $operation === 'resume') {
            $data['disabled'] = $operation === 'suspend' ? 'true' : 'false';
        }
        if ($isUser && in_array($operation,['create','reset_password'],true)) {
            if (! is_string($password) || strlen($password)<12 || strlen($password)>128 || preg_match('/[\x00-\x1f\x7f]/',$password)) {
                throw new AaaInventoryException('Password baru tidak memenuhi ketentuan.');
            }
            $data['password'] = $password;
        }

        $path = $spec['path'].($operation === 'create' ? '' : '/'.$current['.id']);
        // Revalidate and persist send-intent before the only mutating request.
        // Any exception after this callback is treated as uncertain.
        $beforeSend();
        try {
            $response = match($operation) {
                'create' => $client->put($path,$data),
                'delete' => $client->delete($path),
                default => $client->patch($path,$data),
            };
            $response->toPsrResponse()->getBody()->close();
            if (! $response->successful()) {
                throw new AaaInventoryException('Router tidak mengonfirmasi perubahan.');
            }
        } catch (Throwable $e) {
            throw new AaaInventoryException('Hasil pengiriman belum dapat dipastikan. Jangan ulangi otomatis.');
        } finally {
            unset($data['password']);
        }

        $after = $this->read($client,$category,$name);
        if ($operation === 'delete') {
            if ($after !== null) {
                throw new AaaInventoryException('Penghapusan belum terverifikasi.');
            }
            return 'verified';
        }
        if ($after === null || ($current !== null && $after['.id'] !== $current['.id'])) {
            throw new AaaInventoryException('Identitas setelah perubahan belum terverifikasi.');
        }
        if ($isUser) {
            $wantedProfile = $payload['profile'] ?? $payload['expected_profile'];
            $wantedDisabled = match($operation){'create','suspend'=>true,'resume'=>false,default=>$payload['expected_disabled']};
            if (($after[$spec['profile']] ?? null) !== $wantedProfile || $this->boolValue($after['disabled'] ?? null) !== $wantedDisabled
                || ($operation === 'create' && $category === 'ppp_secret' && ($after['service'] ?? null) !== $payload['service'])) {
                throw new AaaInventoryException('Metadata akun belum sesuai hasil yang diharapkan.');
            }
            if ($category === 'system_user') {
                $this->assertLiveAssignment($client,$backend,$category,$wantedProfile);
            }
        } elseif (AaaLocalPolicy::rateBits($after['rate-limit'] ?? null) !== AaaLocalPolicy::rateBits($payload['rate'])) {
            throw new AaaInventoryException('Rate limit belum terverifikasi.');
        }
        // No password readback or login attempt. Metadata is verified; password
        // changes are acknowledged, not claimed to prove actual authentication.
        return $isUser && in_array($operation,['create','reset_password'],true) ? 'acknowledged' : 'verified';
    }
}
