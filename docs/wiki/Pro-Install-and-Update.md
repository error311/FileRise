# Pro install and update

FileRise Pro can be installed or updated from the UI or manually. Add and save your license first.

## Before you start

- Have your Pro license key (FRP1...).
- In FileRise: Admin -> FileRise Pro -> paste license -> Save license.
- Backup `config/`, `users/`, `metadata/` (and `uploads/` if it stores file data).

## Install or update from the UI

1. Go to Admin -> FileRise Pro.
2. Paste your license key and click Save license (if not already saved).
3. Use the one-click download to fetch the latest Pro bundle (uses your saved license key).
4. Click Install bundle.
5. Refresh the Pro panel and confirm Status: Active.
6. Outbound access to `filerise.net` is required for the one-click download.

### Manual upload (UI)

1. Download the Pro bundle ZIP.
2. Upload the ZIP in the Pro bundle section.
3. Click Install bundle.
4. Refresh the Pro panel and confirm Status: Active.

### Supported bundle archives

The application installer accepts the original official **Pro 1.10.0 ZIP**. Both manual uploads and one-click downloads are checked against the archive fingerprint included in FileRise core before any files are installed. Keep the ZIP as downloaded from `filerise.net`; extracting and repacking it changes its fingerprint.

An unrecognized archive is rejected without changing the installed Pro files. Older or future bundle archives need explicit support in core before they can be installed through the application. Update core before installing a newer Pro release.

### Startup verification and recovery

Starting with core 3.54.0, FileRise checks the top-level PHP files and Composer startup files against the official Pro 1.10.0 release before loading Pro. This includes manual installations and custom bundle directories. Unmodified official 1.10.0 installations need no migration.

If verification fails, Pro stays inactive and core remains available. Back up the bundle and data, then sign in as the registered administrator and upload the original 1.10.0 ZIP under Admin → FileRise Pro. Refresh the panel after installation. Keep the existing license, groups, portals, sources and audit data. If you find unexpected code changes, investigate their cause before resuming service.

## Manual install or update

1. Confirm your license is saved in Admin -> FileRise Pro (or add `users/proLicense.json`).
2. Copy the contents of `src/pro/` from the original ZIP into `users/pro/` or the configured `FR_PRO_BUNDLE_DIR`. Include `vendor/` and preserve the original file contents.
3. Ensure the web server can read the Pro files.
4. Refresh the Pro panel and confirm Status: Active.

## Common issues

- Pro inactive: verify the license is saved and the Pro bundle is installed.
- Updates expired: your current Pro bundle still works; renew to download newer bundles.
- Missing files: confirm `users/pro/` exists and permissions are correct.

## Related

- /docs/?page=pro-license-activation
- /docs/?page=upgrade-and-migration
- /docs/?page=backup-and-restore
