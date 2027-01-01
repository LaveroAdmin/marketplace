<?php

namespace LaveroAdmin\Admin\Marketplace\Services;

use Composer\InstalledVersions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use LaveroAdmin\Admin\Admin;
use Symfony\Component\Process\Process;

class MarketplaceService
{
    protected CompatibilityChecker $compatibilityChecker;

    protected ?bool $composerAvailable = null;

    public function __construct(?CompatibilityChecker $checker = null)
    {
        $this->compatibilityChecker = $checker ?: new CompatibilityChecker();
    }

    /**
     * Get configured repositories list.
     *
     * @return array
     */
    public function getRepositories(): array
    {
        $repos = config('admin.extensions.marketplace.repositories', null);
        if (is_null($repos)) {
            $repos = config('admin.marketplace.repositories', null);
        }

        if (!is_array($repos) || empty($repos)) {
            $repos = [
                'official' => [
                    'name'      => 'Official Repository',
                    'type'      => 'remote',
                    'url'       => 'https://raw.githubusercontent.com/LaveroAdmin/marketplace/master/repository.json',
                    'cache_ttl' => 3600,
                ],
            ];

            $local = base_path('../../packages/lavero-admin/extensions');
            if (is_dir($local)) {
                $repos['local'] = [
                    'name' => 'Local Development',
                    'type' => 'local',
                    'path' => $local,
                ];
            }
        }

        return $repos;
    }

    /**
     * Clear repository caches and refresh extensions list.
     *
     * @return array
     */
    public function refreshRepositories(): array
    {
        $repos = $this->getRepositories();
        foreach ($repos as $key => $cfg) {
            $cacheKey = 'lavero_marketplace_repo_' . md5($key . json_encode($cfg));
            Cache::forget($cacheKey);
        }

        return $this->getExtensionsList(true);
    }

