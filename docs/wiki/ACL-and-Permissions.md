# ACL and Permissions Model

FileRise uses per-folder ACLs that are enforced consistently across the web UI, API, and WebDAV.

---

## Roles and scopes

- **Admin**: full access and configuration rights.
- **Standard user**: access is governed by per-folder ACLs and user flags.

User flags used by the app:

- **Read-only**: blocks write actions (upload/edit/rename/delete/move/copy).
- **Disable upload**: blocks uploads but can still allow non-upload actions depending on ACLs.

---

## Folder ACLs

Per-folder ACLs control what a user can do inside each folder. The UI exposes common capabilities such as:

- View (own/all)
- Upload
- Create
- Edit
- Rename
- Move / Copy
- Delete
- Extract
- Share

Folder ACLs are inherited by default. Admins can override or disable inheritance as needed.

The storage-root sentinel is the exact lowercase value `root`. Folder names are case-sensitive ACL identities, so `ROOT`, `Root`, and other case variants are ordinary folders with their own ACLs and metadata. API clients and integrations must use lowercase `root` when they mean the storage root.

---

## Permission details (Folder Access UI behavior)

These notes describe what the **Folder Access** screen enforces today.

### Quick rules

- **Manage (Owner)** is the umbrella grant. It auto-enables View (all), file-level actions, and Share, and is required for subfolders and moves.
- **Create File / Upload / Edit / Rename / Copy / Delete / Extract** are individual file actions. The UI gates each one on its own toggle.
- **Edit** authorizes changing file contents in the folder regardless of who uploaded the file. File ownership does not replace the Edit requirement.
- **Write** is a shortcut checkbox: it toggles the file-level actions as a group. If any file action is on, Write shows as checked. It does **not** grant extra capabilities beyond those toggles in the UI.
- **Share File** auto-enables View (own). **Share Folder** auto-enables Manage + View (all) and won’t stay on without them.

### Action map (UI gating)

| UI action | Requires | Notes |
|-----------|----------|-------|
| View (all) | View (all) | View (own) is disabled when full view is on. |
| View (own) | View (own) | Upload also auto-enables this if no view is set. |
| Create file | Create File or Manage | If Create File is off, the New button is disabled. |
| Upload file | Upload or Manage | |
| Edit file | Edit or Manage | Applies to file contents regardless of uploader. |
| Rename file | Rename or Manage | |
| Copy file | Copy or Manage | |
| Delete file | Delete or Manage | |
| Extract archive | View own/all on the archive plus Extract or Manage | Source-file visibility is checked before extraction. With View own alone, each required archive volume must belong to the user. External extraction tools may need temporary space for a copy of the archive. Extract is checked in each destination folder. Replacing a file also requires Edit or Manage; creating subfolders requires Manage/Owner on the destination parent. Existing uploader metadata is preserved. |
| Create folder | Manage | Subfolders require Manage/Owner. |
| Move (files/folders) | Manage | Owner on an ancestor also qualifies. |
| Share file | Share File | Also sets Share (server side). |
| Share folder | Share Folder + Manage + View (all) | UI enforces this combination. |

Folder-link creation also enforces full-view/folder-sharing authority on the server. Public folder browsing, downloads and uploads remain limited by the creator's current destination-folder permissions; the ownership-bypass setting does not expand that access.

Notes:

- Account-level flags (Read-only / Disable upload) and source read-only still apply even if ACLs allow an action.
- **Bypass file ownership checks** only relaxes operations that apply a separate ownership restriction after the required folder capability is established. For file reads, View (all), View (own), or folder/ancestor ownership is still required; with View (own), the flag skips the uploader check. It never grants access to an otherwise inaccessible folder and is not required when the folder's Edit capability authorizes a content edit.
- Replacing an existing filename through an upload is treated as an upload collision and retains its separate ownership protection.
- For archive downloads containing filenames with double quotes, choose ZIP. The 7z format option requires names without double quotes.

---

## WebDAV behavior

WebDAV uses the same ACLs as the UI. If a user cannot perform an action in the UI, the same action is blocked over WebDAV.

---

## Shares and encrypted folders

- Share links respect ACLs.
- Encrypted-at-rest folders disable WebDAV, sharing, ZIP create/extract, and ONLYOFFICE by design.

---

## Pro groups

In Pro, user groups can be granted folder ACLs. Group permissions are additive and do not reduce existing user access.

If OIDC group mapping is enabled, group membership can be synced automatically from your IdP.

---

## Tips

- Start with a narrow ACL set and add capabilities as needed.
- For help debugging access, confirm folder inheritance and any user flags first.
