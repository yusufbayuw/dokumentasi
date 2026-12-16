<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Services\CctvIsapi;
use App\Services\CctvStream;
use App\Support\CctvDevice;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class CctvController extends Controller
{
    public function start(Request $request, Device $device, string $quality, CctvStream $stream)
    {
        CctvDevice::authorize($device, $request->user());
        try {
            return response()->json(['url' => $stream->prepare($device, $request->user(), $quality)])->header('Cache-Control', 'no-store');
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (Throwable) {
            return response()->json(['message' => 'Live View tidak tersedia. Periksa konfigurasi CCTV dan gateway MediaMTX.'], 503);
        }
    }

    public function hls(Request $request, Device $device, string $quality, string $revision, string $asset, CctvStream $stream): Response
    {
        CctvDevice::authorize($device, $request->user());
        try {
            [$body, $mime] = $stream->asset($device, $request->user(), $quality, $revision, $asset, $request->query('session'));
            return $this->privateResponse($body, $mime);
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (Throwable) {
            return response('Stream tidak tersedia.', 503)->header('Cache-Control', 'no-store');
        }
    }

    public function snapshot(Request $request, Device $device, CctvIsapi $isapi): Response
    {
        CctvDevice::authorize($device, $request->user());
        try {
            return $this->privateResponse($isapi->snapshot($device, $request->user()), 'image/jpeg');
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (Throwable) {
            return response('Snapshot tidak tersedia.', 503)->header('Cache-Control', 'no-store');
        }
    }

    public function recorderSnapshot(Request $request, Device $device, string $stream, CctvIsapi $isapi): Response
    {
        CctvDevice::authorizeRecorder($device,$request->user());
        $revision = $request->query('revision');
        abort_unless(is_string($revision) && strlen($revision) <= 64,404);
        try {
            return $this->privateResponse($isapi->recorderSnapshot($device,$request->user(),(int)$stream,$revision),'image/jpeg');
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (Throwable) {
            return response('Snapshot NVR tidak tersedia.',503)->header('Cache-Control','no-store');
        }
    }

    private function privateResponse(string $body, string $mime): Response
    {
        return response($body, 200, [
            'Content-Type' => $mime, 'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff', 'Cross-Origin-Resource-Policy' => 'same-origin',
        ]);
    }
}