    /**
     * Get all extensions aggregated from all repositories with compatibility and installation info.
     *
     * @param bool $forceRefresh
     * @return array
     */
    public function getExtensionsList(bool $forceRefresh = false): array
    {
        $repos = $this->getRepositories();
        $aggregated = [];

        foreach ($repos as $repoKey => $repoConfig) {
            $packages = $this->fetchRepositoryPackages($repoKey, $repoConfig, $forceRefresh);
            foreach ($packages as $pkg) {
                if (!is_array($pkg)) {
                    continue;
                }

                $key = $this->extensionKey($pkg);
                if ($key === null) {
                    continue;
                }
                $pkg['key'] = $key;

                // If already seen, later repositories (e.g. local) can override or enrich earlier ones
                if (isset($aggregated[$key])) {
                    $aggregated[$key] = array_replace_recursive($aggregated[$key], $pkg);
                } else {
                    $aggregated[$key] = $pkg;
                }
                $aggregated[$key]['repository'] = $repoKey;
                $aggregated[$key]['repository_name'] = $repoConfig['name'] ?? ucfirst($repoKey);
            }
        }

        // If no packages found from repositories (e.g. offline and no local path), load bundled repository
        if (empty($aggregated)) {
            $bundled = $this->loadBundledRepository();
            foreach ($bundled as $pkg) {
                if (!is_array($pkg)) {
                    continue;
                }

                $key = $this->extensionKey($pkg);
                if ($key === null) {
                    continue;
                }
                $pkg['key'] = $key;
                $pkg['repository'] = 'bundled';
                $pkg['repository_name'] = 'Bundled Offline Repository';
                $aggregated[$key] = $pkg;
            }
        }

        $items = [];
        $locale = app()->getLocale();
        $preferredTarget = LocalExtensionLoader::describePreferredTarget();

        foreach ($aggregated as $key => $meta) {
            $packageName = $meta['name'] ?? '';
            $remoteVersion = (string) ($meta['version'] ?? '1.0.0');

            // 1. Try to load local or vendor extension.json manifest for latest local info
            $localManifest = $this->loadManifest($key, $packageName);
            if (!empty($localManifest)) {
                $meta = array_replace_recursive($meta, $localManifest);
            }

            // 2. Multilingual localization
            $meta = $this->localizeManifest($meta, $locale);

            // 3. Installed status & installed version
            $isInstalled = false;
            $version = $meta['version'] ?? $remoteVersion;
            $installedViaZip = LocalExtensionLoader::isLocallyInstalled($key);
            $installLocation = null;

            if ($installedViaZip) {
                $isInstalled = true;
                $installedDir = LocalExtensionLoader::installedDirectory($key);
                if (is_string($installedDir)) {
                    $installLocation = LocalExtensionLoader::locationForDirectory($installedDir);
                }
                $zipManifest = LocalExtensionLoader::getManifest($key);
                if (!empty($zipManifest['version'])) {
                    $version = (string) $zipManifest['version'];
                }
            } elseif (class_exists(InstalledVersions::class)) {
                $installedPkg = null;
                if (!empty($packageName) && InstalledVersions::isInstalled($packageName)) {
                    $installedPkg = $packageName;
                } elseif (InstalledVersions::isInstalled("laveroadmin/{$key}")) {
                    $installedPkg = "laveroadmin/{$key}";
                }

                if ($installedPkg !== null) {
                    $isInstalled = true;
                    $pretty = (string) (InstalledVersions::getPrettyVersion($installedPkg) ?: '');
                    if ($pretty !== '' && preg_match('/^v?\d+\.\d+/', $pretty)) {
                        $version = $pretty;
                    } else {
                        $vendorManifest = $this->loadVendorManifest($installedPkg);
                        if (!empty($vendorManifest['version'])) {
                            $version = (string) $vendorManifest['version'];
                        } elseif ($pretty !== '') {
                            $version = $pretty;
                        }
                    }
                }
            }

            $cleanInstalled = ltrim((string) $version, 'vV');
            $cleanRemote = ltrim($remoteVersion, 'vV');
            $hasUpdate = $isInstalled
                && preg_match('/^\d+\.\d+/', $cleanInstalled)
                && preg_match('/^\d+\.\d+/', $cleanRemote)
                && version_compare($cleanRemote, $cleanInstalled, '>');

            // 4. Enabled status in admin
            $isEnabled = array_key_exists($key, Admin::$extensions)
                || array_key_exists(basename(str_replace('-', '_', $key)), Admin::$extensions)
                || (config("admin.extensions.{$key}.enable") !== false && $isInstalled);

            // 5. Compatibility check
            $compatCheck = $this->compatibilityChecker->check($meta['compatibility'] ?? [], $locale);

            $meta['title'] = is_scalar($meta['title'] ?? null) ? (string) $meta['title'] : $key;
            $meta['description'] = is_scalar($meta['description'] ?? null) ? (string) $meta['description'] : '';
            $meta['category'] = is_scalar($meta['category'] ?? null) ? (string) $meta['category'] : 'tools';
            $meta['name'] = is_scalar($meta['name'] ?? null) ? (string) $meta['name'] : $key;
            $meta['icon'] = (is_string($meta['icon'] ?? null) && preg_match('/\A[a-zA-Z0-9_-]+(?:\s+[a-zA-Z0-9_-]+)*\z/', $meta['icon']) === 1)
                ? $meta['icon']
                : 'icon-puzzle-piece';
            $meta['github'] = $this->safeHttpUrl($meta['github'] ?? '');
            if (isset($meta['author']) && is_array($meta['author'])) {
                $meta['author']['name'] = is_scalar($meta['author']['name'] ?? null) ? (string) $meta['author']['name'] : '';
                $meta['author']['url'] = $this->safeHttpUrl($meta['author']['url'] ?? '');
                $email = is_scalar($meta['author']['email'] ?? null) ? (string) $meta['author']['email'] : '';
                $meta['author']['email'] = filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
            }

            $items[$key] = array_merge($meta, [
                'key'                    => $key,
                'installed'              => $isInstalled,
                'version'                => (string) $version,
                'latest_version'         => $remoteVersion,
                'enabled'                => $isEnabled,
                'compatibility'          => $compatCheck,
                'has_update'             => $hasUpdate,
                'publishable'            => $isInstalled ? $this->getPublishableGroups($key) : [],
                'install_driver'         => $installedViaZip ? 'zip' : ($this->canUseComposer() ? 'composer' : 'zip'),
                'install_location'       => $installLocation,
                'install_location_label' => $installLocation ? LocalExtensionLoader::locationLabel($installLocation) : null,
                'install_target_label'   => $preferredTarget['label'],
            ]);
        }

        return $items;
    }

