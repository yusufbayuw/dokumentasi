<?php

namespace App\Support;

use App\Models\Device;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Throwable;

final class CctvRecorderHealth
{
    private const GOOD = ['ok','normal','idle','sleeping'];
    private const BAD = ['error','abnormal','unformatted','uninitialized','mismatch','offline','smartfailed','repairing','formatting'];

    private static function field(DOMElement $node,string $name): ?string
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === $name) {
                return mb_substr(trim($child->textContent),0,64);
            }
        }
        return null;
    }

    private static function amount(?string $value): ?float
    {
        if (! is_numeric($value) || ! is_finite((float) $value) || (float) $value < 0 || (float) $value > 1e12) {
            return null;
        }
        return (float) $value;
    }

    public static function disks(DOMDocument $doc): ?array
    {
        $nodes = (new DOMXPath($doc))->query('/*[local-name()="hddList"]/*[local-name()="hdd"]');
        if ($nodes->length > 128) {
            return null;
        }
        $rows = [];
        foreach ($nodes as $node) {
            if (! $node instanceof DOMElement || ! filled($id = self::field($node,'id'))) {
                continue;
            }
            $capacity = self::amount(self::field($node,'capacity'));
            $free = self::amount(self::field($node,'freeSpace'));
            if ($capacity !== null && $free !== null && $free > $capacity) {
                $free = null;
            }
            $status = strtolower(self::field($node,'status') ?? '');
            $rows[] = ['id'=>$id,'status'=>in_array($status,[...self::GOOD,...self::BAD,'notexist'],true)?$status:'unknown',
                'capacity_mb'=>$capacity,'free_mb'=>$free];
        }
        return $rows;
    }

    public static function channels(DOMDocument $doc): ?array
    {
        $nodes = (new DOMXPath($doc))->query('/*[local-name()="InputProxyChannelStatusList"]/*[local-name()="InputProxyChannelStatus"]');
        if ($nodes->length > 512) {
            return null;
        }
        $rows = [];
        foreach ($nodes as $node) {
            if (! $node instanceof DOMElement || ! filled($id = self::field($node,'id'))) {
                continue;
            }
            $rows[] = ['id'=>$id,'online'=>match(strtolower(self::field($node,'online')??'')){
                'true','1'=>true,'false','0'=>false,default=>null}];
        }
        return $rows;
    }

    public static function recording(string $raw): ?array
    {
        try {
            $json = json_decode($raw,true,32,JSON_THROW_ON_ERROR);
            $items = $json['ChanStatus'] ?? null;
            if (! is_array($items) || ! array_is_list($items) || count($items)>512) {
                return null;
            }
            $rows = [];
            foreach ($items as $item) {
                if (! is_array($item) || ! is_int($item['chanNo'] ?? null) || $item['chanNo']<1) {
                    continue;
                }
                $rows[] = ['id'=>$item['chanNo'],
                    'recording'=>match($item['record']??null){1=>true,0=>false,default=>null},
                    'exception'=>in_array($item['recordStatus']??null,[0,1,2,3],true)?$item['recordStatus']:null];
            }
            return $rows;
        } catch (Throwable) {
            return null;
        }
    }

    private static function channelId(mixed $value): ?int
    {
        if ((! is_string($value) && ! is_int($value)) || ! preg_match('/^[1-9][0-9]{0,3}$/D', (string) $value)) {
            return null;
        }
        $id = (int) $value;
        return $id <= 4096 ? $id : null;
    }

    /** Only keep display metadata, never source credentials, URLs or raw XML. */
    public static function channelInventory(DOMDocument $doc): ?array
    {
        $nodes = (new DOMXPath($doc))->query('/*[local-name()="InputProxyChannelList"]/*[local-name()="InputProxyChannel"]');
        if ($nodes->length > 512) {
            return null;
        }
        $rows = [];
        foreach ($nodes as $node) {
            if (! $node instanceof DOMElement || ! ($id = self::channelId(self::field($node, 'id')))) {
                continue;
            }
            if (isset($rows[$id])) {
                return null;
            }
            $ip = null;
            foreach ($node->childNodes as $child) {
                if ($child instanceof DOMElement && $child->localName === 'sourceInputPortDescriptor') {
                    $candidate = self::field($child, 'ipAddress');
                    $ip = filter_var($candidate, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? $candidate : null;
                    break;
                }
            }
            $rows[$id] = ['id'=>$id, 'name'=>self::field($node,'name'), 'ip'=>$ip];
        }
        return array_values($rows);
    }

    /** Main stream IDs explicitly advertised by the recorder's IP-stream list. */
    public static function streams(DOMDocument $doc): ?array
    {
        $nodes = (new DOMXPath($doc))->query('/*[local-name()="StreamingChannelList"]/*[local-name()="StreamingChannel"]');
        if ($nodes->length > 1536) {
            return null;
        }
        $ids = [];
        foreach ($nodes as $node) {
            if (! $node instanceof DOMElement) {
                continue;
            }
            $raw = self::field($node,'id');
            if (! is_string($raw) || ! preg_match('/^[1-9][0-9]{2,5}$/D',$raw)) {
                continue;
            }
            $stream = (int) $raw;
            $channel = intdiv($stream,100);
            if ($stream % 100 === 1 && self::channelId($channel)) {
                $ids[$stream] = $stream;
            }
        }
        return array_values($ids);
    }

    /** Combine matching numeric channel IDs; missing data is unknown, not offline. */
    public static function channelDetails(Device $device): array
    {
        $data = $device->cctvProfile?->summary['recorder'] ?? [];
        $rows = [];
        foreach (['inventory','channels','recording'] as $source) {
            $seen = [];
            foreach ($data[$source] ?? [] as $entry) {
                if (! is_array($entry) || ! ($id = self::channelId($entry['id'] ?? null))) {
                    continue;
                }
                if (isset($seen[$id])) {
                    // Conflicting duplicate status: show unknown for this source.
                    foreach (match ($source) {'inventory'=>['name','ip'],'channels'=>['online'],default=>['recording','exception']} as $field) {
                        $rows[$id][$field] = null;
                    }
                    continue;
                }
                $seen[$id] = true;
                $rows[$id] ??= ['id'=>$id,'name'=>null,'ip'=>null,'online'=>null,'recording'=>null,'exception'=>null,'stream'=>null];
                foreach (match ($source) {'inventory'=>['name','ip'],'channels'=>['online'],default=>['recording','exception']} as $field) {
                    $rows[$id][$field] = $entry[$field] ?? null;
                }
            }
        }
        foreach ($data['streams'] ?? [] as $stream) {
            if (! is_int($stream) || $stream % 100 !== 1 || ! ($id = self::channelId(intdiv($stream,100)))) {
                continue;
            }
            $rows[$id] ??= ['id'=>$id,'name'=>null,'ip'=>null,'online'=>null,'recording'=>null,'exception'=>null,'stream'=>null];
            $rows[$id]['stream'] = $stream;
        }
        ksort($rows, SORT_NUMERIC);
        return array_values($rows);
    }

    public static function snapshotOptions(Device $device): array
    {
        return self::mainStreamOptions($device);
    }

    public static function mainStreamOptions(Device $device): array
    {
        if (CctvHealth::isapi($device) !== 'connected') {
            return [];
        }
        return collect(self::channelDetails($device))->filter(fn ($row) => $row['stream'] !== null)
            ->mapWithKeys(fn ($row) => [$row['stream'] => 'Kanal '.$row['id'].($row['name'] ? ' - '.$row['name'] : '')])->all();
    }

    public static function summary(Device $device): array
    {
        $data = CctvHealth::isapi($device)==='connected' ? ($device->cctvProfile?->summary['recorder']??[]) : [];
        $disks = collect($data['disks']??[])->reject(fn ($disk)=>($disk['status']??null)==='notexist');
        $faults = $disks->filter(fn ($disk)=>in_array($disk['status']??null,self::BAD,true))->count();
        $healthy = $disks->isNotEmpty() && $disks->every(fn ($disk)=>in_array($disk['status']??null,self::GOOD,true));
        $capacityKnown = $disks->isNotEmpty() && $disks->every(fn ($disk)=>is_numeric($disk['capacity_mb']??null)&&is_numeric($disk['free_mb']??null));
        $channels = collect($data['channels']??[]);
        $recording = collect($data['recording']??[]);
        return [
            'storage'=>$faults?'problem':($healthy?'normal':'unknown'),
            'disk_faults'=>$disks->isEmpty()?null:$faults,'capacity_mb'=>$capacityKnown?$disks->sum('capacity_mb'):null,
            'free_mb'=>$capacityKnown?$disks->sum('free_mb'):null,
            'online'=>$channels->whereNotNull('online')->isEmpty()?null:$channels->whereStrict('online',true)->count(),
            'offline'=>$channels->whereNotNull('online')->isEmpty()?null:$channels->whereStrict('online',false)->count(),
            'recording'=>$recording->whereNotNull('recording')->isEmpty()?null:$recording->whereStrict('recording',true)->count(),
            'recording_faults'=>$recording->whereNotNull('exception')->isEmpty()?null:$recording->filter(fn ($r)=>in_array($r['exception']??null,[1,2,3],true))->count(),
        ];
    }
}
