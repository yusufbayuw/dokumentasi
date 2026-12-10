<?php

namespace App\Support;

use App\Models\CctvViewGroup;
use App\Models\Device;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class CctvGroups
{
    public static function options(): array
    {
        abort_unless(CctvDevice::canAccess(auth()->user()),403);
        return CctvDevice::query()->with('ruangan.lantai.gedung')
            ->whereHas('cctvProfile',fn ($q) => $q->where('enabled',true)->where('live_enabled',true))
            ->orderBy('nama')->get()->filter(fn (Device $d) => CctvDevice::allowsAddress(CctvDevice::inventoryAddress($d)))
            ->mapWithKeys(fn (Device $d) => [$d->id => $d->nama.' — '.implode(' / ',array_filter([
                $d->ownerUnit?->nama,$d->ruangan?->lantai?->gedung?->nama,$d->ruangan?->lantai?->nama,$d->ruangan?->nama,
            ]))])->all();
    }

    public static function save(User $actor, array $data, ?CctvViewGroup $group = null): CctvViewGroup
    {
        abort_unless(CctvDevice::canAccess($actor) && (! $group || (int) $group->user_id === (int) $actor->id),403);
        $validated = Validator::make($data,[
            'name'=>['required','string','max:100',Rule::unique('cctv_view_groups','name')->where('user_id',$actor->id)->ignore($group?->id)],
            'device_ids'=>['required','array','min:1','max:16'],
            'device_ids.*'=>['required','integer','min:1','distinct'],
        ])->validate();
        $ids = array_map('intval',$validated['device_ids']);
        if (count(self::availableIds($actor,$ids)) !== count($ids)) {
            throw ValidationException::withMessages(['device_ids'=>'Pilih kamera dengan ISAPI dan Live View aktif pada subnet yang diizinkan.']);
        }
        $group ??= new CctvViewGroup(['user_id'=>$actor->id]);
        $group->fill(['name'=>$validated['name'],'device_ids'=>$ids])->save();
        return $group;
    }

    public static function availableIds(User $actor, array $ids): array
    {
        abort_unless(CctvDevice::canAccess($actor),403);
        if ($ids === [] || count($ids)>16) {
            return [];
        }
        $available = CctvDevice::query()->whereIn('id',array_map('intval',$ids))
            ->whereHas('cctvProfile',fn ($q) => $q->where('enabled',true)->where('live_enabled',true))
            ->get()->filter(fn (Device $d) => CctvDevice::allowsAddress(CctvDevice::inventoryAddress($d)))
            ->pluck('id')->all();
        return array_values(array_intersect(array_map('intval',$ids),$available));
    }

    public static function open(User $actor, CctvViewGroup $group): array
    {
        abort_unless(CctvDevice::canAccess($actor) && (int) $group->user_id === (int) $actor->id,403);
        return self::availableIds($actor,$group->device_ids ?? []);
    }
}
