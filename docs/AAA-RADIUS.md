# AAA & RADIUS Management — Phase 1

**Konfigurasi operasional UI:** Administrator → Pengaturan menyimpan override database untuk pengaturan yang didukung (lihat [CONFIGURATION.md](CONFIGURATION.md)). Nilai environment di bawah menjadi default dan pembatasan keamanan server; endpoint, CA, izin write, kredensial dan aturan keamanan tetap tidak dapat dilewati dari UI.


This feature adds three separate inventory modes in one Filament menu: MikroTik Local, MikroTik User Manager and FreeRADIUS. For separately enabled provisioning see [AAA-MIKROTIK-LOCAL.md](AAA-MIKROTIK-LOCAL.md), [AAA-USER-MANAGER.md](AAA-USER-MANAGER.md) and [AAA-FREERADIUS.md](AAA-FREERADIUS.md). Inventory is disabled by default and never modifies existing Hotspot or NAC EAP-TLS code, RouterOS configurations, RADIUS authentication, or network users. Separately enabled provisioning can change supported account metadata. This application is not a RADIUS server or an authentication test.

## Prepare

- Back up the application database and APP_KEY, deploy, migrate.
- Set AAA_ENABLED=true explicitly after configuring an operator-owned endpoint registry. No endpoint URL or DSN can be entered directly by a browser user. Only active super_admin accounts can access AAA.
- For RouterOS v7 use www-ssl and a certificate trusted by the PHP worker; dedicate a read-only account with read/rest-api permissions only (verify exact RouterOS policies), no write/sensitive/admin access. Restrict service/network access to the worker. User Manager needs its RouterOS v7 package. The same endpoint alias can have a separate connection for Local and User Manager.
- For FreeRADIUS use the standard MySQL/MariaDB SQL schema (radcheck, radreply, radusergroup, radgroupcheck, radgroupreply). Use a dedicated SELECT-only account, preferably column-level SELECT grants on username/groupname columns only; do not grant access to value, secret or credentials, and do not point at the application DB user. Local Unix socket or TCP with trusted CA and verified TLS. PostgreSQL, LDAP, file users and other schema variants are not supported in this phase.
- Endpoint registry is trusted deployment configuration, not a user-editable network allowlist. Protect environment configuration and restrict server egress to managed endpoints. DNS/certificate/OS trust is administered outside the app.
- Examples (replace with real approved endpoints; no credentials in JSON):

    AAA_ENABLED=false
    AAA_ENDPOINTS_JSON='{"router-main":{"type":"routeros","url":"https://router.example.internal","ca":"/etc/ssl/certs/network-ca.pem"},"radius-local":{"type":"freeradius","database":"radius","socket":"/run/mysqld/mysqld.sock"},"radius-remote":{"type":"freeradius","host":"radius-db.example.internal","port":3306,"database":"radius","ca":"/etc/ssl/certs/radius-ca.pem"}}'

If using system trust for RouterOS, omit ca. Use exact certificate hostnames; no insecure verification fallback. For SQL remote, CA is mandatory and TLS cipher is checked. The service account password is encrypted with APP_KEY in aaa_backends and not returned to forms or stored in job payload/history. Use APP_DEBUG=false and zend.exception_ignore_args=On; do not log raw request/response bodies.

## FreeRADIUS accounting (Phase 5)

Add `"accounting": true` to a FreeRADIUS endpoint in `AAA_ENDPOINTS_JSON` to include accounting in the same Test & Refresh run. The option defaults to off. It uses the existing SELECT-only connection and requires column access on the standard FreeRADIUS 3.x MySQL/MariaDB `radacct` table for `radacctid`, `username`, `acctstoptime`, `acctupdatetime`, and `groupname` when present.

Use the **Terbuka menurut accounting** category on the FreeRADIUS page. A row is open when `acctstoptime` is NULL. A missing Stop record can leave a stale entry, so the snapshot does not establish current online status. The last accounting update uses the source database's time and may be blank. Only the username, optional group, last update, and a hash of the database row ID are stored. Over 5,000 open rows, unsupported required columns, or an incomplete read fail the entire refresh and retain the previous snapshot. Removing the opt-in hides its accounting rows. The next successful refresh replaces them with the ordinary inventory.

## MikroTik Local session snapshots

Add `"sessions": true` to a RouterOS endpoint in `AAA_ENDPOINTS_JSON` to include HotSpot and PPP sessions in MikroTik Local **Test & Refresh**. The option defaults to off. Use **Sesi HotSpot** or **Sesi PPP** in the existing category filter. **Terhubung saat snapshot** means the router reported a connection when the dataset was read. The rows are read-only and carry only the username, a hash of the RouterOS row ID, and snapshot metadata.

Both active lists must be readable. Unsupported paths, malformed rows, incomplete reads, or more than the configured limit (default 5,000 rows or 4 MiB) per list fail the entire refresh and retain the previous snapshot. Removing the opt-in hides its session rows immediately. The next successful refresh removes them from the stored snapshot.

## MikroTik User Manager accounting snapshots

