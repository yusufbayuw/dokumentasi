# FreeRADIUS user and group management

**Konfigurasi operasional UI:** Administrator → Pengaturan menyimpan override database untuk pengaturan yang didukung (lihat [CONFIGURATION.md](CONFIGURATION.md)). Nilai environment di bawah menjadi default dan pembatasan keamanan server; endpoint, CA, izin write, kredensial dan aturan keamanan tetap tidak dapat dilewati dari UI.


The existing **AAA & RADIUS → FreeRADIUS** page is read-only by default. Existing users, groups, memberships and optional accounting snapshots remain available without provisioning. Only active super administrators can use the module. No additional menu, roles, application migrations, credentials store, or workers are required.

## Enable a single backend

1. Deploy and back up the application and RADIUS databases. Use an isolated staging database first. The standard FreeRADIUS 3.x MySQL/MariaDB tables must use InnoDB. Do not enable writes on a database that authenticates router administrators, emergency accounts, other privileged systems, or imported complex policies. `network_only` is the operator's attestation, not an automated inspection.
2. Keep the existing read-only service account and approved endpoint registry. TCP must use verified TLS (CA and hostname); a Unix socket is supported for local deployments. Do not open MySQL publicly. Set:

   ```ini
   AAA_ENABLED=true
   AAA_FREERADIUS_WRITE_ENABLED=true
   AAA_ENDPOINTS_JSON='{"radius-local":{"type":"freeradius","database":"radius","socket":"/run/mysqld/mysqld.sock","write":true,"network_only":true}}'
   ```

   Preserve all existing endpoint entries. To also write to the shared standalone manager's existing `manager_audit` table, add `"manager_audit":true` to that endpoint. If enabled, its audit insert is part of the same SQL transaction; the table must be InnoDB and compatible. Otherwise local activity logs are used. No remote tables are created or altered by this app.
3. Create a separate, restricted writer database account. Grant SELECT and only the necessary INSERT/UPDATE/DELETE on the five supported tables; no global privileges, DDL, GRANT OPTION, administrative/root credentials, or write access to radacct. In detail, the writer needs SELECT on radcheck, radreply, radusergroup, radgroupcheck and radgroupreply; INSERT/UPDATE/DELETE on radcheck and radgroupreply; INSERT/DELETE on radusergroup. The writer may have INSERT on manager_audit if that option is enabled. The existing reader still needs only its previously documented identity/accounting SELECT grants. Use the server's private network/verified TLS and restrict the source. Use APP_DEBUG=false, disable request/body/SQL-binding logging and set zend.exception_ignore_args=On.
4. Clear configuration cache. In **Backend Connections**, select the configured FreeRADIUS backend, choose **Akun Layanan Write**, enter the separate writer credentials, enable and save. Click **Test & Refresh**. The read-only test checks inventory access; it does not prove writer privileges or user authentication. Verify a disposable create/edit/delete in staging before granting production access.
5. Open **FreeRADIUS**, use **Tambah User** or **Tambah Grup**, or the row action menu. The edit dialog displays live supported metadata, not the stored password. The new user is disabled by default; the **Aktif** switch in Edit handles suspend/resume. Reset Password is separate. Hapus is available only for supported disabled accounts or groups with no members (validated again at submit). The snapshot refresh is queued automatically after a committed write. If the queue fails, use Test & Refresh. Existing auto-refresh remains unchanged.

## Boundaries

- User: exactly one `Cleartext-Password :=` check row, optionally one `Auth-Type := Reject` row, zero or one priority-1 membership, no individual reply attributes. The password is write-only in this application; network credentials are stored in the format required by the FreeRADIUS SQL authenticator. Protect the database and backups. Only manage simple, dedicated network subscriber accounts.
- Group: exactly one `Mikrotik-Rate-Limit := <upload>M/<download>M` and optionally `Session-Timeout :=`; no custom check rules or arbitrary reply attributes. Updating a shared group affects all its members. More complex accounts/groups, duplicate rows, multi-group memberships, protected names, service accounts and case collisions are not changed. Do not reuse names for unrelated users. No renaming, voucher generation, NAS/client secrets, arbitrary attribute editor, session disconnect, EAP/PKI changes or accounting deletion.
- Writes are synchronous SQL transactions using the existing per-backend application lock and the database-server advisory lock `radius_manager_crud`, shared with the standalone Radius manager. Cooperating writers must use that lock; direct database edits or other managers that bypass it must not run concurrently. A database connection/commit failure may leave an uncertain outcome: verify inventory and the server before retrying. No automatic mutation replay. Local activity logs record request/commit/rejection metadata (not passwords). An optional shared audit is atomic with the write.
- Read-only inventory is a snapshot, not effective RADIUS policy. An open accounting row is not proof of a current live session. Suspend/delete affects later authentication and does not automatically disconnect an already-authenticated client. Validate real authentication and NAS enforcement in staging; rate/session limits depend on the NAS and FreeRADIUS configuration.
- To roll back access, turn off `AAA_FREERADIUS_WRITE_ENABLED` or remove the endpoint's write opt-in; clear config cache. This does not revert already committed changes. Use backups and approved operational procedures for data recovery.

## Testing

The normal test suite uses isolated SQLite fixtures for SQL shape/lifecycle tests and covers Filament action visibility and roles. The SQL lifecycle suite can additionally run against an **explicitly disposable** local MariaDB database named radius_crud_test via AAA_TEST_SQL_SOCKET and AAA_TEST_SQL_PASSWORD (it creates and drops its fixture tables; never use a production database).
