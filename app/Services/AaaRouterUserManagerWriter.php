<?php

namespace App\Services;

use App\Models\AaaBackend;
use App\Models\AaaLocalWriter;
use App\Support\AaaEndpoint;
use App\Support\AaaInventoryException;
use App\Support\AaaUserManagerPolicy as Policy;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Throwable;

/** One approved REST mutation, with bounded metadata reads and no password export. */
class AaaRouterUserManagerWriter
{
    private function client(AaaBackend $backend,AaaLocalWriter $writer): PendingRequest
    {
        $endpoint = AaaEndpoint::resolve($backend->mode,$backend->endpoint_key);
        return Http::baseUrl($endpoint['url'])->withBasicAuth($writer->username,$writer->password)
            ->acceptJson()->asJson()->connectTimeout(3)->timeout(8)
            ->withOptions(['verify'=>$endpoint['ca']??true,'allow_redirects'=>false,'stream'=>true,'read_timeout'=>3]);
    }

    private function rows(PendingRequest $client,string $category): array
    {
        $fields = match($category) {
            'um_user'=>['.id','name','group','disabled','shared-users'],
            'um_group'=>['.id','name','outer-auths','inner-auths'],
            'um_profile'=>['.id','name','validity','starts-when'],
            'um_limitation'=>['.id','name','transfer-limit','uptime-limit'],
            'um_assignment'=>['.id','user','profile'],
            'um_profile_limitation'=>['.id','profile','limitation','from-time','till-time','weekdays'],
        };
        $response = $client->get(Policy::PATHS[$category],['.proplist'=>implode(',',$fields)]);
        $stream = $response->toPsrResponse()->getBody();
        try {
            if (! $response->successful()) {
                throw new AaaInventoryException('Pembacaan User Manager ditolak.');
            }
            $body = '';
            $deadline = microtime(true)+8;
            while (! $stream->eof()) {
                $chunk = $stream->read(8192);
                $body .= $chunk;
                if (strlen($body)>AaaInventoryReader::maxBytes() || microtime(true)>$deadline || ($chunk==='' && ! $stream->eof())) {
                    throw new AaaInventoryException('Pembacaan User Manager tidak lengkap.');
                }
            }
            $data = json_decode($body,true,32,JSON_THROW_ON_ERROR);
            if (! is_array($data) || ! array_is_list($data) || count($data)>AaaInventoryReader::maxRows()) {
                throw new AaaInventoryException('Daftar User Manager tidak valid atau terlalu besar.');
            }
            $rows = [];
            $seen = [];
            foreach ($data as $row) {
                if (! is_array($row) || ! is_string($row['.id']??null) || ! preg_match('/\A\*[A-Za-z0-9]+\z/',$row['.id'])
                    || isset($seen[$row['.id']])) {
                    throw new AaaInventoryException('Identitas User Manager tidak valid.');
                }
                $seen[$row['.id']] = true;
                foreach ($fields as $field) {
                    if (! array_key_exists($field,$row) && in_array($field,['outer-auths','inner-auths','validity','starts-when','transfer-limit','uptime-limit','shared-users','from-time','till-time','weekdays'],true)) {
                        $row[$field] = null;
                        continue;
                    }
                    if (! array_key_exists($field,$row) || (! is_string($row[$field]) && ! is_bool($row[$field]) && ! is_int($row[$field]))) {
                        throw new AaaInventoryException('Metadata User Manager tidak lengkap.');
                    }
                }
                $rows[] = array_intersect_key($row,array_flip($fields));
            }
            return $rows;
        } finally {
            $stream->close();
        }
    }

    private function named(PendingRequest $client,string $category,string $name): ?array
    {
        $match = null;
        foreach ($this->rows($client,$category) as $row) {
            if (! is_string($row['name'])) {
                throw new AaaInventoryException('Nama User Manager tidak valid.');
            }
            if (strcasecmp($row['name'],$name)!==0) {
                continue;
            }
            if ($match!==null || $row['name']!==$name) {
                throw new AaaInventoryException('Nama User Manager ambigu.');
            }
            $match = $row;
        }
        return $match;
    }

    private function requireNamed(PendingRequest $client,string $category,string $name): array
    {
        return $this->named($client,$category,$name) ?? throw new AaaInventoryException('Objek User Manager belum ditemukan.');
    }

    private function disabled(mixed $value): ?bool
    {
        return match($value){true,'true','yes'=>true,false,'false','no'=>false,default=>null};
    }

