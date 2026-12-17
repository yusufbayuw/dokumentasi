# CCTV Center / Hikvision ISAPI

The existing device inventory is the single source of truth. Types named CCTV, Camera, Kamera, CAM or IPCAM (case insensitive, token based) are recognized. Hikvision is the default protocol; compatible devices must expose ISAPI. NVR/DVR/XVR types are separated from IP cameras even when their type also contains the word CCTV. Existing devices are opt-in; automated reads are disabled by default.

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

Use HTTPS for the Dokumentasi site. HLS has several seconds of latency; not intended for latency-critical PTZ. NVR playback, recording retrieval and PTZ are not included. CCTV Center XLSX exports non-secret inventory metadata only. Import existing devices through the Perangkat menu; never import camera secrets through XLSX.

## CCTV Operations Center

The CCTV Center dashboard separates current ICMP health, current ISAPI health, stale/unknown observations and Live View configuration. Live View configured is not a playback test. The clock observation compares the camera ISO 8601 timestamp with the worker host midpoint only when the OS reports synchronized time; unsupported time or an untrusted server is not interpreted as zero drift.

The **CCTV Action Group** header provides Check ISAPI All and Refresh Details All (up to 200 enabled cameras per batch). Selected rows support those reads, manual clock synchronization (up to 50) and reboot (up to 16). Reboot requires explicit selected targets and confirmation, recent online ICMP and ISAPI, a 30-minute per-device enqueue cooldown, staggered availability and a shared-cache 20-second fleet spacing guard. If the spacing guard is busy, the camera is skipped rather than retried. Clock synchronization requires trusted server time and manual camera time mode. Writes marked Diterima kamera are acknowledgements, not proof of post-operation recovery. Check the device again after a write; never automatically replay an uncertain reboot or clock command.

The existing asynchronous default queue runs the operation jobs (maximum execution time 50 seconds, one attempt). No new worker connection is required. Use a worker listening to monitoring,default with timeout at least 60 and database retry_after above 60, as in README. Every job rechecks the requesting administrator, device type, allowed address, profile revision, credentials and eligibility. Duplicate endpoints and pending operations are skipped. Riwayat Operasi gives per-device results and batch IDs, filters and XLSX export. Queued work expires after an hour; interrupted work is marked uncertain. Automatic operation history is retained for seven days; other operation history follows the existing monitoring history retention.

### Saved Live View groups

Select 1–16 enabled Live View cameras in the table and choose Simpan kelompok Live View. Alternatively use Kelompok Live View to create, edit, open or delete personal saved groups. The camera picker includes unit and location. Reopening revalidates the current allowed inventory and does not start video automatically. Group deletion never deletes cameras. XLSX supports metadata export, template and validated create-only import (name, camera_ids separated by commas). Groups are scoped to their active super-admin owner.

### Opt-in monitoring and alerts

In Administrator > Pengaturan > CCTV, enable automatic read-only ISAPI checks and optionally enable summary notifications. The default interval is 120 minutes, maximum five cameras/recorders per scheduler minute, clock tolerance 30 seconds. The scheduler uses the existing inventory, recent online ICMP, and previously successful ISAPI profiles. A failed ISAPI observation suspends further automatic probes for that device until a manual successful check. Credentials are never guessed, changed, or exported. No automatic reboot, clock write, stream, or recording is started. Turning automation off prevents queued automatic jobs from contacting devices.

Notifications aggregate offline cameras, ISAPI errors, measured clock drift and NVR errors for active super-admins, at most one new-issue summary per hour. Stale and unsupported results remain explicitly unknown; they are not treated as confirmed outages. The existing scheduler, shared cache and asynchronous worker must be healthy.

### NVR Center (read-only)

Register the actual recorder in Perangkat with a type name or code containing NVR, DVR or XVR. Open CCTV Center > NVR Center, configure the existing management IP and a manually supplied, authorized ISAPI account (read-only privilege where supported), then use Periksa. NVRs cannot be selected by camera password provisioning, camera Live View or camera write operations. The same approved CIDR and TLS rules apply.

For Hikvision-compatible firmware, the collector uses fixed GET endpoints for identity, HDD list, digital channel status, and current recording status. It stores only the needed disk/channel status and numeric capacity data, not raw responses or credentials. NVR detail is shown in a modal. Missing/unsupported/invalid data is unknown, never healthy; empty disk slots are not interpreted as disk failures. A channel not recording at the instant of inspection may be scheduled or motion-triggered; only explicit recording exceptions are flagged. An observed recording state does not establish complete footage, retention, or playback health. The NVR collector supports the same opt-in schedule after a successful manual read. Model-specific compatibility must be verified against physical NVRs before relying on notifications.

