# Security Policy

## Supported Versions

FileRise provides security fixes only for the **latest minor release line**. If you run an older version, upgrade to the [latest release](https://github.com/error311/FileRise/releases/latest).

## Reporting a Vulnerability

**FileRise accepts vulnerability reports only through GitHub.** Please [submit a private vulnerability report](https://github.com/error311/FileRise/security/advisories/new) and keep follow-up discussions in that report.

We no longer accept reports by email. If you previously emailed a report and haven’t received a response, please resubmit it through GitHub. Please avoid public issues and discussions for vulnerability reports.

### What to include

- The FileRise version, installation method, affected feature and any relevant settings.
- The account permissions needed, what you expected and what happened.
- Steps to reproduce the issue on a test installation you control.
- Any relevant logs or screenshots. Remove passwords, tokens and personal data before sharing.

### Permission-model clarification

**Folder Edit** allows a user to change an existing file's contents regardless of who uploaded it. This applies to WebDAV and the web interface. The original uploader remains recorded. Uploading a replacement file has a separate ownership check.

If your report concerns access control, describe which permission or folder boundary the operation crossed. See the [folder permissions guide](docs/wiki/ACL-and-Permissions.md) for details.

## Coordinated Disclosure

FileRise is maintained by one person. Response and fix times vary with the number of reports, the severity of the issue and the work needed to verify and test a fix. I prioritize reports that pose the greatest risk to users and share updates in the private GitHub report.

Please keep the details private while we work on a fix. If you have a planned disclosure date, include it in your report so we can agree on timing.

When appropriate, I publish a GitHub Security Advisory and request a CVE. I aim to notify you before publication and credit you unless you prefer to remain anonymous.

## Safe-Harbor / Rules of Engagement

We support good-faith research. Please:

- Avoid privacy violations, data exfiltration, and service disruption (no DoS, spam, or brute-forcing)
- Don’t access other users’ data beyond what’s necessary to demonstrate the issue
- Don’t run automated scans against production installs you don’t own
- Follow applicable laws and make a good-faith effort to respect data and availability

If you follow these guidelines, we won’t pursue or support legal action.

## Security updates and advisories

See [FileRise security advisories](https://github.com/error311/FileRise/security/advisories) for published reports, affected versions, fixes and reporter credits.

For PHP runtime updates, including PHP2Shell, see the [upgrade guide](docs/wiki/Upgrade-and-Migration.md#php-runtime-security-updates). Docker users must recreate the container from an updated image to apply runtime fixes.

Thanks to **[@kiwi865](https://github.com/kiwi865)**, **[@ByteTyson](https://github.com/ByteTyson)**, **[@x0root](https://github.com/x0root)**, **n0rv-TvT**, **kq5y**, and **bg0d-glitch** for responsible disclosure of issues.