    /**
     * Fetch packages from a single repository definition.
     *
     * @param string $repoKey
     * @param array $config
     * @param bool $forceRefresh
     * @return array
     */
    protected function fetchRepositoryPackages(string $repoKey, array $config, bool $forceRefresh = false): array
    {
        $type = $config['type'] ?? 'remote';
        $cacheKey = 'lavero_marketplace_repo_' . md5($repoKey . json_encode($config));
        $cacheTtl = (int) ($config['cache_ttl'] ?? 3600);

        if (!$forceRefresh) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }
        }

        $packages = [];

        try {
            if ($type === 'local') {
                $path = $config['path'] ?? '';
                if ($path && is_dir($path)) {
                    $dirs = glob($path . '/*', GLOB_ONLYDIR) ?: [];
                    foreach ($dirs as $dir) {
                        $manifestFile = $dir . '/extension.json';
                        if (file_exists($manifestFile)) {
                            $data = json_decode((string) @file_get_contents($manifestFile), true);
                            if (is_array($data)) {
                                $data['key'] = $data['key'] ?? basename($dir);
                                $packages[] = $data;
                            }
                        }
                    }
                }
            } elseif ($type === 'remote') {
                $url = $config['url'] ?? '';
                if ($url) {
                    $response = Http::timeout(8)
                        ->withHeaders(['User-Agent' => 'LaveroAdmin-Marketplace'])
                        ->get($url);
                    if ($response->successful()) {
                        $packages = $this->normalizePackageList($response->json());
                    }
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }

        if (!empty($packages)) {
            Cache::put($cacheKey, $packages, $cacheTtl);
        }

        return $packages;
    }

    /**
     * Load bundled repository.json shipped with marketplace extension.
     *
     * @return array
     */
    protected function loadBundledRepository(): array
    {
        $bundledPath = __DIR__ . '/../../repository.json';
        if (file_exists($bundledPath)) {
            $content = (string) @file_get_contents($bundledPath);
            $json = json_decode($content, true);

            return $this->normalizePackageList($json);
        }

        return [];
    }

    /**
     * Localize fields with multilingual fallback.
     *
     * @param array $data
     * @param string|null $locale
     * @return array
     */
    protected function localizeManifest(array $data, ?string $locale = null): array
    {
        $locale = $locale ?: app()->getLocale();

        if (isset($data['title'])) {
            $data['title'] = $this->resolveLocaleValue($data['title'], $locale);
        }

        if (isset($data['description'])) {
            $data['description'] = $this->resolveLocaleValue($data['description'], $locale);
        }

        if (isset($data['setup']) && is_array($data['setup'])) {
            if (isset($data['setup']['requirements'])) {
                $data['setup']['requirements'] = $this->resolveLocaleValue($data['setup']['requirements'], $locale);
            }
            if (isset($data['setup']['notes'])) {
                $data['setup']['notes'] = $this->resolveLocaleValue($data['setup']['notes'], $locale);
            }
            if (isset($data['setup']['commands']) && is_array($data['setup']['commands'])) {
                foreach ($data['setup']['commands'] as &$cmd) {
                    if (is_array($cmd) && isset($cmd['desc'])) {
                        $cmd['desc'] = $this->resolveLocaleValue($cmd['desc'], $locale);
                    }
                }
            }
        }

        return $data;
    }

    /**
     * Resolve localized value from array, falling back to 'en' or first value.
     *
     * @param mixed $value
     * @param string $locale
     * @return mixed
     */
    protected function resolveLocaleValue($value, string $locale)
    {
        if (is_array($value)) {
            if (isset($value[$locale])) {
                return $value[$locale];
            }
            if (isset($value['en'])) {
                return $value['en'];
            }
            if (!empty($value) && !array_is_list($value)) {
                return reset($value);
            }
        }

        return $value;
    }

    protected function loadVendorManifest(string $packageName): ?array
    {
        if (!$this->isValidPackageName($packageName)) {
            return null;
        }

        $path = base_path("vendor/{$packageName}/extension.json");
        if (!is_file($path)) {
            return null;
        }

        $json = json_decode((string) @file_get_contents($path), true);

        return is_array($json) ? $json : null;
    }

    /**
     * Search candidate paths for an extension manifest.
     *
     * @param string $key
     * @param string $packageName
     * @return array|null
     */
    protected function loadManifest(string $key, string $packageName): ?array
    {
        $candidatePaths = [];
        foreach (LocalExtensionLoader::installedDirectories($key) as $dir) {
            $candidatePaths[] = $dir.'/extension.json';
        }
        $candidatePaths[] = LocalExtensionLoader::appExtensionsPath($key).'/extension.json';
        $candidatePaths[] = LocalExtensionLoader::storagePath($key).'/extension.json';
        if ($this->isValidPackageName($packageName)) {
            $candidatePaths[] = base_path("vendor/{$packageName}/extension.json");
        }
        $candidatePaths[] = base_path("../../packages/lavero-admin/extensions/{$key}/extension.json");
        $candidatePaths[] = dirname(__DIR__, 4)."/extensions/{$key}/extension.json";
        $candidatePaths[] = __DIR__."/../../../{$key}/extension.json";

        foreach ($candidatePaths as $path) {
            if (file_exists($path)) {
                $content = @file_get_contents($path);
                if ($content) {
                    $json = json_decode($content, true);
                    if (is_array($json)) {
                        return $json;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Discover registered publishable resource groups for an extension.
     *
     * @param string $key Extension key.
     *
     * @return array<int, array{type: string, tag: string, targets: array<int, string>}>
     */
    public function getPublishableGroups(string $key): array
    {
        $safe = LocalExtensionLoader::sanitizeKey($key);
        if ($safe === null || !class_exists(\Illuminate\Support\ServiceProvider::class)) {
            return [];
        }

        $availableGroups = \Illuminate\Support\ServiceProvider::publishableGroups();
        $basePath = rtrim(str_replace('\\', '/', base_path()), '/').'/';
        $types = ['views', 'lang', 'assets', 'config', 'migrations'];
        $groups = [];

        foreach ($types as $type) {
            $tag = "lavero-admin-{$safe}-{$type}";
            if (!in_array($tag, $availableGroups, true)) {
                continue;
            }

            $paths = \Illuminate\Support\ServiceProvider::pathsToPublish(null, $tag);
            $targets = [];
            foreach (array_values($paths) as $destination) {
                $normalized = str_replace('\\', '/', (string) $destination);
                if (str_starts_with($normalized, $basePath)) {
                    $normalized = substr($normalized, strlen($basePath));
                }
                $targets[] = $normalized;
            }

            $groups[] = [
                'type'    => $type,
                'tag'     => $tag,
                'targets' => array_values(array_unique($targets)),
            ];
        }

        return $groups;
    }

    /**
     * Publish selected resource groups for an installed extension.
     *
     * @param string             $key   Extension key.
     * @param array<int, string> $types Requested resource types (`views`, `lang`, `assets`, `config`, `migrations`).
     * @param bool               $force Overwrite existing published files when true.
     *
     * @return array{status: bool, message: string, output: string}
     */
    public function publishResources(string $key, array $types, bool $force = false): array
    {
        $available = $this->getPublishableGroups($key);
        $allowedByType = [];
        foreach ($available as $group) {
            $allowedByType[$group['type']] = $group;
        }

        $selected = [];
        foreach (array_unique($types) as $type) {
            if (isset($allowedByType[$type])) {
                $selected[] = $allowedByType[$type];
            }
        }

        if ($selected === []) {
            return [
                'status'  => false,
                'message' => trans('lavero-admin-marketplace::marketplace.publish_nothing_selected'),
                'output'  => '',
            ];
        }

        $output = '';
        $publishedViews = false;

        try {
            foreach ($selected as $group) {
                $options = ['--tag' => $group['tag']];
                if ($force) {
                    $options['--force'] = true;
                }

                Artisan::call('vendor:publish', $options);
                $output .= "--- vendor:publish --tag={$group['tag']}" . ($force ? ' --force' : '') . " ---\n";
                $output .= trim(Artisan::output()) . "\n\n";

                if ($group['type'] === 'views') {
                    $publishedViews = true;
                }
            }

            if ($publishedViews) {
                Artisan::call('view:clear');
                $output .= "--- view:clear ---\n" . trim(Artisan::output()) . "\n";
            }

            return [
                'status'  => true,
                'message' => trans('lavero-admin-marketplace::marketplace.published_ok', ['name' => $key]),
                'output'  => trim($output),
            ];
        } catch (\Throwable $e) {
            report($e);

            return [
                'status'  => false,
                'message' => $e->getMessage(),
                'output'  => trim($output . "\n" . $e->getMessage()),
            ];
        }
    }

    /**
     * Run extension lifecycle action.
     *
     * @param string $action
     * @param string $key
     * @return array
     */
    public function runAction(string $action, string $key): array
    {
        $extensions = $this->getExtensionsList();

        if (!isset($extensions[$key])) {
            return [
                'status'  => false,
                'message' => trans('lavero-admin-marketplace::marketplace.unknown_extension', ['key' => $key]),
                'output'  => '',
            ];
        }

        $meta = $extensions[$key];
        $packageName = (string) ($meta['name'] ?? '');
        $baseDir = base_path();
        $installedViaZip = LocalExtensionLoader::isLocallyInstalled($key);
        $useComposer = $this->canUseComposer() && !$installedViaZip;

        if ($useComposer && !$this->isValidPackageName($packageName)) {
            return [
                'status'  => false,
                'message' => trans('lavero-admin-marketplace::marketplace.invalid_package'),
                'output'  => '',
            ];
        }

        $output = '';

        try {
            switch ($action) {
                case 'install':
                    if (!$useComposer) {
                        return $this->installOrUpdateViaZip($key, $meta, 'install');
                    }

                    $res = $this->executeCommand($this->composerArguments('require', $packageName), $baseDir);
                    $output .= $res['output'].PHP_EOL;

                    if ($res['exit_code'] === 0) {
                        $output .= $this->runPostInstallArtisan($key);

                        return [
                            'status'  => true,
                            'message' => trans('lavero-admin-marketplace::marketplace.installed_ok', ['name' => $packageName]),
                            'output'  => $output,
                        ];
                    }

                    return [
                        'status'  => false,
                        'message' => trans('lavero-admin-marketplace::marketplace.composer_require_failed', ['code' => $res['exit_code']]),
                        'output'  => $output,
                    ];

                case 'update':
                    if (!$useComposer) {
                        return $this->installOrUpdateViaZip($key, $meta, 'update');
                    }

                    $res = $this->executeCommand($this->composerArguments('update', $packageName), $baseDir);
                    $output .= $res['output'].PHP_EOL;

                    if ($res['exit_code'] === 0) {
                        $output .= $this->runPostInstallArtisan($key);

                        return [
                            'status'  => true,
                            'message' => trans('lavero-admin-marketplace::marketplace.updated_ok', ['name' => $packageName]),
                            'output'  => $output,
                        ];
                    }

                    return [
                        'status'  => false,
                        'message' => trans('lavero-admin-marketplace::marketplace.composer_update_failed', ['code' => $res['exit_code']]),
                        'output'  => $output,
                    ];

                case 'import':
                    $output .= $this->runPostInstallArtisan($key);

                    return [
                        'status'  => true,
                        'message' => trans('lavero-admin-marketplace::marketplace.imported_ok', ['name' => $key]),
                        'output'  => $output,
                    ];

                case 'remove':
                    if ($installedViaZip) {
                        return $this->removeLocalExtension($key, $packageName);
                    }

                    if (!$this->canUseComposer()) {
                        return [
                            'status'  => false,
                            'message' => trans('lavero-admin-marketplace::marketplace.composer_unavailable'),
                            'output'  => '',
                        ];
                    }

                    $res = $this->executeCommand($this->composerArguments('remove', $packageName), $baseDir);
                    $output .= $res['output'];

                    if ($res['exit_code'] === 0) {
                        return [
                            'status'  => true,
                            'message' => trans('lavero-admin-marketplace::marketplace.removed_ok', ['name' => $packageName]),
                            'output'  => $output,
                        ];
                    }

                    return [
                        'status'  => false,
                        'message' => trans('lavero-admin-marketplace::marketplace.composer_remove_failed', ['code' => $res['exit_code']]),
                        'output'  => $output,
                    ];

                default:
                    return [
                        'status'  => false,
                        'message' => trans('lavero-admin-marketplace::marketplace.unknown_action'),
                        'output'  => '',
                    ];
            }
        } catch (\Throwable $e) {
            report($e);

            return ['status' => false, 'message' => $e->getMessage(), 'output' => $e->getMessage()];
        }
    }

    /**
     * Download and install/update an extension from its ZIP archive (shared-hosting friendly, no Composer/proc_open).
     */
    public function installOrUpdateViaZip(string $key, array $meta, string $action = 'install'): array
    {
        if (!class_exists(\ZipArchive::class)) {
            return [
                'status'  => false,
                'message' => trans('lavero-admin-marketplace::marketplace.zip_required'),
                'output'  => '',
            ];
        }

        $urls = $this->resolveZipUrls($meta);
        if (empty($urls)) {
            return [
                'status'  => false,
                'message' => trans('lavero-admin-marketplace::marketplace.no_download_url', ['key' => $key]),
                'output'  => '',
            ];
        }

        $tmpZip = tempnam(sys_get_temp_dir(), 'lavero_ext_');
        if ($tmpZip === false) {
            return [
                'status'  => false,
                'message' => trans('lavero-admin-marketplace::marketplace.temp_file_failed'),
                'output'  => '',
            ];
        }

        $downloadedFrom = null;
        $log = "ZIP mode ({$action})\n";
        $maxBytes = 80 * 1024 * 1024;

        try {
            foreach ($urls as $url) {
                if ($this->safeHttpUrl($url) === '') {
                    continue;
                }

                file_put_contents($tmpZip, '');
                $log .= "Downloading: {$url}\n";

                try {
                    $response = Http::timeout(120)
                        ->withHeaders(['User-Agent' => 'LaveroAdmin-Marketplace'])
                        ->withOptions(['sink' => $tmpZip, 'allow_redirects' => ['max' => 5]])
                        ->get($url);
                } catch (\Throwable $e) {
                    $log .= $e->getMessage()."\n";
                    continue;
                }

                $size = is_file($tmpZip) ? (int) filesize($tmpZip) : 0;
                if (!$response->successful() || $size < 4 || $size > $maxBytes) {
                    $log .= "Rejected ({$response->status()}, {$size} bytes)\n";
                    continue;
                }

                $head = (string) file_get_contents($tmpZip, false, null, 0, 2);
                if ($head !== 'PK') {
                    $log .= "Rejected: not a ZIP archive\n";
                    continue;
                }

                $downloadedFrom = $url;
                break;
            }

            if ($downloadedFrom === null) {
                return [
                    'status'  => false,
                    'message' => trans('lavero-admin-marketplace::marketplace.download_failed'),
                    'output'  => $log,
                ];
            }

            $result = $this->installFromZipFile($tmpZip, $key);
            $result['output'] = $log.($result['output'] ?? '');

            return $result;
        } finally {
            if (is_file($tmpZip)) {
                @unlink($tmpZip);
            }
        }
    }

    /**
     * Extract an extension ZIP into app/Admin/Extensions/{key} when that directory
     * is writable, otherwise into storage/app/lavero-extensions/{key}.
     * Registers its autoloader/provider and runs migrations + admin:import.
     */
    public function installFromZipFile(string $zipPath, ?string $expectedKey = null): array
    {
        if (!class_exists(\ZipArchive::class)) {
            return [
                'status'  => false,
                'message' => trans('lavero-admin-marketplace::marketplace.zip_required'),
                'output'  => '',
            ];
        }

        $zip = new \ZipArchive();
        $zipOpen = false;
        $tmpExtract = sys_get_temp_dir().DIRECTORY_SEPARATOR.'lavero_ext_extract_'.bin2hex(random_bytes(8));

        try {
            if ($zip->open($zipPath) !== true) {
                return [
                    'status'  => false,
                    'message' => trans('lavero-admin-marketplace::marketplace.open_zip_failed'),
                    'output'  => '',
                ];
            }
            $zipOpen = true;

            $maxEntries = (int) config('admin.extensions.marketplace.max_zip_entries', 5000);
            $maxUncompressedBytes = (int) config('admin.extensions.marketplace.max_zip_uncompressed_bytes', 150 * 1024 * 1024);

            if ($zip->numFiles > $maxEntries) {
                return [
                    'status'  => false,
                    'message' => trans('lavero-admin-marketplace::marketplace.archive_too_large'),
                    'output'  => "Too many archive entries ({$zip->numFiles}).",
                ];
            }

            $totalUncompressed = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = is_array($stat) ? (string) ($stat['name'] ?? '') : (string) $zip->getNameIndex($i);
                if (!LocalExtensionLoader::isSafeZipEntry($name)) {
                    return [
                        'status'  => false,
                        'message' => trans('lavero-admin-marketplace::marketplace.archive_unsafe'),
                        'output'  => $name,
                    ];
                }

                $entrySize = is_array($stat) ? (int) ($stat['size'] ?? 0) : 0;
                $totalUncompressed += max(0, $entrySize);
                if ($totalUncompressed > $maxUncompressedBytes) {
                    return [
                        'status'  => false,
                        'message' => trans('lavero-admin-marketplace::marketplace.archive_too_large'),
                        'output'  => 'Uncompressed archive size exceeds limit.',
                    ];
                }
            }

            if (!mkdir($tmpExtract, 0755, true) && !is_dir($tmpExtract)) {
                throw new \RuntimeException(sprintf('Directory "%s" was not created', $tmpExtract));
            }

            if (!$zip->extractTo($tmpExtract)) {
                return [
                    'status'  => false,
                    'message' => trans('lavero-admin-marketplace::marketplace.extract_failed'),
                    'output'  => '',
                ];
            }

            $zip->close();
            $zipOpen = false;

            $this->assertNoSymlinks($tmpExtract);
            $sourceDir = $this->detectArchiveRoot($tmpExtract);

            $manifest = [];
            if (is_file($sourceDir.'/extension.json')) {
                $decoded = json_decode((string) file_get_contents($sourceDir.'/extension.json'), true);
                $manifest = is_array($decoded) ? $decoded : [];
            }

            $composer = [];
            if (is_file($sourceDir.'/composer.json')) {
                $decoded = json_decode((string) file_get_contents($sourceDir.'/composer.json'), true);
                $composer = is_array($decoded) ? $decoded : [];
            }

            $manifestKey = LocalExtensionLoader::sanitizeKey((string) ($manifest['key'] ?? ''));
            $composerKey = LocalExtensionLoader::sanitizeKey(
                Str::afterLast(Str::afterLast((string) ($composer['name'] ?? ''), '/'), 'lavero-admin-')
            );
            $expected = LocalExtensionLoader::sanitizeKey((string) $expectedKey);
            $key = $expected ?: $manifestKey ?: $composerKey;

            if ($key === null || ($manifest === [] && $composer === [])) {
                return [
                    'status'  => false,
                    'message' => trans('lavero-admin-marketplace::marketplace.invalid_archive'),
                    'output'  => '',
                ];
            }

            $output = '';
            if ($expected !== null && $manifestKey !== null && $expected !== $manifestKey) {
                $output .= "Manifest key {$manifestKey} differs from catalog key {$expected}. Installed as {$expected}.\n";
            }

            $plan = LocalExtensionLoader::resolveInstallTarget($key);
            if ($plan['fallback']) {
                $output .= trans('lavero-admin-marketplace::marketplace.storage_fallback')."\n";
            }

            $targetDir = $this->publishExtractedExtension($sourceDir, $plan['dir']);
            if (!empty($plan['remove_after'])) {
                try {
                    $this->deleteDirectory($plan['remove_after']);
                    $output .= "Removed previous copy: {$plan['remove_after']}\n";
                } catch (\Throwable $e) {
                    $output .= "Could not remove previous copy {$plan['remove_after']}: {$e->getMessage()}\n";
                }
            }

            $this->invalidateOpcache($targetDir);

            try {
                LocalExtensionLoader::registerExtension(app(), $targetDir);
            } catch (\Throwable $e) {
                $output .= "Autoload warning: {$e->getMessage()}\n";
            }

            $output .= "Extracted to: {$targetDir}\n";
            $output .= $this->runPostInstallArtisan($key);

            $version = is_scalar($manifest['version'] ?? null) ? trim((string) $manifest['version']) : '';
            $label = LocalExtensionLoader::locationLabel($plan['location']);
            $message = $version !== ''
                ? trans('lavero-admin-marketplace::marketplace.zip_installed_version', [
                    'key'     => $key,
                    'version' => $version,
                    'path'    => $label,
                ])
                : trans('lavero-admin-marketplace::marketplace.zip_installed', [
                    'key'  => $key,
                    'path' => $label,
                ]);

            return [
                'status'  => true,
                'message' => $message,
                'output'  => $output,
                'key'     => $key,
            ];
        } finally {
            if ($zipOpen) {
                $zip->close();
            }
            try {
                $this->deleteDirectory($tmpExtract);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    protected function resolveZipUrls(array $meta): array
    {
        $urls = [];
        foreach (['zip_url', 'download_url'] as $field) {
            if (!empty($meta[$field]) && is_string($meta[$field])) {
                $urls[] = $meta[$field];
            }
        }

        if (!empty($meta['github']) && is_string($meta['github'])) {
            $github = rtrim($this->safeHttpUrl($meta['github']), '/');
            if ($github !== '') {
                $urls[] = "{$github}/archive/refs/heads/master.zip";
                $urls[] = "{$github}/archive/refs/heads/main.zip";
            }
        }

        return array_values(array_unique(array_filter(
            $urls,
            fn ($url) => $this->safeHttpUrl($url) !== ''
        )));
    }

    protected function canUseComposer(): bool
    {
        if ($this->composerAvailable !== null) {
            return $this->composerAvailable;
        }

        if (!function_exists('proc_open')) {
            return $this->composerAvailable = false;
        }

        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        if (in_array('proc_open', $disabled, true)) {
            return $this->composerAvailable = false;
        }

        if (file_exists(base_path('composer.phar'))) {
            return $this->composerAvailable = true;
        }

        try {
            $res = $this->executeCommand(['composer', '--version'], base_path());
            return $this->composerAvailable = ($res['exit_code'] === 0);
        } catch (\Throwable) {
            return $this->composerAvailable = false;
        }
    }

    protected function copyDirectory(string $src, string $dst): void
    {
        if (is_link($src) || is_link($dst)) {
            throw new \RuntimeException('Refusing to copy a symbolic link.');
        }

        if (!mkdir($dst, 0755, true) && !is_dir($dst)) {
            throw new \RuntimeException(sprintf('Directory "%s" was not created', $dst));
        }

        $items = scandir($src) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..' || $item === '__MACOSX' || $item === '.DS_Store') {
                continue;
            }

            $s = $src.DIRECTORY_SEPARATOR.$item;
            $d = $dst.DIRECTORY_SEPARATOR.$item;
            if (is_link($s)) {
                throw new \RuntimeException('Archive contains symbolic links and was rejected.');
            }
            if (is_dir($s)) {
                $this->copyDirectory($s, $d);
                continue;
            }
            if (!copy($s, $d)) {
                throw new \RuntimeException("Failed to copy {$item}");
            }
        }
    }

    protected function deleteDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        if (!LocalExtensionLoader::isDeletablePath($dir)) {
            throw new \RuntimeException('Refusing to delete a path outside extension directories.');
        }

        $items = scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir.DIRECTORY_SEPARATOR.$item;
            if (is_dir($path) && !is_link($path)) {
                $this->deleteDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    protected function publishExtractedExtension(string $sourceDir, string $targetDir): string
    {
        $parent = dirname($targetDir);
        $suffix = bin2hex(random_bytes(4));
        $staging = $parent.DIRECTORY_SEPARATOR.basename($targetDir).'.new.'.$suffix;
        $backup = $parent.DIRECTORY_SEPARATOR.basename($targetDir).'.bak.'.$suffix;
        $hadTarget = is_dir($targetDir);

        try {
            $this->copyDirectory($sourceDir, $staging);
        } catch (\Throwable $e) {
            try {
                $this->deleteDirectory($staging);
            } catch (\Throwable) {
            }
            throw $e;
        }

        if ($hadTarget && !@rename($targetDir, $backup)) {
            $this->deleteDirectory($staging);
            throw new \RuntimeException("Could not replace {$targetDir}");
        }

        if (!@rename($staging, $targetDir)) {
            if ($hadTarget) {
                @rename($backup, $targetDir);
            }
            $this->deleteDirectory($staging);
            throw new \RuntimeException("Could not move extension into {$targetDir}");
        }

        if ($hadTarget && is_dir($backup)) {
            $this->deleteDirectory($backup);
        }

        return $targetDir;
    }

    protected function removeLocalExtension(string $key, string $packageName): array
    {
        $dirs = LocalExtensionLoader::installedDirectories($key);
        if ($dirs === []) {
            return [
                'status'  => false,
                'message' => trans('lavero-admin-marketplace::marketplace.unknown_extension', ['key' => $key]),
                'output'  => '',
            ];
        }

        $lines = [];
        foreach ($dirs as $dir) {
            $this->deleteDirectory($dir);
            $lines[] = "Removed directory: {$dir}";
        }

        $label = LocalExtensionLoader::locationLabel(
            LocalExtensionLoader::locationForDirectory($dirs[0])
        );

        return [
            'status'  => true,
            'message' => trans('lavero-admin-marketplace::marketplace.removed_local', [
                'name' => $packageName !== '' ? $packageName : $key,
                'path' => $label,
            ]),
            'output'  => implode(PHP_EOL, $lines),
        ];
    }

    protected function runPostInstallArtisan(string $key): string
    {
        $output = '';

        try {
            Artisan::call('migrate', ['--force' => true]);
            $output .= "\n--- Artisan migrate ---\n".Artisan::output();
        } catch (\Throwable $e) {
            $output .= "\n--- Artisan migrate warning: {$e->getMessage()} ---\n";
        }

        try {
            Artisan::call('admin:import', ['extension' => $key]);
            $output .= "\n--- Artisan admin:import {$key} ---\n".Artisan::output();
        } catch (\Throwable $e) {
            $output .= "\n--- Artisan admin:import warning: {$e->getMessage()} ---\n";
        }

        return $output;
    }

    /**
     * @return array<int, string>
     */
    protected function composerArguments(string $verb, string $packageName): array
    {
        return array_merge($this->findComposerCommand(), [
            $verb,
            $packageName,
            '--no-interaction',
            '--no-ansi',
            '--no-progress',
        ]);
    }

    protected function detectArchiveRoot(string $dir): string
    {
        $entries = array_values(array_filter(
            scandir($dir) ?: [],
            static fn ($entry) => $entry !== '.' && $entry !== '..' && $entry !== '__MACOSX'
        ));

        if (count($entries) === 1 && is_dir($dir.DIRECTORY_SEPARATOR.$entries[0]) && !is_link($dir.DIRECTORY_SEPARATOR.$entries[0])) {
            return $dir.DIRECTORY_SEPARATOR.$entries[0];
        }

        return $dir;
    }

    protected function assertNoSymlinks(string $dir): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->isLink()) {
                throw new \RuntimeException(trans('lavero-admin-marketplace::marketplace.archive_symlink'));
            }
        }
    }

    protected function invalidateOpcache(string $dir): void
    {
        if (!function_exists('opcache_invalidate') || !is_dir($dir)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
                @opcache_invalidate($file->getPathname(), true);
            }
        }
    }

    protected function extensionKey(array $pkg): ?string
    {
        $key = (string) ($pkg['key'] ?? '');
        if ($key === '') {
            $name = (string) ($pkg['name'] ?? '');
            $key = Str::afterLast(Str::afterLast($name, '/'), 'lavero-admin-');
        }

        return LocalExtensionLoader::sanitizeKey($key);
    }

    /**
     * @param mixed $json
     * @return array<int, array>
     */
    protected function normalizePackageList($json): array
    {
        if (!is_array($json)) {
            return [];
        }

        if (isset($json['packages']) && is_array($json['packages'])) {
            return array_values(array_filter($json['packages'], 'is_array'));
        }

        if (isset($json['extensions']) && is_array($json['extensions'])) {
            return array_values(array_filter($json['extensions'], 'is_array'));
        }

        if (array_is_list($json)) {
            return array_values(array_filter($json, 'is_array'));
        }

        if (isset($json['name']) || isset($json['key'])) {
            return [$json];
        }

        return [];
    }

    protected function isValidPackageName(string $name): bool
    {
        return preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]*\/[A-Za-z0-9][A-Za-z0-9_.-]*\z/', $name) === 1;
    }

    /**
     * @param mixed $url
     */
    protected function safeHttpUrl($url): string
    {
        if (!is_string($url)) {
            return '';
        }

        $url = trim($url);
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return '';
        }

        $parsed = parse_url($url);
        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        $host = strtolower((string) ($parsed['host'] ?? ''));

        if ($scheme !== 'https' || $host === '') {
            return '';
        }

        if ($host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return '';
        }

        $ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : gethostbyname($host);
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return '';
        }

        return $url;
    }

    /**
     * Execute shell command.
     *
     * @param array $command
     * @param string $cwd
     * @return array
     */
    protected function executeCommand(array $command, string $cwd): array
    {
        $process = new Process($command, $cwd, null, null, 300);
        $process->run();

        return [
            'exit_code' => $process->getExitCode(),
            'output'    => $process->getOutput() . $process->getErrorOutput(),
        ];
    }

    /**
     * Find Composer command parts.
     *
     * @return array
     */
    protected function findComposerCommand(): array
    {
        if (file_exists(base_path('composer.phar'))) {
            return [PHP_BINARY ?: 'php', base_path('composer.phar')];
        }

        return ['composer'];
    }
}