    private function countLinks(PendingRequest $client,string $category,string $field,string $name,?string $secondField=null,?string $second=null): int
    {
        $count=0;
        foreach ($this->rows($client,$category) as $row) {
            if (! is_string($row[$field]) || ($secondField!==null && ! is_string($row[$secondField]))) {
                throw new AaaInventoryException('Metadata penugasan tidak valid.');
            }
            if (strcasecmp($row[$field],$name)===0
                && ($secondField===null || strcasecmp($row[$secondField],$second)===0)) {
                if ($row[$field]!==$name || ($secondField!==null && $row[$secondField]!==$second)) {
                    throw new AaaInventoryException('Penugasan User Manager ambigu.');
                }
                $count++;
            }
        }
        return $count;
    }

    private function send(PendingRequest $client,string $method,string $path,#[\SensitiveParameter] array $data,callable $beforeSend): void
    {
        $beforeSend();
        try {
            $response = match($method) {
                'PUT'=>$client->put($path,$data),
                'PATCH'=>$client->patch($path,$data),
                'DELETE'=>$client->delete($path),
            };
            $response->toPsrResponse()->getBody()->close();
            if (! $response->successful()) {
                throw new AaaInventoryException('Router tidak mengonfirmasi perubahan.');
            }
        } catch (Throwable $e) {
            throw new AaaInventoryException('Hasil pengiriman User Manager belum dapat dipastikan.');
        }
    }

    public function apply(AaaBackend $backend,AaaLocalWriter $writer,string $category,string $operation,
        array $payload,#[\SensitiveParameter] ?string $password,callable $beforeSend): string
    {
        $name=$payload['name'];
        Policy::assertTarget($backend,$writer,$category,$operation,$name);
        $client=$this->client($backend,$writer);
        $current=$this->named($client,$category,$name);
        if ($operation==='create') {
            if ($current!==null) {
                throw new AaaInventoryException('Nama sudah ada; tidak ada overwrite otomatis.');
            }
        } elseif ($current===null || ! hash_equals($payload['expected_key'],hash('sha256',$current['.id']))) {
            throw new AaaInventoryException('Identitas User Manager berbeda dari snapshot.');
        }
        if ($category==='um_user' && $current!==null) {
            if (($current['group']??null)!==$payload['expected_group'] || $this->disabled($current['disabled'])!==$payload['expected_disabled']) {
                throw new AaaInventoryException('Group atau status akun berubah sejak snapshot.');
            }
            if (isset($payload['expected_shared_users']) && (string)$current['shared-users']!==$payload['expected_shared_users']) {
                throw new AaaInventoryException('Jumlah sesi berubah sejak snapshot.');
            }
            Policy::assertAllowed($backend,'groups',$current['group']);
            $this->requireNamed($client,'um_group',$current['group']);
        }
        if ($operation==='assign_profile') {
            if ($this->disabled($current['disabled'])!==true) {
                throw new AaaInventoryException('Akun harus disabled sebelum penugasan profile.');
            }
            $profile=$payload['profile'];
            Policy::assertAllowed($backend,'profiles',$profile);
            $this->requireNamed($client,'um_profile',$profile);
            if ($this->countLinks($client,'um_assignment','user',$name,'profile',$profile)!==0) {
                throw new AaaInventoryException('Profile sudah pernah ditugaskan; tidak membuat penugasan duplikat.');
            }
            $this->send($client,'PUT',Policy::PATHS['um_assignment'],['user'=>$name,'profile'=>$profile],$beforeSend);
            if ($this->countLinks($client,'um_assignment','user',$name,'profile',$profile)!==1) {
                throw new AaaInventoryException('Penugasan profile belum terverifikasi.');
            }
            return 'verified';
        }
        if ($operation==='attach_limitation') {
            $limit=$payload['limitation'];
            Policy::assertAllowed($backend,'profiles',$name);
            Policy::assertAllowed($backend,'limitations',$limit);
            $this->requireNamed($client,'um_limitation',$limit);
            if ($this->countLinks($client,'um_assignment','profile',$name)!==0
                || $this->countLinks($client,'um_profile_limitation','profile',$name,'limitation',$limit)!==0) {
                throw new AaaInventoryException('Profile sudah ditugaskan ke user atau limitation sudah terhubung.');
            }
            $days = ['sunday','monday','tuesday','wednesday','thursday','friday','saturday'];
            $this->send($client,'PUT',Policy::PATHS['um_profile_limitation'],[
                'profile'=>$name,'limitation'=>$limit,'from-time'=>'0s','till-time'=>'23h59m59s','weekdays'=>implode(',',$days),
            ],$beforeSend);
            $links = array_values(array_filter($this->rows($client,'um_profile_limitation'),
                fn($row)=>$row['profile']===$name && $row['limitation']===$limit));
            $actualDays = is_string($links[0]['weekdays']??null)
                ? array_map(fn($day)=>strtolower(trim($day)),explode(',',$links[0]['weekdays'])) : [];
            sort($days); sort($actualDays);
            if (count($links)!==1 || Policy::seconds($links[0]['from-time'])!==0
                || Policy::seconds($links[0]['till-time'])!==86399 || $actualDays!==$days) {
                throw new AaaInventoryException('Penugasan atau jadwal limitation belum terverifikasi.');
            }
            return 'verified';
        }
        $data = $operation==='create' ? ['name'=>$name] : [];
        if ($category==='um_user') {
            if (in_array($operation,['create','edit'],true)) {
                Policy::assertAllowed($backend,'groups',$payload['group']);
                $this->requireNamed($client,'um_group',$payload['group']);
                $data['group']=$payload['group'];
                $data['shared-users']=(string)$payload['shared_users'];
                if ($operation==='create') {
                    $data['disabled']='true';
                }
            }
            if (in_array($operation,['suspend','resume'],true)) {
                $data['disabled']=$operation==='suspend'?'true':'false';
            }
            if (in_array($operation,['create','reset_password'],true)) {
                if (! is_string($password) || strlen($password)<12 || strlen($password)>128 || preg_match('/[\x00-\x1f\x7f]/',$password)) {
                    throw new AaaInventoryException('Password User Manager tidak valid.');
                }
                $data['password']=$password;
            }
            if ($operation==='delete' && ($this->disabled($current['disabled'])!==true
                || $this->countLinks($client,'um_assignment','user',$name)!==0)) {
                throw new AaaInventoryException('Penghapusan memerlukan akun disabled tanpa penugasan profile.');
            }
        } elseif ($category==='um_group') {
            Policy::assertAllowed($backend,'group_presets',$payload['preset']);
            $data+=Policy::GROUP_PRESETS[$payload['preset']];
        } elseif ($category==='um_profile') {
            $data+=['validity'=>$payload['validity_days'].'d','starts-when'=>$payload['starts_when']];
        } elseif ($category==='um_limitation') {
            $data+=['transfer-limit'=>$payload['transfer_bytes'].'B','uptime-limit'=>($payload['uptime_minutes']===0?'0s':$payload['uptime_minutes'].'m')];
        }
        $path=Policy::PATHS[$category].($operation==='create'?'':'/'.$current['.id']);
        $this->send($client,match($operation){'create'=>'PUT','delete'=>'DELETE',default=>'PATCH'},$path,$data,$beforeSend);
        unset($data['password']);
        $after=$this->named($client,$category,$name);
        if ($operation==='delete') {
            if ($after!==null) {
                throw new AaaInventoryException('Penghapusan belum terverifikasi.');
            }
            return 'verified';
        }
        if ($after===null || ($current!==null && $after['.id']!==$current['.id'])) {
            throw new AaaInventoryException('Identitas setelah perubahan belum terverifikasi.');
        }
        $matches=match($category) {
            'um_user'=>($after['group']===($payload['group']??$payload['expected_group'])
                && $this->disabled($after['disabled'])===match($operation){'create','suspend'=>true,'resume'=>false,default=>$payload['expected_disabled']}
                && (! isset($payload['shared_users']) || (string)$after['shared-users']===(string)$payload['shared_users'])),
            'um_group'=>$after['outer-auths']===$data['outer-auths'] && $after['inner-auths']===$data['inner-auths'],
            'um_profile'=>Policy::seconds($after['validity'])===$payload['validity_days']*86400 && $after['starts-when']===$payload['starts_when'],
            'um_limitation'=>Policy::bytes($after['transfer-limit'])===$payload['transfer_bytes']
                && Policy::seconds($after['uptime-limit'])===$payload['uptime_minutes']*60,
        };
        if (! $matches) {
            throw new AaaInventoryException('Metadata User Manager belum sesuai hasil yang diharapkan.');
        }
        return $category==='um_user' && in_array($operation,['create','reset_password'],true)?'acknowledged':'verified';
    }
}
