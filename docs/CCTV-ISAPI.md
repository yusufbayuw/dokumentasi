# CCTV Center / Hikvision ISAPI

The existing device inventory is the single source of truth. Types named CCTV, Camera, Kamera, CAM or IPCAM (case insensitive, token based) are recognized. Hikvision is the default protocol; compatible devices must expose ISAPI. Existing devices are opt-in and do not receive any network requests automatically.

## Setup

1. Deploy the application and run `php artisan migrate --force`, `php artisan optimize:clear`, and build the assets via `npm ci && npm run build`.
2. As an active super_admin, use Infrastruktur > Perangkat or CCTV Center > Kelola ISAPI > Pengaturan koneksi. Set the existing management IP (RFC1918 IPv4 only), HTTPS/443 by default (HTTP/80 optional on trusted LAN), credentials, optional RTSP port and channel. TLS verification is enabled by default; disable only for a known self-signed device on an isolated LAN.
3. Test Connection reads identity. Refresh detail reads supported sections (identity, status, time, NTP, video SD/HD, image, capabilities). Unsupported endpoints are displayed rather than assumed to work. Device clocks in NTP mode are not switched to manual automatically.
4. Operations are explicit, confirmed, and logged. Changes preserve existing XML fields and require a positive camera ResponseStatus. Video settings and NTP fields vary by model/firmware; check the returned status and refresh after a change. No automatic reboot, camera credential export, or video recording.

## Live View (HLS)

Install a dedicated MediaMTX release (v1.22.1 tested; later versions must support the same v3 path config API) **on the same server as Laravel**, where the server can reach the CCTV VLAN by TCP 554 and the chosen ISAPI port. Download the correct architecture from the official release page (https://github.com/bluenviron/mediamtx/releases), verify its release checksum. Do not expose API 9997 or HLS 8888 publicly. Use a private localhost instance, not the public/shared MediaMTX instance.

Example deployment for Linux/systemd; run as server administrator only after verifying ports are free:

```sh
sudo useradd --system --no-create-home --shell /usr/sbin/nologin dokumentasi-media
sudo install -m 0755 mediamtx /usr/local/bin/mediamtx
sudo install -d -m 0750 -o root -g dokumentasi-media /etc/dokumentasi-mediamtx
sudo install -m 0640 -o root -g dokumentasi-media deploy/mediamtx/mediamtx.yml /etc/dokumentasi-mediamtx/mediamtx.yml
sudo install -m 0644 deploy/mediamtx/dokumentasi-mediamtx.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now dokumentasi-mediamtx
curl -fsS http://127.0.0.1:9997/v3/config/paths/list
```

MediaMTX runs without root privileges. The app creates or updates each camera's path at stream start via the private control API. Credentials stay server-side; never publish control API responses or debug logs. Only authenticated active super_admin requests are accepted at the Laravel media endpoints, with same-origin media and no caching. No direct browser access to MediaMTX. The gateway uses RAM for its short HLS buffer; no recordings/transcoding. Configure a compatible H.264 video substream (with AAC or no audio); H.265 browser support is not universal. SD is default, HD optional. Select up to 16 cameras from CCTV Center. Stop a tile or leave the page to release the on-demand stream after the configured idle timeout.

Use HTTPS for the Dokumentasi site. HLS has several seconds of latency; not intended for latency-critical PTZ. NVR playback and PTZ are not included in this phase. CCTV Center XLSX exports non-secret inventory metadata only. Import existing devices through the Perangkat menu; never import camera secrets through XLSX.

## Diagnostics

- ISAPI timeout: verify server routing/VLAN, port, camera ISAPI service, Digest auth.
- Test Connection OK but Live View fails: verify RTSP is enabled, credentials, channel, TCP access, codec and MediaMTX.
- Gateway unavailable: check local service, listeners, and config API, without exposing source URLs or secrets.
- If replacing an existing camera or changing IP/profile, stop old playback; restart Live View to prepare the current source. Browser URLs from the old profile/IP are invalidated.
