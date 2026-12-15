# CIFS/SMB share setup + metadata scan

This guide covers mounting an SMB/CIFS share on the host and using FileRise's metadata scanner.

---

## 1) Mount the CIFS share on the host

```bash
sudo mkdir -p /mnt/filerise_share
sudo mount -t cifs //your-server/share /mnt/filerise_share \
  -o username=youruser,password=yourpass,uid=33,gid=33
```

- `uid`/`gid` should match the `www-data` user inside the container.
- If you use `PUID`/`PGID` in Docker, align these values with the host mount.

---

## 2) Bind the share into FileRise

```yaml
services:
  filerise:
    image: error311/filerise-docker:latest
    volumes:
      - /mnt/filerise_share:/var/www/uploads
    environment:
      SCAN_ON_START: "true"
      CHOWN_ON_START: "true"
      PUID: "33"
      PGID: "33"
```

> Tip: Avoid mounting the root of a huge share. Use a dedicated subfolder instead.

---

## 3) What SCAN_ON_START does

When `SCAN_ON_START=true`, FileRise runs:

```
/var/www/scripts/scan_uploads.php
```

This adds or repairs records in `/var/www/metadata` for existing files. Physical files may already
appear in the UI before a scan, but metadata is used for uploader/ownership information and other
file operations.

You can also run it manually:

```bash
docker exec -it <container> php /var/www/scripts/scan_uploads.php
```

---

## Notes

- `SCAN_ON_START` is intended for first run or occasional rescan.
- It runs once when the container starts; it is not a periodic scanner or filesystem watcher.
- Creating a file share for an otherwise authorized file can initialize that file's missing metadata
  on demand. A full scan remains useful after bulk imports or restores.
- Once permissions are correct, set `CHOWN_ON_START=false` for faster startups.
