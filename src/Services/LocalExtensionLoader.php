<?php

namespace LaveroAdmin\Admin\Marketplace\Services;

use Illuminate\Contracts\Foundation\Application;

class LocalExtensionLoader
{
    protected static array $registeredDirs = [];

    /**
     * Preferred install directory: config('admin.extension_dir'), usually app/Admin/Extensions.
     */
    public static function appExtensionsPath(?string $key = null): string
    {
        $base = '';

        try {
            $configured = config('admin.extension_dir');
            if (is_string($configured) && $configured !== '') {
                $base = $configured;
            }
        } catch (\Throwable) {
            $base = '';
        }

        if ($base === '') {
            $base = app_path('Admin/Extensions');
        }

        return static::joinKey(rtrim($base, '/\\'), $key);
    }

    /**
     * Fallback directory used when app/Admin/Extensions cannot be created or written.
     */
    public static function storagePath(?string $key = null): string
    {
        return static::joinKey(rtrim(storage_path('app/lavero-extensions'), '/\\'), $key);
    }

    /**
     * @return array<int, string>
     */
    public static function managedBases(): array
    {
        return array_values(array_unique(array_filter([
            static::appExtensionsPath(),
            static::storagePath(),
        ])));
    }

    public static function sanitizeKey(string $key): ?string
    {
        $key = preg_replace('/[^a-zA-Z0-9_-]/', '', $key) ?? '';
        if ($key === '' || strlen($key) > 64) {
            return null;
        }

        return $key;
    }

    public static function isSafeZipEntry(string $name): bool
    {
        if ($name === '' || str_contains($name, "\0")) {
            return false;
        }

        $normalized = str_replace('\\', '/', $name);
        if (str_starts_with($normalized, '/') || preg_match('#\A[a-zA-Z]:#', $normalized) === 1) {
            return false;
        }

        foreach (explode('/', $normalized) as $part) {
            if ($part === '..') {
                return false;
            }
        }

        return true;
    }

    public static function isExtensionDir(string $dir): bool
    {
        return is_dir($dir) && (is_file($dir.'/composer.json') || is_file($dir.'/extension.json'));
    }

    public static function isLocallyInstalled(string $key): bool
    {
        return static::installedDirectory($key) !== null;
    }

    public static function installedDirectory(string $key): ?string
    {
        foreach (static::installedDirectories($key) as $dir) {
            return $dir;
        }

        return null;
    }

    /**
     * App directory first, then the storage fallback. Both can exist during a move.
     *
     * @return array<int, string>
     */
    public static function installedDirectories(string $key): array
    {
        $safe = static::sanitizeKey($key);
        if ($safe === null) {
            return [];
        }

        $dirs = [];
        foreach ([static::appExtensionsPath($safe), static::storagePath($safe)] as $dir) {
            if (static::isExtensionDir($dir)) {
                $dirs[] = $dir;
            }
        }

        return $dirs;
    }

    public static function getManifest(string $key): ?array
    {
        $dir = static::installedDirectory($key);
        if ($dir === null) {
            return null;
        }

        $file = $dir.'/extension.json';
        if (!is_file($file)) {
            return null;
        }

        $data = json_decode((string) file_get_contents($file), true);

        return is_array($data) ? $data : null;
    }

    /**
     * Where the next ZIP install should go, without creating directories.
     *
     * @return array{location: string, label: string, fallback: bool}
     */
    public static function describePreferredTarget(): array
    {
        if (static::canCreateOrWrite(static::appExtensionsPath())) {
            return [
                'location' => 'app',
                'label'    => static::locationLabel('app'),
                'fallback' => false,
            ];
        }

        return [
            'location' => 'storage',
            'label'    => static::locationLabel('storage'),
            'fallback' => true,
        ];
    }

    /**
     * Directory for a new install or update.
     * Prefers app/Admin/Extensions. Falls back to storage when that tree is not writable.
     * An existing copy in app/Admin/Extensions that cannot be replaced is an error:
     * a second copy in storage would stay unused because the app copy is loaded first.
     *
     * @return array{dir: string, location: string, fallback: bool, remove_after: ?string}
     */
    public static function resolveInstallTarget(string $key): array
    {
        $safe = static::sanitizeKey($key);
        if ($safe === null) {
            throw new \InvalidArgumentException('Invalid extension key.');
        }

        $appDir = static::appExtensionsPath($safe);
        $storageDir = static::storagePath($safe);
        $appInstalled = static::isExtensionDir($appDir);

        if ($appInstalled && !static::canCreateOrWrite($appDir)) {
            throw new \RuntimeException("Extension [{$safe}] is installed in {$appDir}, but that directory is not writable.");
        }

        if (static::canCreateOrWrite(static::appExtensionsPath())) {
            if (!static::ensureWritableDirectory(static::appExtensionsPath())) {
                throw new \RuntimeException('Failed to create '.static::appExtensionsPath());
            }

            return [
                'dir'          => $appDir,
                'location'     => 'app',
                'fallback'     => false,
                'remove_after' => static::isExtensionDir($storageDir) ? $storageDir : null,
            ];
        }

        if (!static::ensureWritableDirectory(static::storagePath())) {
            throw new \RuntimeException('Neither app/Admin/Extensions nor storage/app/lavero-extensions is writable.');
        }

        return [
            'dir'          => $storageDir,
            'location'     => 'storage',
            'fallback'     => true,
            'remove_after' => null,
        ];
    }

    public static function locationForDirectory(string $dir): string
    {
        $app = static::appExtensionsPath();
        if ($app !== '' && static::pathInside($dir, $app)) {
            return 'app';
        }

        return 'storage';
    }

