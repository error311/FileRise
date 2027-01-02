<?php

namespace FileRise\Domain;

use FileRise\Support\ACL;
use FileRise\Support\AuditHook;
use FileRise\Support\CryptoAtRest;
use FileRise\Support\EventBus;
use FileRise\Support\FS;
use FileRise\Support\LogicalPathPolicy;
use FileRise\Support\MetadataPath;
use FileRise\Support\UploadNamePolicy;
use FileRise\Support\WorkerLauncher;
use FileRise\Storage\StorageAdapterInterface;
use FileRise\Storage\SourceContext;
use FileRise\Storage\StorageRegistry;
use FileRise\Domain\AdminModel;
use FileRise\Domain\FolderCrypto;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

// src/models/UploadModel.php

require_once PROJECT_ROOT . '/config/config.php';
require_once PROJECT_ROOT . '/src/lib/ACL.php';
require_once PROJECT_ROOT . '/src/lib/CryptoAtRest.php';
require_once PROJECT_ROOT . '/src/lib/AuditHook.php';
require_once PROJECT_ROOT . '/src/lib/StorageRegistry.php';
require_once PROJECT_ROOT . '/src/lib/SourceContext.php';

class UploadModel
{
    /**
     * Log file for virus detections (JSONL; one JSON record per line).
     */
    private const VIRUS_LOG_MAX_BYTES  = 5242880; // 5 MB soft rotation
    private const RESUMABLE_INDEX_FILE = 'resumable_pending.json';
    private const RESUMABLE_SWEEP_INTERVAL = 1800;
    private const RESUMABLE_INDEX_UPDATE_MIN = 120;

    private static function uploadRoot(): string
    {
        if (class_exists('SourceContext')) {
            return SourceContext::uploadRoot();
        }
        return rtrim((string)UPLOAD_DIR, '/\\') . DIRECTORY_SEPARATOR;
    }

    private static function metaRoot(): string
    {
        if (class_exists('SourceContext')) {
            SourceContext::ensureMetaDir();
            return SourceContext::metaRoot();
        }
        return rtrim((string)META_DIR, '/\\') . DIRECTORY_SEPARATOR;
    }

    private static function isLocalSourceType(): bool
    {
        if (!class_exists('SourceContext')) {
            return true;
        }
        $src = SourceContext::getActiveSource();
        $type = strtolower((string)($src['type'] ?? 'local'));
        return $type === '' || $type === 'local';
    }

    private static function stagingRoot(bool $isLocal): string
    {
        if ($isLocal) {
            return self::uploadRoot();
        }
        $base = rtrim(self::metaRoot(), '/\\') . DIRECTORY_SEPARATOR . 'uploadtmp' . DIRECTORY_SEPARATOR;
        if (!is_dir($base)) {
            @mkdir($base, 0775, true);
        }
        return $base;
    }

    private static function resumableTtlSeconds(): int
    {
        $hours = null;
        $env = getenv('FR_RESUMABLE_TTL_HOURS');
        if ($env !== false && trim((string)$env) !== '') {
            $hours = (float)$env;
        } elseif (defined('FR_RESUMABLE_TTL_HOURS')) {
            $hours = (float)FR_RESUMABLE_TTL_HOURS;
        } elseif (class_exists(AdminModel::class)) {
            $cfg = AdminModel::getConfig();
            if (is_array($cfg) && !isset($cfg['error'])) {
                $raw = $cfg['uploads']['resumableTtlHours'] ?? null;
                if (is_numeric($raw)) {
                    $hours = (float)$raw;
                }
            }
        }

        if ($hours === null || $hours <= 0) {
            $hours = 6.0;
        }

        $hours = max(0.5, min(168, $hours));

        return (int)round($hours * 3600);
    }

    private static function resumableIndexPath(): string
    {
        $base = rtrim(self::metaRoot(), '/\\') . DIRECTORY_SEPARATOR;
        if (!is_dir($base)) {
            @mkdir($base, 0775, true);
        }
        return $base . self::RESUMABLE_INDEX_FILE;
    }

    private static function resumableFolderKey(string $folderSan): string
    {
        $folderSan = trim(str_replace('\\', '/', $folderSan), '/');
        if ($folderSan === '' || $folderSan === 'root') {
            return 'root';
        }
        return $folderSan;
    }

