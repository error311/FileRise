<?php

declare(strict_types=1);

namespace FileRise\Support;

final class LogicalPathPolicy
{
    private const MAX_DECODE_PASSES = 3;

    public const SEVEN_ZIP_QUOTE_ERROR = '7z downloads cannot include filenames with double quotes. Choose ZIP instead.';

    public static function fileNameError($name, string $fallback = 'Invalid file name.'): string
    {
        if (is_string($name) && $name !== trim($name, ' ')) {
            return 'File names cannot start or end with spaces for this operation. Rename the file and try again.';
        }
        return $fallback;
    }

    /** A file selection must identify the same metadata key and storage object. */
    public static function isSafeFileName(string $name): bool
    {
        return $name === trim($name) && self::isExistingFileName($name);
    }

    /** Existing local files may have outer spaces. Verify the literal entry before opening it. */
    public static function isExistingFileName(string $name): bool
    {
        $base = trim($name, ' ');
        return $base !== '' && $base !== '.' && $base !== '..'
            && preg_match(REGEX_FILE_NAME, $name) === 1;
    }

    public static function isSafeFolder(string $folder): bool
    {
        $folder = trim($folder);
        if ($folder === '' || $folder === 'root') {
            return true;
        }

        if (self::hasUnsafeDotSegments($folder)) {
            return false;
        }

        return preg_match(REGEX_FOLDER_NAME, $folder) === 1;
    }

    public static function hasUnsafeDotSegments(string $path): bool
    {
        $candidate = str_replace('\\', '/', trim($path));

        for ($pass = 0; $pass <= self::MAX_DECODE_PASSES; $pass++) {
            foreach (explode('/', $candidate) as $segment) {
                if ($segment === '.' || $segment === '..') {
                    return true;
                }
            }

            $decoded = rawurldecode($candidate);
            if ($decoded === $candidate) {
                break;
            }
            $candidate = str_replace('\\', '/', $decoded);
        }

        return false;
    }
}