    public static function locationLabel(string $location): string
    {
        if ($location === 'app') {
            $path = static::normalize(static::appExtensionsPath());
            $base = static::normalize(function_exists('base_path') ? base_path() : '');
            if ($base !== '' && ($path === $base || str_starts_with($path, $base.'/'))) {
                return ltrim(substr($path, strlen($base)), '/');
            }

            return 'app/Admin/Extensions';
        }

        return 'storage/app/lavero-extensions';
    }

    public static function canCreateOrWrite(string $dir): bool
    {
        if ($dir === '' || $dir === dirname($dir)) {
            return false;
        }

        if (is_dir($dir)) {
            return is_writable($dir);
        }

        $parent = dirname($dir);
        if (is_dir($parent)) {
            return is_writable($parent);
        }

        return static::canCreateOrWrite($parent);
    }

    public static function ensureWritableDirectory(string $dir): bool
    {
        if ($dir === '') {
            return false;
        }

        if (is_dir($dir)) {
            return is_writable($dir);
        }

        if (!@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return false;
        }

        return is_writable($dir);
    }

    public static function pathInside(string $path, string $base): bool
    {
        $path = rtrim(static::normalize($path), '/');
        $base = rtrim(static::normalize($base), '/');
        if ($path === '' || $base === '') {
            return false;
        }

        return $path === $base || str_starts_with($path, $base.'/');
    }

    public static function isDeletablePath(string $dir): bool
    {
        $real = realpath($dir);
        if ($real === false) {
            return false;
        }

        $temp = realpath(sys_get_temp_dir());
        if (is_string($temp) && static::pathInside($real, $temp)) {
            $normalized = static::normalize($real);

            return str_contains($normalized, '/lavero_ext_');
        }

        foreach (static::managedBases() as $base) {
            $baseReal = realpath($base);
            if (!is_string($baseReal)) {
                continue;
            }
            if (static::pathInside($real, $baseReal) && static::normalize($real) !== static::normalize($baseReal)) {
                return true;
            }
        }

        return false;
    }

    public static function registerAll(Application $app): void
    {
        $seen = [];

        foreach (static::managedBases() as $base) {
            if (!is_dir($base)) {
                continue;
            }

            $dirs = glob($base.'/*', GLOB_ONLYDIR) ?: [];
            foreach ($dirs as $dir) {
                $name = basename($dir);
                if (isset($seen[$name]) || preg_match('/\.(new|bak)\.[a-f0-9]+$/', $name) === 1) {
                    continue;
                }
                if (!static::isExtensionDir($dir)) {
                    continue;
                }

                $seen[$name] = true;

                try {
                    static::registerExtension($app, $dir);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }
    }

    public static function registerExtension(Application $app, string $dir): void
    {
        $realDir = realpath($dir) ?: $dir;
        if (isset(static::$registeredDirs[$realDir])) {
            return;
        }

        $composerFile = $realDir.'/composer.json';
        if (!is_file($composerFile)) {
            return;
        }

        $composer = json_decode((string) file_get_contents($composerFile), true);
        if (!is_array($composer)) {
            return;
        }

        static::$registeredDirs[$realDir] = true;

        $psr4 = (array) ($composer['autoload']['psr-4'] ?? []);
        if ($psr4 !== []) {
            spl_autoload_register(static function (string $class) use ($psr4, $realDir): void {
                foreach ($psr4 as $prefix => $relativePaths) {
                    if (!str_starts_with($class, (string) $prefix)) {
                        continue;
                    }

                    $relativeClass = substr($class, strlen((string) $prefix));
                    foreach ((array) $relativePaths as $relativePath) {
                        $subPath = str_replace('\\', '/', trim((string) $relativePath, '/\\'));
                        if (str_contains($subPath, '../') || str_starts_with($subPath, '/')) {
                            continue;
                        }

                        $file = $realDir
                            .($subPath !== '' ? DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $subPath) : '')
                            .DIRECTORY_SEPARATOR
                            .str_replace('\\', DIRECTORY_SEPARATOR, $relativeClass)
                            .'.php';

                        if (!is_file($file)) {
                            continue;
                        }

                        $realFile = realpath($file);
                        if ($realFile !== false && static::pathInside($realFile, $realDir)) {
                            require_once $realFile;

                            return;
                        }
                    }
                }
            });
        }

        $files = (array) ($composer['autoload']['files'] ?? []);
        foreach ($files as $relFile) {
            $rel = str_replace('\\', '/', ltrim((string) $relFile, '/\\'));
            if ($rel === '' || str_contains($rel, '../') || str_starts_with($rel, '/')) {
                continue;
            }

            $full = $realDir.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $rel);
            $realFile = is_file($full) ? realpath($full) : false;
            if ($realFile !== false && static::pathInside($realFile, $realDir)) {
                require_once $realFile;
            }
        }

        $providers = (array) ($composer['extra']['laravel']['providers'] ?? []);
        foreach ($providers as $provider) {
            if (is_string($provider) && class_exists($provider)) {
                $app->register($provider);
            }
        }
    }

    protected static function joinKey(string $base, ?string $key): string
    {
        if ($key === null || $key === '') {
            return $base;
        }

        $safe = static::sanitizeKey($key);
        if ($safe === null) {
            throw new \InvalidArgumentException('Invalid extension key.');
        }

        return $base.DIRECTORY_SEPARATOR.$safe;
    }

    protected static function normalize(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        if (DIRECTORY_SEPARATOR === '\\') {
            $path = strtolower($path);
        }

        return $path;
    }
}
