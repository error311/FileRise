<?php
// public/webdav.php

// WebDAV uses only HTTP Basic credentials, independent of browser login state.
define('FR_WEBDAV_REQUEST', true);

// ─── 0) Forward Basic auth into PHP_AUTH_* for every HTTP verb ─────────────
if (
    empty($_SERVER['PHP_AUTH_USER'])
 && !empty($_SERVER['HTTP_AUTHORIZATION'])
 && preg_match('#Basic\s+(.*)$#i', $_SERVER['HTTP_AUTHORIZATION'], $m)
) {
    [$u, $p] = explode(':', base64_decode($m[1]), 2) + ['', ''];
    $_SERVER['PHP_AUTH_USER'] = $u;
    $_SERVER['PHP_AUTH_PW']   = $p;
}


// ─── 1) Bootstrap & load models ─────────────────────────────────────────────
require_once __DIR__ . '/../config/config.php';        // UPLOAD_DIR, META_DIR, loadUserPermissions(), etc.
require_once __DIR__ . '/../vendor/autoload.php';      // Composer & SabreDAV
require_once __DIR__ . '/../src/lib/ACL.php';          // ACL checks
require_once __DIR__ . '/../src/webdav/CurrentUser.php';

// ─── 1.1) Global WebDAV feature toggle ──────────────────────────────────────
$adminConfig  = \FileRise\Domain\AdminModel::getConfig();
$enableWebDAV = isset($adminConfig['enableWebDAV']) && $adminConfig['enableWebDAV'];
if (!$enableWebDAV) {
    header('HTTP/1.1 403 Forbidden');
    echo 'WebDAV access is currently disabled by administrator.';
    exit;
}

// ─── 2) Load WebDAV directory implementation (ACL-aware) ────────────────────
require_once __DIR__ . '/../src/webdav/FileRiseDirectory.php';

use Sabre\DAV\Server;
use Sabre\DAV\Auth\Backend\BasicCallBack;
use Sabre\DAV\Auth\Plugin          as AuthPlugin;
use Sabre\DAV\Locks\Plugin         as LocksPlugin;
use Sabre\DAV\Locks\Backend\File   as LocksFileBackend;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;
use FileRise\WebDAV\FileRiseDirectory;
use FileRise\WebDAV\FileRiseFile;
use FileRise\WebDAV\CurrentUser;

// ─── 3) HTTP-Basic backend (delegates to your AuthModel) ────────────────────
$authBackend = new BasicCallBack(function(string $user, string $pass) {
    return \FileRise\Domain\AuthModel::authenticateWebDav($user, $pass);
});
$authPlugin = new AuthPlugin($authBackend, 'FileRise');

// ─── 4) Resolve authenticated user + perms ──────────────────────────────────
$user = $_SERVER['PHP_AUTH_USER'] ?? '';
if ($user === '') {
    header('HTTP/1.1 401 Unauthorized');
    header('WWW-Authenticate: Basic realm="FileRise"');
    echo 'Authentication required.';
    exit;
}

$perms   = is_callable('loadUserPermissions') ? (loadUserPermissions($user) ?: []) : [];
$isAdmin = (\FileRise\Domain\AuthModel::getUserRole($user) === '1');
$perms['admin'] = $isAdmin;
$perms['isAdmin'] = $isAdmin;
$perms['role'] = $isAdmin ? '1' : '0';

// set for metadata attribution in WebDAV writes
CurrentUser::set($user);

// ─── 5) Mount the real uploads root; ACL filters everything at node level ───
$rootPath = rtrim(UPLOAD_DIR, '/\\');
$rootNode = new FileRiseDirectory($rootPath, $user, $isAdmin, $perms);

$server = new Server($rootNode);

// Keep DAV metadata intact, but prevent browsers from rendering uploaded files on the app origin.
$protectDownload = static function (RequestInterface $request, ResponseInterface $response): void {
    if (!in_array($response->getStatus(), [200, 206], true) || $response->getHeader('X-Sabre-Real-Status') !== null) {
        return;
    }
    $name = basename($request->getPath());
    $response->setHeader('Content-Type', 'application/octet-stream');
    $response->setHeader('Content-Disposition', "attachment; filename*=UTF-8''" . rawurlencode($name));
    $response->setHeader('X-Content-Type-Options', 'nosniff');
    $response->setHeader('Content-Security-Policy', "sandbox; default-src 'none'; frame-ancestors 'none'");
    $response->setHeader('Cache-Control', 'private, no-store');
};
$server->on('afterMethod:GET', $protectDownload);
$server->on('afterMethod:HEAD', $protectDownload);

// Auth + Locks
$server->addPlugin($authPlugin);
$server->addPlugin(
    new LocksPlugin(
        new LocksFileBackend(sys_get_temp_dir() . '/sabre-locksdb')
    )
);

// A lock changes DAV write availability, so read access alone is insufficient.
// Priority 20 runs after Sabre's authentication listener (priority 10).
$authorizeLock = static function (RequestInterface $request) use ($server): void {
    try {
        $node = $server->tree->getNodeForPath($request->getPath());
    } catch (NotFound $e) {
        // LOCK may create a new empty file. Existing createFile()/put() checks
        // enforce Upload, account restrictions and filename policy for that path.
        return;
    }

    if ($node instanceof FileRiseFile || $node instanceof FileRiseDirectory) {
        $node->assertLockAuthorized();
        return;
    }

    throw new Forbidden('Locking is not allowed for this resource');
};
$server->on('beforeMethod:LOCK', $authorizeLock, 20);
$server->on('beforeMethod:UNLOCK', $authorizeLock, 20);

// Keep source and Destination URLs in the same namespace behind subpath proxies.
\FileRise\WebDAV\RequestPath::configure(
    $server,
    (string)FR_BASE_PATH,
    is_dir($rootPath . DIRECTORY_SEPARATOR . 'uploads')
);

// Execute
$server->exec();