Protocol reference: Hikvision Intelligent Security API (General Application) Developer Guide, HDD management and channel status, and Hikvision IP Surveillance API (RaCM Part) User Guide. The implementation does not include disk formatting, NVR channel configuration, playback, retention verification, or retrieval of recorded video.

### NVR channel discovery and snapshots

On the existing recorder check, two additional fixed GET requests read the IP
channel inventory and advertised IP streaming channels. Only numeric IDs, channel
name and valid reported IPv4 are retained; credentials, URLs, raw XML and other
fields are ignored. Channel details combine matching numeric IDs from inventory,
online and recording observations; unknown values remain unknown. The reported
camera IP is not contacted, automatically registered or assumed to identify a CMDB device.

After a successful fresh inspection, **Snapshot kanal** shows explicitly advertised
main streams from the recorder's StreamingProxy channel list. Select a channel to
fetch a same-origin JPEG in the in-page viewer or refresh manually. Each request
checks active super-admin access, recorder type, current profile revision, approved
management IP and fresh advertised stream list. No images are saved and no new
permissions, worker, scheduler, MediaMTX stream or device writes are needed.
Unsupported firmware, access denied or unavailable JPEG results in an error,
not a fallback to an arbitrary channel or direct camera request.

Protocol reference: Hikvision third-party integration webinar, Common ISAPI URL
(NVR IP-channel capture), https://www.hikvision.com/content/dam/hikvision/vn/webinar/Thang3_Hikvision_Tich_Hop_He_Thong_Overview-of-3rd-Party-Integration.pdf .
Verify the exact model/firmware on an authorized physical NVR before relying on snapshot support.

### NVR channel inventory reconciliation

In NVR Center > Detail, a fresh successful inspection is compared with the current
CMDB IPv4 assignments (legacy device IP and all interfaces). One matching camera
is only an IP-based candidate, not confirmed identity. Unassigned IPs, repeated
IPs within the same recorder, multiple assigned devices, non-camera devices and
missing IPs are shown separately. The same device assigned through legacy and
interface records is counted once. An internal PoE network or overlapping subnets
can reuse an IP, so validate the physical camera before editing inventory.
Failed, disabled or stale recorder observations are not reconciled.

**Ekspor kanal XLSX** downloads the fresh channel IP reconciliation with the
recorder inspection time; the existing NVR health export remains unchanged.
Neither action contacts cameras or recorders, changes CMDB, stores new credentials,
or needs a migration, worker or scheduler.

### NVR recording reliability (manual, read-only)

In NVR Center choose **Audit rekaman**, an explicitly advertised main stream and
the preceding 24 hours, 7 days or 30 days. The search uses the fixed ISAPI
metadata endpoint POST /ISAPI/ContentMgmt/search (a query, not a device write)
with UTC timestamps, a unique search ID and at most three pages of 100 matches.
It uses the existing Digest, IP allowlist, TLS, timeout and XML safety controls;
only one recording search per NVR runs concurrently. No camera IP or playback
URI is contacted and no video, raw XML or credentials are retained. No automatic
network scan, storage migration or worker is added.

The result shows the union of overlapping indexed time spans clipped to the
selected window, coverage, oldest and latest observed indexed times, and the
age of the oldest observation (bounded by that window). A complete index search
can report periods of at least 60 seconds without returned segments, including
the window edges. Explicit NO MATCHES is distinct from malformed/unsupported
responses. MORE at the page limit or repeated pages means partial evidence:
coverage is a lower bound and no gap count is assigned. Denied, invalid or
unsupported responses are not interpreted as missing footage. The current
administrator and advertised stream/profile revision are revalidated before each
query and before showing the result. Reports are transient, with XLSX export
and an activity log entry; existing periodic health checks remain unchanged.

Index completeness does not verify playback, actual retention, clock accuracy or
whether a gap is abnormal (motion/schedule may explain it). Use a trusted server
clock, confirm NVR time and validate the exact firmware on an authorized device.
Protocol reference: Hikvision, How to search and download the video file via
ISAPI, Content Management Search service:
https://www.hikvisioneurope.com/eu/portal/portal/Technology%20Partner%20Program/03-How%20to/How%20to%20search%20and%20download%20the%20video%20file%20from%20NVR%20via%20ISAPI.pdf .

## Diagnostics

- ISAPI timeout: verify server routing/VLAN, port, camera ISAPI service, Digest auth.
- Test Connection OK but Live View fails: verify RTSP is enabled, credentials, channel, TCP access, codec and MediaMTX.
- Gateway unavailable: check local service, listeners, and config API, without exposing source URLs or secrets.
- If replacing an existing camera or changing IP/profile, stop old playback; restart Live View to prepare the current source. Browser URLs from the old profile/IP are invalidated.