Add `"user_manager_sessions": true` to a RouterOS endpoint to enable the **Sesi User Manager** category in User Manager **Test & Refresh**. This defaults to off and is independent of the Local `"sessions": true` option, including when both modes share an endpoint alias. **Aktif menurut accounting saat snapshot** means User Manager accounting reported the session as active when read. Missing or delayed NAS accounting updates can leave stale rows, so the snapshot cannot establish live connectivity. The rows have no actions and store only the username, a hash of the RouterOS row ID, and snapshot metadata.

The reader uses `GET /rest/user-manager/session?active=true&.proplist=.id,user,active` exclusively for this dataset. It accepts only `true`, `"true"`, or `"yes"` as the returned `active` value. Missing or invalid values, a rejected filter, malformed or incomplete responses, and replies over 5,000 rows or 4 MiB fail the entire refresh and retain the previous snapshot. The reader never retries without the filter. Removing the option hides the session rows immediately, and the next successful refresh removes them from storage.

Keep the option off for User Manager until the target RouterOS firmware and User Manager package pass staging verification with the dedicated read account. Use known active and inactive test sessions to confirm the GET returns every expected active row with `.id`, `user`, and an accepted `active` value and excludes inactive rows. Also verify an empty list when no sessions are active.

The RouterOS REST guide documents exact GET query filters. The User Manager guide shows `/user-manager/session/print where active` and the `user` field. The exact REST request still needs device verification. [RouterOS REST guide](https://manual.mikrotik.com/docs/developer-guides/rest-api/), [User Manager guide](https://manual.mikrotik.com/docs/wireless/wifi/configuring-enterprise-and-mac-authentication/)

## Operate

1. Apply migrations, clear config cache, start a dedicated supervised AAA worker as the normal application OS user:

    /www/server/php/82/bin/php artisan queue:work aaa --queue=aaa --sleep=2 --tries=3 --timeout=200

   Queue retry_after=240; job timeout=180. Only pre-claim lock contention releases a delivery (15 seconds, maximum three attempts); claimed runs are never repeated. Editing a backend cancels its queued refresh. Use a shared atomic cache lock backend across web/worker processes. Existing queues are unchanged.

2. In AAA & RADIUS > Backend Connections add an endpoint, choose mode, optionally link to CMDB device, enter dedicated account credentials, enable and save.
3. Click Test & Refresh. This checks that all required inventory datasets are readable. It is not a RADIUS Access-Request and does not authenticate a network user.
4. View the separate inventory mode pages. Local mode covers Hotspot users/profiles, PPP secrets/profiles (only names, NOT secret values), system users/groups. User Manager covers users/groups/profiles/limitations/user-profile assignments. FreeRADIUS covers distinct usernames/groups/memberships; SQL users' enablement and effective policy are unknown in the read-only inventory. With separately enabled provisioning, the Edit modal reads live supported account/group metadata.
5. Refresh History shows status and safe error messages. Failed/incomplete reads retain the previous snapshot, not an empty replacement. The UI marks old/failed/disabled snapshots as needing refresh. Re-run manually when a worker fails or the endpoint changes. Optionally enable **Refresh otomatis** in Backend Connections (off by default). The existing scheduler checks every five minutes and queues due refreshes at most once per 30 minutes per unchanged backend profile, including after failures. Up to ten due backends are queued per tick. Manual refresh remains available; a recent manual refresh postpones the next scheduled one. The administrator who saves the enabled toggle is recorded as the approving account; refresh stops if that account loses AAA access, the backend is disabled, or the module is disabled. Re-enable explicitly to renew approval. Editing the backend cancels queued runs as before. History identifies Manual or Terjadwal and the approving operator. No additional worker or cron entry is needed. Scheduled refresh uses the same read-only reader, endpoint allowlist, credential, lock, revision/digest and active-change checks; it never initiates provisioning.
6. Test each real firmware/backend independently before operational use. A 404/unsupported dataset makes the whole refresh fail safely; no automatic skip. Per-dataset defaults: 5,000 rows and a 4 MiB RouterOS body, configurable using AAA_INVENTORY_MAX_ROWS and AAA_INVENTORY_MAX_MIB. Larger installations need a subsequent pagination/streaming design. All records are metadata only; do not expose inventory pages to ordinary network users.

## References

- https://help.mikrotik.com/docs/spaces/ROS/pages/47579162/REST+API
- https://manual.mikrotik.com/docs/cli-reference/user-manager/user/
- https://manual.mikrotik.com/docs/wireless/wifi/configuring-enterprise-and-mac-authentication/
- https://www.freeradius.org/documentation/freeradius-server/4.0.0/howto/modules/sql/index.html

## Roadmap / acceptance

Phase 1: endpoint registry, encrypted connection profiles, manual queued read-only inventory, history. Verify UI, access controls, RouterOS v7 REST and real SQL TLS/socket. Phase 2: controlled provisioning per backend, password reset, capability mapping and safe System User isolation. Phase 3: unified identities/assignments, migration preview, reconciliation and rollback. Never automatically switch a router to RADIUS or remove its local emergency account.

## Excel (XLSX)

See [AAA-XLSX.md](AAA-XLSX.md) for filtered export, mode-specific templates and guarded imports across all three modes.
