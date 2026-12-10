# CCTV Center / Hikvision ISAPI

The existing device inventory is the single source of truth. Types named CCTV, Camera, Kamera, CAM or IPCAM (case insensitive, token based) are recognized. Hikvision is the default protocol; compatible devices must expose ISAPI. Existing devices are opt-in and do not receive any network requests automatically.

## Setup

1. Deploy the application and run `php artisan migrate --force`, `php artisan optimize:clear`, and build the assets via `npm ci && npm run build`.
2. As an active super_admin, use Infrastruktur > Perangkat or CCTV Center > Kelola ISAPI > Pengaturan koneksi. Set the existing management IP (RFC1918 IPv4 or an explicitly approved and enabled internal CIDR), HTTPS/443 by default (HTTP/80 optional on trusted LAN), credentials, optional RTSP port and channel. TLS verification is enabled by default; disable only for a known self-signed device on an isolated LAN.
3. Test Connection reads identity. Refresh detail reads supported sections (identity, status, time, NTP, video SD/HD, image, capabilities). Unsupported endpoints are displayed rather than assumed to work. Device clocks in NTP mode are not switched to manual automatically.
4. Operations are explicit, confirmed, and logged. Changes preserve existing XML fields and require a positive camera ResponseStatus. Video settings and NTP fields vary by model/firmware; check the returned status and refresh after a change. No automatic reboot, camera credential export, or video recording.

## Internal CCTV subnets outside RFC1918

RFC1918 remains the default. A network using non-RFC1918 addresses internally is not automatically trusted. The server operator must verify local routing to the organization's actual camera subnet (for example, `ip route get <inventory-camera-IP>` and verify that the route/interface leads to the CCTV VLAN, not the internet). Enforce an outbound network boundary for the camera subnet before granting access.

Set `CCTV_APPROVED_CIDRS` on the application server to a comma-separated list of explicitly approved canonical IPv4 CIDRs, each /16 through /32. The default is empty. Loopback, link-local, multicast and reserved high ranges cannot be approved; broad internet ranges are rejected. Refresh the config cache and restart queue workers after changing this server security boundary. Then go to **Administrator > Pengaturan > CCTV > Allowed CCTV CIDR tambahan**, enter the approved CIDRs and save. The UI can enable only entries allowed by the server; remove entries in UI to disable them. No changes to physical camera addresses, no automatic approval and no change to the provisioning password safeguards. The dry-run now displays the recorded IPv4 even when the CIDR is not allowed.

The same boundary applies to ISAPI and Live View. Manual ICMP monitoring uses the existing monitored inventory (independent of ISAPI access); it does not try camera passwords or start streams.

## Initial credential provisioning (Artisan)

Run only as an authorized server administrator on the application server with access to the organization's CCTV VLAN. Apply the database migration first.

```sh
php artisan cctv:password --dry-run
php artisan cctv:password --device=123
php artisan cctv:password
```

Dry-run reads the existing inventory and monitoring history without contacting cameras, pinging, or changing database records. The real command previews targets, prompts for the username (default `admin`), protocol and port for cameras without profiles, and up to three already-known passwords using hidden input. Leave the next password blank when finished and confirm the authorized operation. Use an interactive terminal; there are no password command-line options or unattended execution.

Only cameras with current online ICMP results for their current allowed management IP are eligible. Offline/stale/unmonitored devices, duplicate camera IPs, existing ISAPI credential records, and addresses in cooldown are skipped. Existing profiles retain their connection settings. New profiles default to HTTPS with certificate verification; HTTP may be explicitly selected for a trusted isolated LAN. No automatic protocol downgrade or certificate bypass occurs.

The command validates credentials using Digest authentication and requires a positive ISAPI login response plus readable device identity. It processes cameras sequentially, stops on unknown errors or lockout indicators, and proceeds to another supplied password only when the camera explicitly reports an unlocked account with more than two remaining attempts. A database-backed cooldown of at least one hour per IP prevents repeated provisioning runs; longer reported lock durations are respected within the supported timestamp range. This cannot guarantee that a camera's own account lockout policy will never trigger.

After successful verification, the application stores the winning credential encrypted, activates its ISAPI profile, records the identity, and fills missing inventory model, serial number and firmware fields. Existing inventory identity values are not overwritten. Failed passwords are not saved or printed. Live View remains disabled; no reboot, streaming, camera password change or device-side security setting change is performed. ISAPI must already be available on the camera firmware; the command only enables its application-side integration.

Use `php artisan cctv:ping --device=123` to refresh the stored monitoring result if it is stale, then use the one-device provisioning option for initial acceptance testing. Unsupported login responses, restricted permissions, certificate failures, or unconfirmed identity require manual inspection. Do not use this command as a recurring scheduler or password guessing tool.

## Enable Live View in bulk

After credential provisioning (or a successful Test Connection), run:

```sh
php artisan cctv:live-view --dry-run
php artisan cctv:live-view --device=123
php artisan cctv:live-view
```

The command enables existing profiles only when ISAPI is enabled, the stored ISAPI result is connected, credentials are readable and not expired, the approved management IP is valid, and RTSP port/channel settings are valid. It skips already-enabled profiles, missing/unverified credentials, and unsupported devices. No new password attempts, ping, MediaMTX calls, or RTSP connections are made. Offline or stale ICMP status is not a blocker because this only prepares application settings; actual stream availability is checked when a user plays a camera. Existing ISAPI health, identity, and connection settings are preserved. Changes are individually logged, and repeating the command is safe.

## Snapshot viewer

Use Snapshot from Kelola ISAPI or Live View to open an in-page modal. Each opening or explicit Ambil ulang request fetches a new JPEG via the authenticated same-origin snapshot endpoint. No new tab, server-side image storage, or automatic refresh. Closing the viewer leaves the Live View player in place.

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