    private static function normalizeResumableIdentifier($identifier): ?string
    {
        $identifier = trim((string)$identifier);
        if ($identifier === '') {
            return null;
        }
        if (strlen($identifier) > 512) {
            return null;
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $identifier)) {
            return null;
        }
        return $identifier;
    }

    private static function resumableTempFolderName($identifier, ?string $uploadOwner = null): ?string
    {
        $normalized = self::normalizeResumableIdentifier($identifier);
        if ($normalized === null) {
            return null;
        }
        // Account scope is supplied by the authenticated controller, never by request fields.
        // Keep anonymous shared uploads in their existing visitor-token namespace.
        if ($uploadOwner !== null) {
            if ($uploadOwner === '') {
                return null;
            }
            $normalized = serialize(['authenticated', $uploadOwner, SourceContext::getActiveId(), $normalized]);
        }
        return 'resumable_' . hash('sha256', $normalized);
    }

    private static function resumableTempDir(string $baseUploadDir, $identifier, ?string $uploadOwner = null): ?string
    {
        $folderName = self::resumableTempFolderName($identifier, $uploadOwner);
        if ($folderName === null) {
            return null;
        }
        return rtrim($baseUploadDir, '/\\') . DIRECTORY_SEPARATOR . $folderName . DIRECTORY_SEPARATOR;
    }

    private static function measuredFileSize(string $path): ?int
    {
        clearstatcache(true, $path);
        $size = @filesize($path);
        return $size === false ? null : max(0, (int)$size);
    }

    private static function resumableStagedSize(string $tempDir, int $replacedChunk): ?int
    {
        $items = @scandir($tempDir);
        if ($items === false) {
            return null;
        }

        $total = 0;
        foreach ($items as $item) {
            if (!preg_match('/^[1-9][0-9]*$/', (string)$item) || (int)$item === $replacedChunk) {
                continue;
            }
            if (is_link($tempDir . $item)) {
                return null;
            }
            $size = self::measuredFileSize($tempDir . $item);
            if ($size === null || $total > PHP_INT_MAX - $size) {
                return null;
            }
            $total += $size;
        }
        return $total;
    }

    private static function resumableSizeError(
        int $measuredBytes,
        int $declaredBytes,
        int $maxBytes,
        bool $complete
    ): ?string {
        if ($declaredBytes <= 0) {
            return 'Invalid total upload size.';
        }
        if ($measuredBytes > $declaredBytes || ($maxBytes > 0 && $measuredBytes > $maxBytes)) {
            return 'File size exceeds allowed limit.';
        }
        if ($complete && $measuredBytes !== $declaredBytes) {
            return 'Uploaded file size does not match declared size.';
        }
        return null;
    }

    private static function bindResumableMetadata(
        string $tempDir,
        array $metadata,
        int $chunkNumber,
        bool $requireFirstChunk = true
    ): ?string {
        $lock = @fopen($tempDir . '.upload.lock', 'c+');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            return 'Unable to verify upload session.';
        }

        $metadataPath = $tempDir . '.upload.json';
        $error = null;
        if (is_file($metadataPath)) {
            $stored = json_decode((string)@file_get_contents($metadataPath), true);
            if (!is_array($stored) || $stored !== $metadata) {
                $error = 'Upload session does not match the initial chunk.';
            }
        } elseif ($requireFirstChunk && $chunkNumber !== 1) {
            $error = 'Upload session must start with the first chunk.';
        } else {
            $encoded = json_encode($metadata, JSON_UNESCAPED_SLASHES);
            if (!is_string($encoded) || @file_put_contents($metadataPath, $encoded, LOCK_EX) === false) {
                $error = 'Unable to initialize upload session.';
            }
        }

        flock($lock, LOCK_UN);
        fclose($lock);
        return $error;
    }

    private static function resumableChunkContentError(string $existingPath, string $incomingPath): ?string
    {
        if (!is_file($existingPath)) {
            return null;
        }
        $existingHash = @hash_file('sha256', $existingPath);
        $incomingHash = @hash_file('sha256', $incomingPath);
        if (!is_string($existingHash) || !is_string($incomingHash)) {
            return 'Unable to verify upload chunk.';
        }
        return hash_equals($existingHash, $incomingHash)
            ? null
            : 'Upload chunk does not match the existing session data.';
    }

    private static function isPathWithinRoot(string $path, string $root): bool
    {
        $rootReal = realpath($root);
        $pathReal = realpath($path);
        if ($rootReal === false || $pathReal === false) {
            return false;
        }

        $rootNorm = rtrim(str_replace('\\', '/', $rootReal), '/') . '/';
        $pathNorm = rtrim(str_replace('\\', '/', $pathReal), '/') . '/';

        return strpos($pathNorm, $rootNorm) === 0;
    }

    private static function isTargetPathWithinDir(string $targetPath, string $targetDir): bool
    {
        if (is_link($targetPath)) {
            return false;
        }
        $dirReal = realpath($targetDir);
        $parentReal = realpath(dirname($targetPath));
        if ($dirReal === false || $parentReal === false) {
            return false;
        }

        $dirNorm = rtrim(str_replace('\\', '/', $dirReal), '/');
        $parentNorm = rtrim(str_replace('\\', '/', $parentReal), '/');

        return $parentNorm === $dirNorm;
    }

    private static function normalizeUploadFileName($value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }
        $fileName = urldecode((string)$value);
        if (!UploadNamePolicy::isAllowedForWrite($fileName)) {
            return null;
        }
        return $fileName;
    }

    private static function metadataFileForFolder(string $folder): string
    {
        $folder = ACL::normalizeFolder($folder);
        return MetadataPath::path(self::metaRoot(), $folder);
    }

    private static function loadFolderMetadata(string $folder): array
    {
        $path = self::metadataFileForFolder($folder);
        if (!is_file($path)) {
            return [];
        }
        $data = json_decode((string)file_get_contents($path), true);
        return is_array($data) ? $data : [];
    }

    private static function saveUploadMetadata(string $folder, array $uploads): bool
    {
        return MetadataPath::update(self::metadataFileForFolder($folder), static function (array &$records) use ($uploads): void {
            foreach ($uploads as $name => $upload) {
                if ($upload['overwrite'] && is_array($records[$name] ?? null)) {
                    $records[$name]['modified'] = $upload['date'];
                    $records[$name]['uploader'] = $upload['uploader'];
                } else {
                    $records[$name] = ['uploaded' => $upload['date'], 'uploader' => $upload['uploader']];
                }
            }
        });
    }

    private static function isPublicCreateOnlyUpload(array $post): bool
    {
        return ($post['_fr_authorized_create_only'] ?? null) === true;
    }

    private static function nearestExistingUploadFolder(string $folder): ?string
    {
        static $cache = [];

        $folder = ACL::normalizeFolder($folder);
        if (array_key_exists($folder, $cache)) {
            return $cache[$folder];
        }

        $storage = StorageRegistry::getAdapter();
        $candidate = $folder;

        while (true) {
            $folderSan = ($candidate === 'root') ? '' : $candidate;
            $storagePath = self::buildStorageDir($folderSan, '');

            try {
                if ($storage->isLocal()) {
                    $exists = is_dir($storagePath);
                } else {
                    $stat = $storage->stat($storagePath);
                    $exists = $stat && ($stat['type'] ?? '') === 'dir';
                }
            } catch (\Throwable $e) {
                return $cache[$folder] = null;
            }

            if ($exists) {
                return $cache[$folder] = $candidate;
            }
            if ($candidate === 'root') {
                return $cache[$folder] = null;
            }

            $separator = strrpos($candidate, '/');
            $candidate = ($separator === false) ? 'root' : substr($candidate, 0, $separator);
        }
    }

    /**
     * @return array{error:string,code:int}|null
     */
    private static function uploadFolderAuthorizationError(string $folder, array $post): ?array
    {
        if (ACL::isInternalFolder($folder)) {
            return ['error' => 'Reserved folder name.', 'code' => 403];
        }
        if (
            $folder !== 'root' && self::isLocalSourceType()
            && !FS::isLinkFreePath(self::uploadRoot(), self::buildStorageDir($folder, ''))
        ) {
            return ['error' => 'Invalid upload folder.', 'code' => 403];
        }

        if (self::isPublicCreateOnlyUpload($post)) {
            // Folder-share uploads can carry nested relative paths, including chunked uploads.
            // Other trusted public-upload callers (such as portals) retain their own policy.
            if (isset($post['_fr_shared_folder_record'])) {
                $record = $post['_fr_shared_folder_record'];
                $parent = self::nearestExistingUploadFolder($folder);
                if (
                    !is_array($record) || $parent === null
                    || !FolderModel::canAccessSharedFolder($record, $folder, true)
                    || !FolderModel::canAccessSharedFolder($record, $parent, true)
                ) {
                    return ['error' => 'Uploads are not permitted for this shared folder.', 'code' => 403];
                }
            }
            return null;
        }

        $username = (string)($_SESSION['username'] ?? '');
        if ($username === '' || empty($_SESSION['authenticated'])) {
            return ['error' => 'Forbidden: no upload access to destination folder.', 'code' => 403];
        }

        $perms = function_exists('loadUserPermissions') ? (loadUserPermissions($username) ?: []) : [];
        if (!ACL::canUpload($username, $perms, $folder)) {
            return ['error' => 'Forbidden: no upload access to destination folder.', 'code' => 403];
        }

        $existingFolder = self::nearestExistingUploadFolder($folder);
        if ($existingFolder === null || !ACL::canUpload($username, $perms, $existingFolder)) {
            return ['error' => 'Forbidden: no upload access to destination folder.', 'code' => 403];
        }

        return null;
    }

    /**
     * @return array{error?:string,code?:int,overwrite?:bool}
     */
    private static function authorizeUploadDestination(string $folder, string $fileName, bool $targetExists, array $post): array
    {
        if (!$targetExists) {
            return ['overwrite' => false];
        }

        if (self::isPublicCreateOnlyUpload($post)) {
            return ['error' => 'File already exists.', 'code' => 409];
        }

        $username = (string)($_SESSION['username'] ?? '');
        if ($username === '' || empty($_SESSION['authenticated'])) {
            return ['error' => 'File already exists.', 'code' => 409];
        }

        $perms = function_exists('loadUserPermissions') ? (loadUserPermissions($username) ?: []) : [];
        if (ACL::isAdmin($perms)) {
            return ['overwrite' => true];
        }

        if (!ACL::canEdit($username, $perms, $folder)) {
            return ['error' => 'Replacing existing files requires edit permission.', 'code' => 403];
        }

        $canBypassOwnership = !empty($perms['bypassOwnership'])
            || (defined('DEFAULT_BYPASS_OWNERSHIP') && DEFAULT_BYPASS_OWNERSHIP)
            || ACL::isOwner($username, $perms, $folder);
        if ($canBypassOwnership) {
            return ['overwrite' => true];
        }

        $meta = self::loadFolderMetadata($folder);
        $owner = (string)($meta[$fileName]['uploader'] ?? '');
        if ($owner !== '' && strcasecmp($owner, $username) === 0) {
            return ['overwrite' => true];
        }

        return ['error' => 'Replacing existing files requires ownership or bypass permission.', 'code' => 403];
    }

    private static function storeUploadedFileLocal(string $tmpPath, string $targetPath, bool $allowOverwrite): bool
    {
        if ($allowOverwrite) {
            $dir = dirname($targetPath);
            $tmpTarget = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . '.filerise-upload-' . bin2hex(random_bytes(8)) . '.tmp';
            if (!move_uploaded_file($tmpPath, $tmpTarget)) {
                return false;
            }
            if (@rename($tmpTarget, $targetPath)) {
                return true;
            }
            @unlink($tmpTarget);
            return false;
        }

        if (!is_uploaded_file($tmpPath)) {
            return false;
        }

        $in = @fopen($tmpPath, 'rb');
        if ($in === false) {
            return false;
        }
        $out = @fopen($targetPath, 'xb');
        if ($out === false) {
            @fclose($in);
            return false;
        }
        $ok = (stream_copy_to_stream($in, $out) !== false);
        if (!@fclose($out)) {
            $ok = false;
        }
        @fclose($in);
        if (!$ok) {
            @unlink($targetPath);
            return false;
        }
        @unlink($tmpPath);
        return true;
    }

    private static function loadResumableIndex(): array
    {
        $path = self::resumableIndexPath();
        if (!is_file($path)) {
            return ['lastSweep' => 0, 'folders' => []];
        }

        $raw = @file_get_contents($path);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data)) {
            return ['lastSweep' => 0, 'folders' => []];
        }

        $folders = isset($data['folders']) && is_array($data['folders']) ? $data['folders'] : [];
        $lastSweep = isset($data['lastSweep']) ? (int)$data['lastSweep'] : 0;

        return ['lastSweep' => $lastSweep, 'folders' => $folders];
    }

    private static function saveResumableIndex(array $data): void
    {
        $path = self::resumableIndexPath();
        $payload = json_encode($data, JSON_UNESCAPED_SLASHES);
        if ($payload === false) {
            return;
        }
        @file_put_contents($path, $payload, LOCK_EX);
    }

    private static function markResumablePending(string $folderSan): void
    {
        $folderKey = self::resumableFolderKey($folderSan);
        $now = time();
        $data = self::loadResumableIndex();
        $folders = isset($data['folders']) && is_array($data['folders']) ? $data['folders'] : [];
        $lastSeen = isset($folders[$folderKey]) ? (int)$folders[$folderKey] : 0;

        if ($lastSeen !== 0 && ($now - $lastSeen) < self::RESUMABLE_INDEX_UPDATE_MIN) {
            return;
        }

        $folders[$folderKey] = $now;
        $data['folders'] = $folders;
        if (!isset($data['lastSweep'])) {
            $data['lastSweep'] = 0;
        }
        self::saveResumableIndex($data);
    }

    private static function cleanupResumableTempDirs(string $folderSan, bool $isLocal, bool $remove = true): bool
    {
        $stagingRoot = self::stagingRoot($isLocal);
        $baseDir = $stagingRoot;
        if ($folderSan !== '') {
            $baseDir = rtrim($baseDir, '/\\') . DIRECTORY_SEPARATOR
                . str_replace('/', DIRECTORY_SEPARATOR, $folderSan) . DIRECTORY_SEPARATOR;
        }
        $baseDir = rtrim($baseDir, '/\\') . DIRECTORY_SEPARATOR;
        if (!FS::isLinkFreePath($stagingRoot, $baseDir) || !is_dir($baseDir)) {
            return false;
        }

        $regex = "/^resumable_" . PATTERN_FOLDER_NAME . "$/u";
        $entries = @scandir($baseDir);
        if (!is_array($entries)) {
            return false;
        }

        $found = false;
        foreach ($entries as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            if (!preg_match($regex, $name)) {
                continue;
            }
            $found = true;
            if ($remove) {
                self::rrmdir($baseDir . $name);
            }
        }

        if (!$remove) {
            return $found;
        }

        $entries = @scandir($baseDir);
        if (!is_array($entries)) {
            return false;
        }
        foreach ($entries as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            if (preg_match($regex, $name)) {
                return true;
            }
        }

        return false;
    }

    private static function maybeSweepResumableExpired(bool $isLocal): void
    {
        self::sweepResumableExpiredInternal($isLocal, false);
    }

    public static function sweepResumableExpired(bool $force = true): array
    {
        $isLocal = self::isLocalSourceType();
        return self::sweepResumableExpiredInternal($isLocal, $force);
    }

    /**
     * Purge all resumable temp folders tracked in the index, ignoring TTL.
     */
    public static function purgeResumableAll(): array
    {
        $isLocal = self::isLocalSourceType();
        return self::purgeResumableAllInternal($isLocal);
    }

    private static function sweepResumableExpiredInternal(bool $isLocal, bool $force): array
    {
        $ttl = self::resumableTtlSeconds();
        if ($ttl <= 0) {
            return ['checked' => 0, 'removed' => 0, 'remaining' => 0, 'skipped' => true];
        }

        $data = self::loadResumableIndex();
        $folders = isset($data['folders']) && is_array($data['folders']) ? $data['folders'] : [];
        if (!$folders) {
            $data['lastSweep'] = time();
            self::saveResumableIndex($data);
            return ['checked' => 0, 'removed' => 0, 'remaining' => 0, 'skipped' => false];
        }

        $now = time();
        $lastSweep = isset($data['lastSweep']) ? (int)$data['lastSweep'] : 0;
        if (!$force && $lastSweep !== 0 && ($now - $lastSweep) < self::RESUMABLE_SWEEP_INTERVAL) {
            return ['checked' => 0, 'removed' => 0, 'remaining' => count($folders), 'skipped' => true];
        }

        $checked = 0;
        $removed = 0;
        $remaining = 0;

        foreach ($folders as $folderKey => $lastSeenRaw) {
            $lastSeen = (int)$lastSeenRaw;
            if ($lastSeen <= 0) {
                unset($folders[$folderKey]);
                continue;
            }
            $checked++;
            if (($now - $lastSeen) < $ttl) {
                $remaining++;
                continue;
            }
            $folderSan = ($folderKey === 'root') ? '' : (string)$folderKey;
            $hasRemaining = self::cleanupResumableTempDirs($folderSan, $isLocal, true);
            if (!$hasRemaining) {
                unset($folders[$folderKey]);
                $removed++;
            } else {
                $remaining++;
            }
        }

        $data['folders'] = $folders;
        $data['lastSweep'] = $now;
        self::saveResumableIndex($data);
        return ['checked' => $checked, 'removed' => $removed, 'remaining' => $remaining, 'skipped' => false];
    }

    private static function purgeResumableAllInternal(bool $isLocal): array
    {
        $data = self::loadResumableIndex();
        $folders = isset($data['folders']) && is_array($data['folders']) ? $data['folders'] : [];
        $now = time();

        if (!$folders) {
            $data['lastSweep'] = $now;
            self::saveResumableIndex($data);
            return ['checked' => 0, 'removed' => 0, 'remaining' => 0, 'skipped' => false];
        }

        $checked = 0;
        $removed = 0;
        $remaining = 0;

        foreach ($folders as $folderKey => $lastSeenRaw) {
            $lastSeen = (int)$lastSeenRaw;
            if ($lastSeen <= 0) {
                unset($folders[$folderKey]);
                continue;
            }
            $checked++;
            $folderSan = ($folderKey === 'root') ? '' : (string)$folderKey;
            $hasRemaining = self::cleanupResumableTempDirs($folderSan, $isLocal, true);
            if (!$hasRemaining) {
                unset($folders[$folderKey]);
                $removed++;
            } else {
                $remaining++;
            }
        }

        $data['folders'] = $folders;
        $data['lastSweep'] = $now;
        self::saveResumableIndex($data);
        return ['checked' => $checked, 'removed' => $removed, 'remaining' => $remaining, 'skipped' => false];
    }

    private static function buildStorageDir(string $folderSan, string $relativeSubDir): string
    {
        $base = rtrim(self::uploadRoot(), '/\\');
        $path = $base;
        if ($folderSan !== '') {
            $path .= DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $folderSan);
        }
        if ($relativeSubDir !== '') {
            $path .= DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativeSubDir);
        }
        return $path;
    }

    private static function buildStoragePath(string $folderSan, string $relativeSubDir, string $fileName): string
    {
        $path = self::buildStorageDir($folderSan, $relativeSubDir);
        return $path . DIRECTORY_SEPARATOR . $fileName;
    }

    private static function ensureRemoteUploadDir(StorageAdapterInterface $storage, string $folderSan, string $relativeSubDir): void
    {
        if ($storage->isLocal()) {
            return;
        }
        $dir = rtrim(self::buildStorageDir($folderSan, $relativeSubDir), '/\\');
        if ($dir === '' || $dir === '.') {
            return;
        }
        try {
            $stat = $storage->stat($dir);
            if ($stat && ($stat['type'] ?? '') === 'dir') {
                return;
            }
            $storage->mkdir($dir, 0775, true);
        } catch (\Throwable $e) {
            // Best-effort: some backends may auto-create paths on write.
        }
    }

    private static function buildFolderForLog(string $folderSan, string $relativeSubDir = ''): string
    {
        $folderForLog = ($folderSan === '') ? 'root' : $folderSan;
        if ($relativeSubDir !== '') {
            $folderForLog = ($folderForLog === 'root')
                ? $relativeSubDir
                : ($folderForLog . '/' . $relativeSubDir);
        }
        return $folderForLog;
    }

    private static function sanitizeFolder(string $folder): ?string
    {
        $f = ACL::normalizeFolder($folder);

        if (!LogicalPathPolicy::isSafeFolder($f)) {
            return null;
        }

        // model uses '' to represent root
        if ($f === 'root') {
            return '';
        }

        return $f;
    }

    /**
     * Parse a resumable relative path into [subDir, fileName].
     * Returns [null, null] on invalid input.
     */
    private static function parseRelativePath(string $raw): array
    {
        $raw = str_replace('\\', '/', $raw);
        $raw = preg_replace('/[\x00-\x1F\x7F]/', '', $raw);
        $raw = ltrim($raw, '/');
        if ($raw === '' || $raw === '.') {
            return ['', ''];
        }
        if (preg_match('~(^|/)\.\.(?:/|$)~', $raw)) {
            return [null, null];
        }
        if (preg_match('~(^|/)\.(?:/|$)~', $raw)) {
            return [null, null];
        }

        $file = basename($raw);
        if (!UploadNamePolicy::isAllowedForWrite($file)) {
            return [null, null];
        }

        $dir = dirname($raw);
        if ($dir === '.' || $dir === '') {
            return ['', $file];
        }

        if (!LogicalPathPolicy::isSafeFolder($dir)) {
            return [null, null];
        }

        return [$dir, $file];
    }

    private static function portalMetaFromRequest(): ?array
    {
        $src = $_POST['source'] ?? $_GET['source'] ?? '';
        if (strtolower((string)$src) !== 'portal') {
            return null;
        }
        $slug = trim((string)($_POST['portal'] ?? $_GET['portal'] ?? ''));
        if ($slug === '') {
            return null;
        }
        $slug = str_replace(["\r", "\n"], '', $slug);
        return ['portal' => $slug];
    }

    private static function normalizeEventSource($value): string
    {
        $source = strtolower(trim((string)$value));
        if ($source === '') {
            return 'upload';
        }
        if (!preg_match('/^[a-z0-9_-]{1,32}$/', $source)) {
            return 'upload';
        }
        return $source;
    }

    /**
     * @param array<string,mixed> $post
     */
    private static function emitUploadEvent(string $user, string $folder, string $filename, array $post): void
    {
        $folder = ACL::normalizeFolder($folder);
        if ($folder === '') {
            $folder = 'root';
        }

        $path = ($folder === 'root') ? $filename : ($folder . '/' . $filename);
        $source = self::normalizeEventSource($post['source'] ?? '');

        $payload = [
            'user' => $user,
            'folder' => $folder,
            'path' => $path,
            'source' => $source,
        ];

        $sourceId = trim((string)($post['sourceId'] ?? ''));
        if ($sourceId !== '' && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $sourceId)) {
            $payload['sourceId'] = $sourceId;
        }

        if ($source === 'portal') {
            $portal = trim((string)($post['portal'] ?? ''));
            if ($portal !== '') {
                $portal = str_replace(["\r", "\n"], '', $portal);
                $payload['portal'] = $portal;
            }
        }

        EventBus::emit('file.upload', $payload);
    }

    private static function isVirusScanEnabled(): bool
    {
        // 1) Container env override (most explicit)
        $env = getenv('VIRUS_SCAN_ENABLED');
        if ($env !== false && $env !== '') {
            // Accept "1", "true", "0", "false", etc.
            $envBool = filter_var($env, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            return $envBool === true;
        }

        // 2) PHP constant override (non-container / legacy setups)
        if (defined('VIRUS_SCAN_ENABLED')) {
            return (bool)VIRUS_SCAN_ENABLED;
        }

        // 3) Admin configuration toggle
        if (!class_exists(AdminModel::class)) {
            return false;
        }

        $cfg = AdminModel::getConfig();
        if (!is_array($cfg) || isset($cfg['error'])) {
            return false;
        }

        if (empty($cfg['clamav']) || !is_array($cfg['clamav'])) {
            return false;
        }

        return !empty($cfg['clamav']['scanUploads']);
    }

    private static function getVirusScanExcludeRules(): array
    {
        static $rules = null;
        if ($rules !== null) {
            return $rules;
        }

        $raw = '';
        $env = getenv('VIRUS_SCAN_EXCLUDE_DIRS');
        if ($env !== false && trim((string)$env) !== '') {
            $raw = (string)$env;
        } elseif (class_exists(AdminModel::class)) {
            $cfg = AdminModel::getConfig();
            if (is_array($cfg) && !isset($cfg['error'])) {
                $raw = (string)($cfg['clamav']['excludeDirs'] ?? '');
            }
        }

        $rules = [];
        if (trim($raw) !== '') {
            $parts = preg_split('/[,\r\n]+/', $raw);
            if (is_array($parts)) {
                foreach ($parts as $entry) {
                    $entry = trim((string)$entry);
                    if ($entry === '') {
                        continue;
                    }

                    $source = '';
                    $path = $entry;
                    if (strpos($entry, ':') !== false) {
                        [$maybeSource, $rest] = explode(':', $entry, 2);
                        $maybeSource = trim($maybeSource);
                        if ($maybeSource !== '' && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $maybeSource)) {
                            $source = $maybeSource;
                            $path = $rest;
                        }
                    }

                    $path = self::normalizeVirusScanExcludePath($path);
                    if ($path === '') {
                        continue;
                    }

                    $rules[] = [
                        'source' => $source,
                        'path'   => $path,
                    ];
                }
            }
        }

        return $rules;
    }

    private static function normalizeVirusScanExcludePath(string $path): string
    {
        $norm = str_replace('\\', '/', trim($path));
        return trim($norm, "/ \t\n\r\0\x0B");
    }

    private static function isVirusScanExcluded(array $context): bool
    {
        $rules = self::getVirusScanExcludeRules();
        if (empty($rules)) {
            return false;
        }

        $folder = trim((string)($context['folder'] ?? ''));
        if ($folder === '') {
            return false;
        }
        $folder = self::normalizeVirusScanExcludePath($folder);
        if ($folder === '') {
            return false;
        }

        $activeSource = class_exists('SourceContext') ? SourceContext::getActiveId() : 'local';

        foreach ($rules as $rule) {
            $ruleSource = (string)($rule['source'] ?? '');
            if ($ruleSource !== '' && $ruleSource !== $activeSource) {
                continue;
            }
            $path = (string)($rule['path'] ?? '');
            if ($path === '') {
                continue;
            }
            if ($folder === $path || str_starts_with($folder, $path . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Public helper: scan a single $_FILES-style upload array, if ClamAV is enabled.
     *
     * Used by places like shared-folder upload so they can reuse the same logic.
     *
     * $context may include:
     *   - 'user'       => override username (default: current session)
     *   - 'ip'         => override client IP (default: derived from $_SERVER)
     *   - 'folder'     => logical folder name / path
     *   - 'file'       => original file name
     *   - 'source'     => e.g. "normal", "shared", "portal", "self_test"
     *   - 'suppressLog'=> true to skip logging (used by self-test endpoint)
     *
     * Returns:
     *   - null           => scanning disabled or clean
     *   - ['error' => …] => infected or scan error (file is deleted)
     */
    public static function scanSingleUploadIfEnabled(array $upload, array $context = []): ?array
    {
        // Respect same toggle logic (env + admin config)
        if (!self::isVirusScanEnabled()) {
            return null;
        }

        $tmp = $upload['tmp_name'] ?? '';
        if (!$tmp || !is_file($tmp)) {
            return ['error' => 'Virus scan failed: uploaded file not found.'];
        }

        // Default file name in log context, if not provided by caller
        if (!isset($context['file']) && isset($upload['name'])) {
            $context['file'] = (string)$upload['name'];
        }

        return self::scanFileIfEnabled($tmp, $context);
    }

    private static function adapterErrorDetail(StorageAdapterInterface $storage): string
    {
        if (method_exists($storage, 'getLastError')) {
            $detail = trim((string)$storage->getLastError());
            if ($detail !== '') {
                $detail = preg_replace('/(\\w+:\\/\\/)([^\\s@]+@)/i', '$1', $detail) ?? $detail;
                if (strlen($detail) > 240) {
                    $detail = substr($detail, 0, 240) . '...';
                }
                return $detail;
            }
        }
        return '';
    }

    public static function handleUpload(array $post, array $files, ?string $uploadOwner = null): array
    {
        $storage = StorageRegistry::getAdapter();
        $isLocal = self::isLocalSourceType();
        if (!$isLocal && $storage->isLocal()) {
            return ['error' => 'Remote storage adapter unavailable.'];
        }

        // --- GET resumable test (make folder handling consistent) ---
        if (
            (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET')
            && isset($post['resumableChunkNumber'], $post['resumableIdentifier'])
        ) {
            $chunkNumber         = (int)($post['resumableChunkNumber'] ?? 0);
            $resumableIdentifier = self::normalizeResumableIdentifier($post['resumableIdentifier'] ?? '');
            $folderSan           = self::sanitizeFolder((string)($post['folder'] ?? 'root'));

            if ($chunkNumber < 1 || $resumableIdentifier === null || $folderSan === null) {
                return ['error' => 'Invalid resumable upload request'];
            }

            $relativeSubDir = '';
            if (!empty($post['resumableRelativePath'])) {
                [$subDir] = self::parseRelativePath((string)$post['resumableRelativePath']);
                if ($subDir === null) {
                    return ['error' => LogicalPathPolicy::fileNameError(
                        basename((string)$post['resumableRelativePath']),
                        'Invalid relative path'
                    )];
                }
                $relativeSubDir = $subDir;
            }
            $folderForAuth = self::buildFolderForLog($folderSan, $relativeSubDir);
            $authorizationError = self::uploadFolderAuthorizationError($folderForAuth, $post);
            if ($authorizationError !== null) {
                return $authorizationError;
            }

            $stagingRoot = self::stagingRoot($isLocal);
            $baseUploadDir = $stagingRoot;
            if ($folderSan !== '') {
                $baseUploadDir = rtrim($baseUploadDir, '/\\') . DIRECTORY_SEPARATOR
                    . str_replace('/', DIRECTORY_SEPARATOR, $folderSan) . DIRECTORY_SEPARATOR;
            }

            $tempDir = self::resumableTempDir($baseUploadDir, $resumableIdentifier, $uploadOwner);
            if ($tempDir === null) {
                return ['error' => 'Invalid resumable upload request'];
            }
            $chunkFile = $tempDir . $chunkNumber;

            if (!FS::isLinkFreePath($stagingRoot, $chunkFile)) {
                return ['error' => 'Invalid temporary upload path'];
            }
            return ['status' => file_exists($chunkFile) ? 'found' : 'not found'];
        }

        // --- CHUNKED (Resumable.js POST uploads) ---
        if (isset($post['resumableChunkNumber'])) {
            $chunkNumber         = (int)$post['resumableChunkNumber'];
            $totalChunks         = (int)$post['resumableTotalChunks'];
            $resumableIdentifier = self::normalizeResumableIdentifier($post['resumableIdentifier'] ?? '');
            $resumableFilename   = self::normalizeUploadFileName($post['resumableFilename'] ?? '');
            $relativeSubDir      = '';

            if ($resumableFilename === null && is_scalar($post['resumableFilename'] ?? null)) {
                return ['error' => LogicalPathPolicy::fileNameError(urldecode((string)$post['resumableFilename']))];
            }
            if ($chunkNumber < 1 || $totalChunks < 1 || $chunkNumber > $totalChunks || $resumableIdentifier === null || $resumableFilename === null) {
                return ['error' => 'Invalid resumable upload request'];
            }

            if (!empty($post['resumableRelativePath'])) {
                [$subDir, $relFile] = self::parseRelativePath((string)$post['resumableRelativePath']);
                if ($subDir === null) {
                    return ['error' => LogicalPathPolicy::fileNameError(
                        basename((string)$post['resumableRelativePath']),
                        'Invalid relative path'
                    )];
                }
                if ($relFile !== '') {
                    $resumableFilename = $relFile;
                }
                $relativeSubDir = $subDir;
            }

            if (!UploadNamePolicy::isAllowedForWrite($resumableFilename)) {
                return ['error' => "Invalid file name: $resumableFilename"];
            }

            $folderSan = self::sanitizeFolder((string)($post['folder'] ?? 'root'));
            if ($folderSan === null) {
                return ['error' => 'Invalid folder path', 'code' => 400];
            }
            $folderForLog = self::buildFolderForLog($folderSan, $relativeSubDir);
            $authorizationError = self::uploadFolderAuthorizationError($folderForLog, $post);
            if ($authorizationError !== null) {
                return $authorizationError;
            }
            self::markResumablePending($folderSan);
            self::maybeSweepResumableExpired($isLocal);

            if (empty($files['file']) || !isset($files['file']['name'])) {
                return ['error' => 'No files received'];
            }

            $createdDirs = [];
            $stagingRoot = self::stagingRoot($isLocal);
            $baseUploadDir = $stagingRoot;
            if ($folderSan !== '') {
                $baseUploadDir = rtrim($baseUploadDir, '/\\') . DIRECTORY_SEPARATOR
                    . str_replace('/', DIRECTORY_SEPARATOR, $folderSan) . DIRECTORY_SEPARATOR;
            }
            if (!self::ensureDir($baseUploadDir, $createdDirs, $stagingRoot)) {
                return ['error' => 'Failed to create upload directory'];
            }

            $tempDir = self::resumableTempDir($baseUploadDir, $resumableIdentifier, $uploadOwner);
            if ($tempDir === null) {
                return ['error' => 'Invalid resumable upload request'];
            }
            if (!self::ensureDir($tempDir, $createdDirs, $stagingRoot)) {
                return ['error' => 'Failed to create temporary chunk directory'];
            }

            $chunkErr = $files['file']['error'] ?? UPLOAD_ERR_NO_FILE;
            if ($chunkErr !== UPLOAD_ERR_OK) {
                return ['error' => "Upload error on chunk $chunkNumber"];
            }

            $chunkFile = $tempDir . $chunkNumber;
            if (is_link($chunkFile) || is_link($tempDir . '.upload.lock') || is_link($tempDir . '.upload.json')) {
                return ['error' => 'Invalid temporary upload path'];
            }
            $tmpName   = $files['file']['tmp_name'] ?? null;
            $bindMetadata = $uploadOwner !== null || !empty($post['_fr_bind_resumable_metadata']);
            if ($bindMetadata) {
                $metadata = [
                    'filename' => $resumableFilename,
                    'relativeSubDir' => $relativeSubDir,
                    'totalChunks' => $totalChunks,
                    'totalSize' => isset($post['resumableTotalSize']) && is_numeric($post['resumableTotalSize'])
                        ? (int)$post['resumableTotalSize']
                        : 0,
                ];
                if ($uploadOwner !== null) {
                    $metadata['owner'] = $uploadOwner;
                    $metadata['sourceId'] = SourceContext::getActiveId();
                    $metadata['folder'] = $folderSan;
                }
                // Authenticated clients send chunks in parallel; the first arrival pins metadata.
                $metadataError = self::bindResumableMetadata($tempDir, $metadata, $chunkNumber, $uploadOwner === null);
                if ($metadataError !== null) {
                    return ['error' => $metadataError];
                }
                $chunkContentError = is_string($tmpName)
                    ? self::resumableChunkContentError($chunkFile, $tmpName)
                    : 'Unable to verify upload chunk.';
                if ($chunkContentError !== null) {
                    return ['error' => $chunkContentError];
                }
            }
            $sharedMaxBytes = isset($post['_fr_shared_upload_max_bytes']) && is_numeric($post['_fr_shared_upload_max_bytes'])
                ? max(0, (int)$post['_fr_shared_upload_max_bytes'])
                : 0;
            if ($sharedMaxBytes > 0) {
                $declaredBytes = isset($post['resumableTotalSize']) && is_numeric($post['resumableTotalSize'])
                    ? (int)$post['resumableTotalSize']
                    : 0;
                $incomingBytes = is_string($tmpName) ? self::measuredFileSize($tmpName) : null;
                $stagedBytes = self::resumableStagedSize($tempDir, $chunkNumber);
                if (
                    $incomingBytes === null ||
                    $stagedBytes === null ||
                    $stagedBytes > PHP_INT_MAX - $incomingBytes
                ) {
                    self::rrmdir($tempDir);
                    return ['error' => 'Unable to verify upload size.'];
                }
                $sizeError = self::resumableSizeError(
                    $stagedBytes + $incomingBytes,
                    $declaredBytes,
                    $sharedMaxBytes,
                    false
                );
                if ($sizeError !== null) {
                    self::rrmdir($tempDir);
                    return ['error' => $sizeError];
                }
            }
            if (!$tmpName || !move_uploaded_file($tmpName, $chunkFile)) {
                return ['error' => "Failed to move uploaded chunk $chunkNumber"];
            }

            // All chunks present?
            for ($i = 1; $i <= $totalChunks; $i++) {
                if (is_link($tempDir . $i)) {
                    return ['error' => 'Invalid temporary upload path'];
                }
                if (!file_exists($tempDir . $i)) {
                    return ['status' => 'chunk uploaded'];
                }
            }

            $cleanupChunk = function () use ($tempDir, $baseUploadDir, $createdDirs, $stagingRoot, $isLocal): void {
                if (self::isPathWithinRoot($tempDir, $baseUploadDir)) {
                    self::rrmdir($tempDir);
                }
                if (!$isLocal) {
                    self::cleanupCreatedDirs($createdDirs, $stagingRoot);
                }
            };

            // Merge
            $targetDir = $baseUploadDir;
            if ($relativeSubDir !== '') {
                $targetDir = rtrim($baseUploadDir, '/\\') . DIRECTORY_SEPARATOR
                    . str_replace('/', DIRECTORY_SEPARATOR, $relativeSubDir) . DIRECTORY_SEPARATOR;
                if (!self::ensureDir($targetDir, $createdDirs, $stagingRoot)) {
                    $cleanupChunk();
                    return ['error' => 'Failed to create upload subfolder'];
                }
            }
            $targetPath = $targetDir . $resumableFilename;
            if (!self::isTargetPathWithinDir($targetPath, $targetDir)) {
                $cleanupChunk();
                return ['error' => 'Invalid file name'];
            }
            $remoteTargetPath = self::buildStoragePath($folderSan, $relativeSubDir, $resumableFilename);
            $targetExists = $isLocal ? is_file($targetPath) : ($storage->stat($remoteTargetPath) !== null);
            $collision = self::authorizeUploadDestination($folderForLog, $resumableFilename, $targetExists, $post);
            if (isset($collision['error'])) {
                $cleanupChunk();
                return $collision;
            }
            $allowOverwrite = !empty($collision['overwrite']);

            if (!$out = fopen($targetPath, $allowOverwrite ? 'wb' : 'xb')) {
                $cleanupChunk();
                return $allowOverwrite
                    ? ['error' => 'Failed to open target file for writing']
                    : ['error' => 'File already exists.', 'code' => 409];
            }
            for ($i = 1; $i <= $totalChunks; $i++) {
                $chunkPath = $tempDir . $i;
                if (!file_exists($chunkPath)) {
                    fclose($out);
                    $cleanupChunk();
                    return ['error' => "Chunk $i missing during merge"];
                }
                if (!$in = fopen($chunkPath, 'rb')) {
                    fclose($out);
                    $cleanupChunk();
                    return ['error' => "Failed to open chunk $i"];
                }
                while ($buff = fread($in, 4096)) {
                    fwrite($out, $buff);
                }
                fclose($in);
            }
            fclose($out);

            $actualSizeBytes = self::measuredFileSize($targetPath);
            if ($sharedMaxBytes > 0) {
                $declaredBytes = isset($post['resumableTotalSize']) && is_numeric($post['resumableTotalSize'])
                    ? (int)$post['resumableTotalSize']
                    : 0;
                $sizeError = $actualSizeBytes === null
                    ? 'Unable to verify upload size.'
                    : self::resumableSizeError($actualSizeBytes, $declaredBytes, $sharedMaxBytes, true);
                if ($sizeError !== null) {
                    @unlink($targetPath);
                    $cleanupChunk();
                    return ['error' => $sizeError];
                }
            }

            // Optional: virus scan the merged file
            $scanResult   = self::scanFileIfEnabled($targetPath, [
                'folder' => $folderForLog,
                'file'   => $resumableFilename,
                'source' => 'normal', // core/resumable upload
            ]);

            if (is_array($scanResult) && isset($scanResult['error'])) {
                $cleanupChunk();
                return $scanResult; // e.g. "Upload blocked: virus detected in file."
            }

            if (!$isLocal) {
                try {
                    if (FolderCrypto::isEncryptedOrAncestor($folderForLog)) {
                        @unlink($targetPath);
                        $cleanupChunk();
                        return ['error' => 'Encrypted folders are not supported for remote storage.'];
                    }
                } catch (\Throwable $e) {
/* ignore */
                }
            }

            // Encrypt at rest if folder is marked encrypted (local storage only)
            if ($isLocal) {
                try {
                    if (FolderCrypto::isEncryptedOrAncestor($folderForLog)) {
                        if (!CryptoAtRest::isAvailable()) {
                            throw new \RuntimeException('Upload failed: encryption at rest is not supported on this server (libsodium secretstream missing).');
                        }
                        if (!CryptoAtRest::masterKeyIsConfigured()) {
                            throw new \RuntimeException('Upload failed: destination folder is encrypted but the encryption master key is not configured (Admin → Encryption at rest, or FR_ENCRYPTION_MASTER_KEY).');
                        }
                        CryptoAtRest::encryptFileInPlace($targetPath);
                    }
                } catch (\Throwable $e) {
                    error_log('Upload encryption failed: ' . $e->getMessage());
                    @unlink($targetPath);
                    $cleanupChunk();
                    $msg = $e->getMessage();
                    if (!is_string($msg) || trim($msg) === '') {
                        $msg = 'Upload failed: could not encrypt file at rest.';
                    }
                    return ['error' => $msg];
                }
            }

            if (!$isLocal) {
                self::ensureRemoteUploadDir($storage, $folderSan, $relativeSubDir);
                $mimeType = function_exists('mime_content_type') ? mime_content_type($targetPath) : null;
                $size = @filesize($targetPath);
                $stream = @fopen($targetPath, 'rb');
                if ($stream === false) {
                    @unlink($targetPath);
                    $cleanupChunk();
                    return ['error' => 'Failed to open file for remote upload.'];
                }
                $ok = $storage->writeStream($remoteTargetPath, $stream, ($size === false ? null : (int)$size), $mimeType ?: null);
                @fclose($stream);
                if (!$ok) {
                    $detail = self::adapterErrorDetail($storage);
                    @unlink($targetPath);
                    $cleanupChunk();
                    return ['error' => $detail !== '' ? ('Failed to upload to remote storage: ' . $detail) : 'Failed to upload to remote storage.'];
                }
                @unlink($targetPath);
            }

            // Metadata
            $uploader = $_SESSION['username'] ?? 'Unknown';
            $saved = self::saveUploadMetadata($folderForLog, [
                $resumableFilename => ['overwrite' => $allowOverwrite, 'date' => date(DATE_TIME_FORMAT), 'uploader' => $uploader],
            ]);
            if (!$saved) {
                return ['error' => 'Failed to update upload metadata.', 'code' => 500];
            }

            AuditHook::log('file.upload', [
                'user'   => $uploader,
                'folder' => $folderForLog,
                'path'   => ($folderForLog === 'root') ? $resumableFilename : ($folderForLog . '/' . $resumableFilename),
                'meta'   => self::portalMetaFromRequest(),
            ]);
            self::emitUploadEvent($uploader, $folderForLog, $resumableFilename, $post);

            $cleanupChunk();

            $uploadResult = ['success' => 'File uploaded successfully'];
            if ($sharedMaxBytes > 0) {
                $uploadResult['sizeBytes'] = $actualSizeBytes ?? 0;
            }
            return $uploadResult;
        }

        // --- NON-CHUNKED (drag-and-drop / folder uploads) ---
        $createdDirs = [];
        try {
            $folderSan = self::sanitizeFolder((string)($post['folder'] ?? 'root'));
            if ($folderSan === null) {
                return ['error' => 'Invalid folder path', 'code' => 400];
            }
            $authorizationError = self::uploadFolderAuthorizationError(
                self::buildFolderForLog($folderSan),
                $post
            );
            if ($authorizationError !== null) {
                return $authorizationError;
            }

            $uploadRoot = self::uploadRoot();
            $baseUploadDir = $uploadRoot;
            if ($folderSan !== '') {
                $baseUploadDir = rtrim($baseUploadDir, '/\\') . DIRECTORY_SEPARATOR
                    . str_replace('/', DIRECTORY_SEPARATOR, $folderSan) . DIRECTORY_SEPARATOR;
            }
            if ($isLocal && !self::ensureDir($baseUploadDir, $createdDirs, $uploadRoot)) {
                return ['error' => 'Failed to create upload directory'];
            }

            $metadataChanges = [];

            if (empty($files['file']) || empty($files['file']['name'])) {
                return ['error' => 'No files received'];
            }
            if (!is_array($files['file']['name'])) {
                $files['file']['name'] = [$files['file']['name']];
                $files['file']['tmp_name'] = [$files['file']['tmp_name'] ?? ''];
                $files['file']['error'] = [$files['file']['error'] ?? UPLOAD_ERR_OK];
            }

            foreach ($files['file']['name'] as $index => $fileName) {
                if (($files['file']['error'][$index] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
                    return ['error' => 'Error uploading file'];
                }

                $safeFileName = self::normalizeUploadFileName($fileName);
                if ($safeFileName === null) {
                    return ['error' => LogicalPathPolicy::fileNameError(urldecode((string)$fileName))];
                }

                $relativePath = '';
                if (isset($post['relativePath'])) {
                    $relativePath = is_array($post['relativePath'])
                        ? ($post['relativePath'][$index] ?? '')
                        : $post['relativePath'];
                }

                $uploadDir = rtrim($baseUploadDir, '/\\') . DIRECTORY_SEPARATOR;
                $relativeSubDir = '';
                if (!empty($relativePath)) {
                    [$subDir, $relFile] = self::parseRelativePath((string)$relativePath);
                    if ($subDir === null) {
                        return ['error' => LogicalPathPolicy::fileNameError(
                            basename((string)$relativePath),
                            'Invalid relative path'
                        )];
                    }
                    if ($relFile !== '') {
                        $safeFileName = $relFile;
                    }
                    $relativeSubDir = $subDir;
                    if ($relativeSubDir !== '') {
                        $uploadDir = rtrim($baseUploadDir, '/\\') . DIRECTORY_SEPARATOR
                            . str_replace('/', DIRECTORY_SEPARATOR, $relativeSubDir) . DIRECTORY_SEPARATOR;
                    }
                }
                if (!UploadNamePolicy::isAllowedForWrite($safeFileName)) {
                    return ['error' => 'Invalid file name: ' . $fileName];
                }

                $folderForLog = self::buildFolderForLog($folderSan, $relativeSubDir);
                $authorizationError = self::uploadFolderAuthorizationError($folderForLog, $post);
                if ($authorizationError !== null) {
                    return $authorizationError;
                }

                if ($isLocal) {
                    if (!self::ensureDir($uploadDir, $createdDirs, $uploadRoot)) {
                        return ['error' => 'Invalid or unavailable upload folder'];
                    }

                    $targetPath = $uploadDir . $safeFileName;
                    if (!self::isTargetPathWithinDir($targetPath, $uploadDir)) {
                        return ['error' => 'Invalid file name: ' . $fileName];
                    }
                    $targetExists = is_file($targetPath);
                    $collision = self::authorizeUploadDestination($folderForLog, $safeFileName, $targetExists, $post);
                    if (isset($collision['error'])) {
                        return $collision;
                    }
                    $allowOverwrite = !empty($collision['overwrite']);
                    if (!self::storeUploadedFileLocal((string)$files['file']['tmp_name'][$index], $targetPath, $allowOverwrite)) {
                        return $allowOverwrite
                            ? ['error' => 'Error uploading file']
                            : ['error' => 'File already exists.', 'code' => 409];
                    }
                    $scanPath = $targetPath;
                } else {
                    $tmpPath = $files['file']['tmp_name'][$index] ?? '';
                    if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
                        return ['error' => 'Error uploading file'];
                    }
                    self::ensureRemoteUploadDir($storage, $folderSan, $relativeSubDir);
                    $targetPath = self::buildStoragePath($folderSan, $relativeSubDir, $safeFileName);
                    $targetExists = ($storage->stat($targetPath) !== null);
                    $collision = self::authorizeUploadDestination($folderForLog, $safeFileName, $targetExists, $post);
                    if (isset($collision['error'])) {
                        return $collision;
                    }
                    $allowOverwrite = !empty($collision['overwrite']);
                    $scanPath = $tmpPath;
                }

                // Optional: virus scan this file
                $scanResult = self::scanFileIfEnabled($scanPath, [
                    'folder' => $folderForLog,
                    'file'   => $safeFileName,
                    'source' => 'normal', // core non-resumable upload
                ]);

                if (is_array($scanResult) && isset($scanResult['error'])) {
                    // scanFileIfEnabled already unlinks the file on failure/infection
                    return $scanResult;
                }

                if (!$isLocal) {
                    try {
                        if (FolderCrypto::isEncryptedOrAncestor($folderForLog)) {
                            @unlink($scanPath);
                            return ['error' => 'Encrypted folders are not supported for remote storage.'];
                        }
                    } catch (\Throwable $e) {
/* ignore */
                    }
                }

                // Encrypt at rest if destination folder is encrypted (local storage only)
                if ($isLocal) {
                    try {
                        if (FolderCrypto::isEncryptedOrAncestor($folderForLog)) {
                            if (!CryptoAtRest::isAvailable()) {
                                throw new \RuntimeException('Upload failed: encryption at rest is not supported on this server (libsodium secretstream missing).');
                            }
                            if (!CryptoAtRest::masterKeyIsConfigured()) {
                                throw new \RuntimeException('Upload failed: destination folder is encrypted but the encryption master key is not configured (Admin → Encryption at rest, or FR_ENCRYPTION_MASTER_KEY).');
                            }
                            CryptoAtRest::encryptFileInPlace($targetPath);
                        }
                    } catch (\Throwable $e) {
                        error_log('Upload encryption failed: ' . $e->getMessage());
                        @unlink($targetPath);
                        $msg = $e->getMessage();
                        if (!is_string($msg) || trim($msg) === '') {
                            $msg = 'Upload failed: could not encrypt file at rest.';
                        }
                        return ['error' => $msg];
                    }
                }

                if (!$isLocal) {
                    $mimeType = function_exists('mime_content_type') ? mime_content_type($scanPath) : null;
                    $size = @filesize($scanPath);
                    $stream = @fopen($scanPath, 'rb');
                    if ($stream === false) {
                        @unlink($scanPath);
                        return ['error' => 'Failed to open file for remote upload.'];
                    }
                    $ok = $storage->writeStream($targetPath, $stream, ($size === false ? null : (int)$size), $mimeType ?: null);
                    @fclose($stream);
                    if (!$ok) {
                        $detail = self::adapterErrorDetail($storage);
                        @unlink($scanPath);
                        return ['error' => $detail !== '' ? ('Failed to upload to remote storage: ' . $detail) : 'Failed to upload to remote storage.'];
                    }
                    @unlink($scanPath);
                }

                $uploader = $_SESSION['username'] ?? 'Unknown';
                AuditHook::log('file.upload', [
                    'user'   => $uploader,
                    'folder' => $folderForLog,
                    'path'   => ($folderForLog === 'root') ? $safeFileName : ($folderForLog . '/' . $safeFileName),
                    'meta'   => self::portalMetaFromRequest(),
                ]);
                self::emitUploadEvent($uploader, $folderForLog, $safeFileName, $post);

                $metadataKey = $folderForLog === '' ? 'root' : $folderForLog;
                $metadataChanges[$metadataKey][$safeFileName] = [
                    'overwrite' => $allowOverwrite && ($metadataChanges[$metadataKey][$safeFileName]['overwrite'] ?? true),
                    'date' => date(DATE_TIME_FORMAT),
                    'uploader' => $uploader,
                ];
            }

            foreach ($metadataChanges as $folderKey => $uploads) {
                if (!self::saveUploadMetadata((string)$folderKey, $uploads)) {
                    return ['error' => 'Failed to update upload metadata.', 'code' => 500];
                }
            }

            return ['success' => 'Files uploaded successfully'];
        } finally {
            if (!$isLocal) {
                self::cleanupCreatedDirs($createdDirs, self::uploadRoot());
            }
        }
    }

    private static function ensureDir(string $path, array &$createdDirs, string $root): bool
    {
        $path = rtrim($path, "/\\");
        if ($path === '' || !FS::isLinkFreePath($root, $path)) {
            return false;
        }
        if (is_dir($path)) {
            return self::isPathWithinRoot($path, $root);
        }

        $stack = [];
        $cur = $path;
        while ($cur !== '' && !is_dir($cur)) {
            $stack[] = $cur;
            $parent = dirname($cur);
            if ($parent === $cur) {
                break;
            }
            $cur = $parent;
        }

        for ($i = count($stack) - 1; $i >= 0; $i--) {
            $dir = $stack[$i];
            if (!is_dir($dir)) {
                if (!@mkdir($dir, 0775)) {
                    if (!is_dir($dir)) {
                        return false;
                    }
                } else {
                    $createdDirs[] = $dir;
                }
            }
        }

        return is_dir($path) && self::isPathWithinRoot($path, $root);
    }

    private static function cleanupCreatedDirs(array $createdDirs, string $root): void
    {
        if (empty($createdDirs)) {
            return;
        }

        $rootNorm = rtrim(str_replace('\\', '/', $root), '/') . '/';
        $unique = array_values(array_unique($createdDirs));
        usort($unique, static function ($a, $b) {
            return strlen((string)$b) <=> strlen((string)$a);
        });

        foreach ($unique as $dir) {
            if (!is_string($dir) || $dir === '') {
                continue;
            }
            $dirNorm = rtrim(str_replace('\\', '/', $dir), '/') . '/';
            if ($dirNorm === $rootNorm) {
                continue;
            }
            if ($rootNorm !== '' && strpos($dirNorm, $rootNorm) !== 0) {
                continue;
            }
            @rmdir($dir);
        }
    }

    /**
     * Optionally scan an uploaded file with ClamAV.
     *
     * $context may include the same keys as scanSingleUploadIfEnabled().
     *
     * Returns:
     *   - null           => scanning disabled or file clean
     *   - ['error' => …] => infected or scan error (file is deleted)
     */
    private static function scanFileIfEnabled(string $path, array $context = []): ?array
    {
        // Respect env override + admin setting
        if (!self::isVirusScanEnabled()) {
            return null; // scanning disabled
        }

        if (!is_file($path)) {
            return ['error' => 'Virus scan failed: uploaded file not found.'];
        }

        if (self::isVirusScanExcluded($context)) {
            return null; // excluded path
        }

        if (!WorkerLauncher::canRunForeground()) {
            error_log('ClamAV scan skipped: PHP command execution is unavailable on this host.');
            return null;
        }

        $cmd = defined('VIRUS_SCAN_CMD') ? VIRUS_SCAN_CMD : 'clamscan';

        $cmdline = escapeshellcmd($cmd)
            . ' --stdout --no-summary '
            . escapeshellarg($path)
            . ' 2>&1';

        $output   = [];
        $exitCode = 0;
        @exec($cmdline, $output, $exitCode);
        $msg = trim(implode("\n", $output));

        // 0 = clean
        if ($exitCode === 0) {
            return null;
        }

        // 1 = virus found → block + delete + log
        if ($exitCode === 1) {
            // Allow self-test endpoints to suppress log if they pass suppressLog=true
            if (empty($context['suppressLog'])) {
                self::logVirusDetection($path, $msg, $context, $cmd, $exitCode);
            }
            @unlink($path);
            return [
                'error' => 'Upload blocked: virus detected in file.',
            ];
        }

        // >1 = scanner error (missing DB, bad config, etc.)
        // Log but do NOT block the upload.
        error_log("ClamAV scan error (exit={$exitCode}, cmd={$cmd}): {$msg}");
        return null;
    }

    /**
     * Recursively removes a directory and its contents.
     *
     * @param string $dir The directory to remove.
     * @return void
     */
    private static function rrmdir(string $dir): void
    {
        if (is_link(rtrim($dir, '/\\')) || !is_dir($dir)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $file) {
            if (!$file->isLink() && $file->isDir()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($dir);
    }

    /**
     * Removes the temporary chunk directory for resumable uploads.
     *
     * The folder name is expected to exactly match the "resumable_" pattern.
     *
     * @param string $folder The resumable upload identifier.
     * @return array Returns a status array indicating success or error.
     */
    public static function removeChunks(string $folder, ?string $uploadOwner = null): array
    {
        if (strpos($folder, 'resumable_') === 0) {
            $folder = substr($folder, strlen('resumable_'));
        }

        $tempFolderName = self::resumableTempFolderName($folder, $uploadOwner);
        if ($tempFolderName === null) {
            return ['error' => 'Invalid resumable identifier'];
        }

        $isLocal = self::isLocalSourceType();
        $targetFolder = self::sanitizeFolder((string)($_POST['targetFolder'] ?? 'root'));
        if ($targetFolder === null) {
            return ['error' => 'Invalid folder path', 'code' => 400];
        }
        $authorizationError = self::uploadFolderAuthorizationError(
            self::buildFolderForLog($targetFolder),
            $_POST
        );
        if ($authorizationError !== null) {
            return $authorizationError;
        }
        $stagingRoot = self::stagingRoot($isLocal);
        $baseDir = $stagingRoot;
        if ($targetFolder !== '') {
            $baseDir = rtrim($baseDir, '/\\') . DIRECTORY_SEPARATOR
                . str_replace('/', DIRECTORY_SEPARATOR, $targetFolder) . DIRECTORY_SEPARATOR;
        }
        $tempDir = rtrim($baseDir, '/\\') . DIRECTORY_SEPARATOR . $tempFolderName;
        if (!FS::isLinkFreePath($stagingRoot, $tempDir)) {
            return ['error' => 'Invalid temporary folder'];
        }
        $hadDir = is_dir($tempDir);
        if ($hadDir) {
            if (!self::isPathWithinRoot($tempDir, $baseDir)) {
                return ['error' => 'Invalid temporary folder'];
            }
            self::rrmdir($tempDir);
        }
        if (is_dir($tempDir)) {
            return ['error' => 'Failed to remove temporary folder.'];
        }

        $hasRemaining = self::cleanupResumableTempDirs($targetFolder, $isLocal, false);
        if (!$hasRemaining) {
            $data = self::loadResumableIndex();
            $folderKey = self::resumableFolderKey($targetFolder);
            if (isset($data['folders'][$folderKey])) {
                unset($data['folders'][$folderKey]);
                self::saveResumableIndex($data);
            }
        }

        return [
            'success' => true,
            'message' => $hadDir ? 'Temporary folder removed.' : 'Temporary folder already removed.',
        ];
    }

    /**
     * Force-clean any resumable_* temp folders for a target folder.
     */
    public static function cleanupResumableForFolder(string $folder): void
    {
        $raw = trim($folder);
        $folderSan = self::sanitizeFolder($raw === '' ? 'root' : $raw);
        if ($folderSan === null) {
            return;
        }

        $isLocal = self::isLocalSourceType();
        $hasRemaining = self::cleanupResumableTempDirs($folderSan, $isLocal, true);

        if ($hasRemaining) {
            return;
        }

        $data = self::loadResumableIndex();
        $folderKey = self::resumableFolderKey($folderSan);
        if (isset($data['folders'][$folderKey])) {
            unset($data['folders'][$folderKey]);
            self::saveResumableIndex($data);
        }
    }

    /**
     * Check which files already exist in the target folder.
     *
     * @param string $folder Normalized folder (e.g., "root" or "team/reports").
     * @param array $files Array of ['path' => 'sub/file.txt', 'size' => 123].
     * @return array
     */
    public static function checkExisting(string $folder, array $files): array
    {
        $storage = StorageRegistry::getAdapter();
        $folderSan = self::sanitizeFolder($folder);
        if ($folderSan === null) {
            return ['error' => 'Invalid folder path', 'code' => 400];
        }
        $authorizationError = self::uploadFolderAuthorizationError(
            self::buildFolderForLog($folderSan),
            []
        );
        if ($authorizationError !== null) {
            return $authorizationError;
        }
        $existing = [];
        $seen = [];

        foreach ($files as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $rawPath = isset($entry['path']) ? (string)$entry['path'] : '';
            if ($rawPath === '') {
                continue;
            }
            $path = str_replace('\\', '/', $rawPath);
            $path = ltrim($path, '/');
            if ($path === '') {
                continue;
            }
            if (isset($seen[$path])) {
                continue;
            }
            $seen[$path] = true;

            [$subDir, $fileName] = self::parseRelativePath($path);
            if ($subDir === null || $fileName === '') {
                continue;
            }

            $folderForAuth = self::buildFolderForLog($folderSan, $subDir);
            $authorizationError = self::uploadFolderAuthorizationError($folderForAuth, []);
            if ($authorizationError !== null) {
                return $authorizationError;
            }

            $storagePath = self::buildStoragePath($folderSan, $subDir, $fileName);
            $exists = false;
            $existingSize = null;

            if ($storage->isLocal()) {
                if (is_link($storagePath)) {
                    return ['error' => 'Invalid upload path.', 'code' => 403];
                }
                if (is_file($storagePath)) {
                    $exists = true;
                    $size = @filesize($storagePath);
                    $existingSize = ($size === false) ? null : (int)$size;
                }
            } else {
                try {
                    $stat = $storage->stat($storagePath);
                    if ($stat && ($stat['type'] ?? '') === 'file') {
                        $exists = true;
                        $size = $stat['size'] ?? null;
                        $existingSize = ($size === null) ? null : (int)$size;
                    }
                } catch (\Throwable $e) {
                    // Best-effort: treat as non-existing on stat errors.
                }
            }

            if (!$exists) {
                continue;
            }

            $reqSize = null;
            if (array_key_exists('size', $entry) && is_numeric($entry['size'])) {
                $reqSize = (int)$entry['size'];
            }
            $sameSize = null;
            if ($reqSize !== null && $existingSize !== null) {
                $sameSize = ($reqSize === $existingSize);
            }

            $existing[] = [
                'path' => ($subDir !== '' ? $subDir . '/' : '') . $fileName,
                'size' => $existingSize,
                'sameSize' => $sameSize,
            ];
        }

        return ['existing' => $existing];
    }

    /**
     * Append a virus detection record to META_DIR/virus_detections.log (JSONL).
     *
     * @param string $path       The scanned file path on disk.
     * @param string $rawMessage Raw clamscan output (stdout/stderr combined).
     * @param array  $context    Extra context: folder, file, user, ip, source, etc.
     * @param string $cmd        Command used (clamscan / custom).
     * @param int    $exitCode   ClamAV exit code.
     */
    private static function logVirusDetection(
        string $path,
        string $rawMessage,
        array $context,
        string $cmd,
        int $exitCode
    ): void {
        try {
            $baseMeta = rtrim(self::metaRoot(), '/\\') . DIRECTORY_SEPARATOR;
            if (!is_dir($baseMeta)) {
                @mkdir($baseMeta, 0775, true);
            }

            $user   = $context['user']   ?? ($_SESSION['username'] ?? 'Unknown');
            $ip     = $context['ip']     ?? self::getClientIp();
            $source = $context['source'] ?? 'normal';

            // Folder + file in log – prefer context, fallback to path
            $fileName = $context['file'] ?? basename($path);
            $folder   = $context['folder'] ?? null;

            if ($folder === null) {
                // Best-effort: derive folder relative to upload root
                $rootDir = rtrim(self::uploadRoot(), '/\\') . DIRECTORY_SEPARATOR;
                if (strpos($path, $rootDir) === 0) {
                    $rel     = substr($path, strlen($rootDir));
                    $rel     = str_replace(DIRECTORY_SEPARATOR, '/', $rel);
                    $pos     = strrpos($rel, '/');
                    $folder  = ($pos !== false) ? substr($rel, 0, $pos) : '';
                } else {
                    $folder = '';
                }
            }

            $msg = self::truncateLogMessage($rawMessage, 400);

            $record = [
                'ts'       => gmdate('c'),
                'user'     => $user,
                'ip'       => $ip,
                'folder'   => ($folder === '' ? 'root' : $folder),
                'file'     => $fileName,
                'source'   => $source,
                'engine'   => $cmd,
                'exitCode' => $exitCode,
                'message'  => $msg,
            ];

            $json = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($json === false) {
                return;
            }

            // *** Canonical base path: matches virusLog.php ***
            $logFile  = $baseMeta . 'virus_detections.log';

            // Soft rotation
            if (file_exists($logFile) && filesize($logFile) > self::VIRUS_LOG_MAX_BYTES) {
                $ts  = date('Ymd-His');
                $rot = $baseMeta . 'virus_detections-' . $ts . '.log';
                @rename($logFile, $rot);
            }

            @file_put_contents($logFile, $json . "\n", FILE_APPEND | LOCK_EX);
        } catch (\Throwable $e) {
            // Never break uploads because logging failed.
            error_log('Failed to log virus detection: ' . $e->getMessage());
        }
    }

    /**
     * Best-effort client IP resolution for logging.
     */
    private static function getClientIp(): string
    {
        $keys = [
            'HTTP_X_FORWARDED_FOR',
            'HTTP_CLIENT_IP',
            'REMOTE_ADDR',
        ];

        foreach ($keys as $key) {
            if (!empty($_SERVER[$key])) {
                $val = trim((string)$_SERVER[$key]);
                // X-Forwarded-For may contain multiple IPs – use first
                if ($key === 'HTTP_X_FORWARDED_FOR' && strpos($val, ',') !== false) {
                    $parts = explode(',', $val);
                    $val   = trim($parts[0]);
                }
                return $val;
            }
        }

        return 'unknown';
    }

    /**
     * Truncate ClamAV output message for log safety.
     */
    private static function truncateLogMessage(string $msg, int $max): string
    {
        if (mb_strlen($msg, 'UTF-8') <= $max) {
            return $msg;
        }
        return mb_substr($msg, 0, $max, 'UTF-8') . '…';
    }
}
