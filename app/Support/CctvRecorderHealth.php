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
