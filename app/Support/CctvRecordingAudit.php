<?php

namespace App\Support;

use DateTimeImmutable;
use DOMDocument;
use DOMElement;
use DOMXPath;

final class CctvRecordingAudit
{
    public const DAYS = [1,7,30];
    public const PAGE_SIZE = 100;
    public const MAX_PAGES = 3;
    public const GAP_SECONDS = 60;

    /** Fixed metadata query; never include a playback URI or arbitrary XML from the user. */
    public static function query(string $id, int $track, int $start, int $end, int $position): string
    {
        return sprintf(
            '<?xml version="1.0" encoding="UTF-8"?><CMSearchDescription version="2.0" xmlns="http://www.isapi.org/ver20/XMLSchema">'
            .'<searchID>%s</searchID><trackIDList><trackID>%d</trackID></trackIDList>'
            .'<timeSpanList><timeSpan><startTime>%s</startTime><endTime>%s</endTime></timeSpan></timeSpanList>'
            .'<contentTypeList><contentType>video</contentType></contentTypeList><maxResults>%d</maxResults>'
            .'<searchResultPostion>%d</searchResultPostion>'
            .'<metadataList><metadataDescriptor>//recordType.meta.std-cgi.com</metadataDescriptor></metadataList></CMSearchDescription>',
            htmlspecialchars($id,ENT_XML1 | ENT_QUOTES,'UTF-8'),$track,self::utc($start),self::utc($end),self::PAGE_SIZE,$position
        );
    }

    public static function utc(int $timestamp): string
    {
        return gmdate('Y-m-d\TH:i:s\Z',$timestamp);
    }

    private static function value(DOMXPath $xp, DOMElement $parent, string $field): ?string
    {
        $nodes = $xp->query('./*[local-name()="'.$field.'"]',$parent);
        return $nodes->length === 1 ? trim($nodes->item(0)->textContent) : null;
    }

    private static function timestamp(?string $raw): ?int
    {
        if ($raw === null || ! preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})\z/D',$raw)) {
            return null;
        }
        try {
            $date = new DateTimeImmutable($raw);
            return DateTimeImmutable::getLastErrors() === false ? $date->getTimestamp() : null;
        } catch (\Exception) {
            return null;
        }
    }

    /** Only accept correctly correlated, bounded video intervals. Never retain playback URLs. */
    public static function page(DOMDocument $doc, string $id, int $track, int $start, int $end, int $position): array
    {
        $root = $doc->documentElement;
        $xp = new DOMXPath($doc);
        $invalid = static fn () => new CctvProtocolException('Indeks rekaman tidak lengkap atau format firmware tidak didukung.');
        if (! $root || $root->localName !== 'CMSearchResult'
            || strtolower(trim(self::value($xp,$root,'searchID') ?? '','{}')) !== strtolower($id)) {
            throw $invalid();
        }
        $status = self::value($xp,$root,'responseStatus');
        $code = self::value($xp,$root,'responseStatusStrg');
        $count = self::value($xp,$root,'numOfMatches');
        $total = self::value($xp,$root,'totalMatches');
        $items = $xp->query('./*[local-name()="matchList"]/*',$root);
        if (! in_array($status,['true','false'],true) || $count === null || ! ctype_digit($count)
            || strlen($count) > 9 || $items->length > self::PAGE_SIZE
            || ($total !== null && (! ctype_digit($total) || strlen($total)>9))) {
            throw $invalid();
        }
        if ($code === 'NO MATCHES' && (int)$count === 0 && $items->length === 0 && ($total === null || (int)$total === 0)) {
            return ['intervals'=>[],'more'=>false,'empty'=>true];
        }
        if ($status !== 'true' || ! in_array($code,['OK','MORE'],true) || $items->length === 0
            || ($code === 'OK' && (int)$count !== $items->length)
            || ($code === 'MORE' && (int)$count < $items->length)
            || ($total !== null && ($code === 'OK' ? (int)$total !== $position+$items->length : (int)$total <= $position+$items->length))) {
            throw $invalid();
        }
        $intervals = [];
        foreach ($items as $item) {
            if (! $item instanceof DOMElement || ! in_array($item->localName,['searchMatchItem','matchElement'],true)
                || self::value($xp,$item,'trackID') !== (string)$track) {
                throw $invalid();
            }
            $mediaTypes = $xp->query('./*[local-name()="mediaSegmentDescriptor"]/*[local-name()="contentType" or local-name()="contenType"]',$item);
            foreach ($mediaTypes as $type) {
                if (strtolower(trim($type->textContent)) !== 'video') {
                    throw $invalid();
                }
            }
            $times = $xp->query('./*[local-name()="timeSpan"]',$item);
            $time = $times->length === 1 ? $times->item(0) : null;
            $a = $time instanceof DOMElement ? self::timestamp(self::value($xp,$time,'startTime')) : null;
            $b = $time instanceof DOMElement ? self::timestamp(self::value($xp,$time,'endTime')) : null;
            if ($a === null || $b === null || $b <= $a || $a >= $end || $b <= $start) {
                throw $invalid();
            }
            // A segment may straddle the requested window; coverage is clipped to it.
            $intervals[] = [max($a,$start),min($b,$end)];
        }
        return ['intervals'=>$intervals,'more'=>$code === 'MORE','empty'=>false];
    }

    /** Union of indexed segments; only complete queries support negative (gap) evidence. */
    public static function summarize(array $intervals, int $start, int $end, bool $complete): array
    {
        usort($intervals,fn ($a,$b)=>$a[0]<=>$b[0] ?: $a[1]<=>$b[1]);
        $merged = [];
        foreach ($intervals as [$a,$b]) {
            $last = count($merged)-1;
            if ($last >= 0 && $a <= $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1],$b);
            } else {
                $merged[] = [$a,$b];
            }
        }
        $covered = 0;
        $cursor = $start;
        $gaps = [];
        foreach ($merged as [$a,$b]) {
            if ($complete && $a-$cursor >= self::GAP_SECONDS) {
                $gaps[] = ['start'=>self::utc($cursor),'end'=>self::utc($a),'seconds'=>$a-$cursor];
            }
            $covered += $b-$a;
            $cursor = $b;
        }
        if ($complete && $end-$cursor >= self::GAP_SECONDS) {
            $gaps[] = ['start'=>self::utc($cursor),'end'=>self::utc($end),'seconds'=>$end-$cursor];
        }
        $first = $merged[0][0] ?? null;

        return [
            'status'=>$complete ? ($first === null ? 'empty' : 'complete') : 'partial',
            'window_start'=>self::utc($start),'window_end'=>self::utc($end),
            'first'=>$first === null ? null : self::utc($first),
            'last'=>$first === null ? null : self::utc($cursor),
            'age_days'=>$first === null ? null : round(($end-$first)/86400,2),
            'covered_seconds'=>$covered,'coverage'=>round(100*$covered/($end-$start),2),
            'gap_count'=>$complete ? count($gaps) : null,
            'gaps'=>$gaps,
        ];
    }
}
