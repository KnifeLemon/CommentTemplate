<?php

namespace KnifeLemon\CommentTemplate;

/**
 * DirectiveGuard keeps template directives from being injected through data.
 *
 * Directives are processed on the HTML that PHP has already produced, so text that comes
 * from data (a user name, a JSON blob, saved HTML) can look exactly like a directive.
 * Left alone, `<!--@echo(...)-->` from data would run as PHP code and `<!--@base64(../../.env)-->`
 * would read files outside the template directory.
 *
 * Two rules close that:
 * - A directive is "trusted" only when its exact text appears in a template file that was
 *   loaded from the skin path. Data never comes from those files.
 * - Paths given to file directives must stay inside the base directory (no `..`, no escaping
 *   through links), and untrusted `@asset` may only copy plain web files.
 */
final class DirectiveGuard
{
    /**
     * Extensions an untrusted `@asset` may copy (code and config files never qualify)
     */
    public const SAFE_ASSET_EXTENSIONS = [
        'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'svg', 'ico', 'bmp',
        'woff', 'woff2', 'ttf', 'otf', 'eot',
        'css', 'js', 'map',
        'mp4', 'webm', 'mp3', 'ogg', 'wav',
        'pdf', 'txt',
    ];

    /**
     * Directive tokens per source file, keyed by path then modification time
     *
     * @var array<string, array{mtime: int, tokens: array<string, true>}>
     */
    private static array $fileTokens = [];

    /**
     * Every directive token written in template files loaded so far in this process
     *
     * @param string $skinPath Template directory
     * @param array $patterns Engine::PATTERN
     * @return array<string, true> token => true
     */
    public static function trustedTokens(string $skinPath, array $patterns): array
    {
        $base = self::normalizeDir($skinPath);
        if ($base === '') {
            return [];
        }
        $trusted = [];
        foreach (get_included_files() as $file) {
            if (self::isInside($base, $file) === false) {
                continue;
            }
            $mtime = (int)@filemtime($file);
            if (isset(self::$fileTokens[$file]) === false || self::$fileTokens[$file]['mtime'] !== $mtime) {
                $source = @file_get_contents($file);
                self::$fileTokens[$file] = [
                    'mtime'  => $mtime,
                    'tokens' => is_string($source) === true ? self::tokensIn($source, $patterns) : [],
                ];
            }
            $trusted += self::$fileTokens[$file]['tokens'];
        }
        return $trusted;
    }

    /**
     * Directive tokens written in a piece of source text
     *
     * @param string $source Template source
     * @param array $patterns Engine::PATTERN
     * @return array<string, true>
     */
    public static function tokensIn(string $source, array $patterns): array
    {
        $tokens = [];
        foreach ($patterns as $name => $pattern) {
            if ($name === 'echo') {
                continue;
            }
            if (preg_match_all($pattern, $source, $matches) > 0) {
                foreach ($matches[0] as $token) {
                    $tokens[$token] = true;
                }
            }
        }
        foreach (EchoProcessor::findDirectives($source) as $directive) {
            $tokens[$directive['token']] = true;
        }
        return $tokens;
    }

    /**
     * Resolve a directive path inside a base directory
     *
     * @param string $baseDir Directory the path must stay inside
     * @param string $relative Path written in the directive
     * @return string|null Real path, or null when it does not exist or leaves the base directory
     */
    public static function resolveInside(string $baseDir, string $relative): ?string
    {
        if (self::hasTraversal($relative) === true) {
            return null;
        }
        $base = self::normalizeDir($baseDir);
        if ($base === '') {
            return null;
        }
        $real = realpath($base . DIRECTORY_SEPARATOR . ltrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relative), DIRECTORY_SEPARATOR));
        if ($real === false || self::isInside($base, $real) === false) {
            return null;
        }
        return $real;
    }

    /**
     * Whether a file path is inside a base directory (both already resolved)
     */
    public static function isInside(string $baseDir, string $path): bool
    {
        $base = rtrim($baseDir, '/\\') . DIRECTORY_SEPARATOR;
        if (DIRECTORY_SEPARATOR === '\\') {
            return stripos($path, $base) === 0;
        }
        return strpos($path, $base) === 0;
    }

    /**
     * Whether a path has `..` segments, a NUL byte or a stream wrapper
     */
    public static function hasTraversal(string $path): bool
    {
        if ($path === '' || strpos($path, "\0") !== false || strpos($path, '://') !== false) {
            return true;
        }
        foreach (preg_split('#[/\\\\]+#', $path) as $segment) {
            if ($segment === '..') {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether an untrusted `@asset` may copy this file
     */
    public static function isSafeAssetPath(string $path): bool
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        return in_array($extension, self::SAFE_ASSET_EXTENSIONS, true);
    }

    private static function normalizeDir(string $dir): string
    {
        $real = realpath($dir);
        return $real === false ? '' : rtrim($real, '/\\');
    }
}
