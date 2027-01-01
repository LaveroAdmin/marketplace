<?php

namespace LaveroAdmin\Admin\Marketplace\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use LaveroAdmin\Admin\Layout\Content;
use LaveroAdmin\Admin\Marketplace\Services\LocalExtensionLoader;
use LaveroAdmin\Admin\Marketplace\Services\MarketplaceService;

class MarketplaceController extends Controller
{
    public function index(Content $content, MarketplaceService $service)
    {
        $extensions = $service->getExtensionsList();

        $stats = [
            'total' => count($extensions),
            'installed' => count(array_filter($extensions, fn ($e) => $e['installed'])),
            'not_installed' => count(array_filter($extensions, fn ($e) => !$e['installed'])),
            'updates' => count(array_filter($extensions, fn ($e) => !empty($e['has_update']))),
        ];
        $target = LocalExtensionLoader::describePreferredTarget();

        return $content
            ->title(trans('lavero-admin-marketplace::marketplace.title'))
            ->description(trans('lavero-admin-marketplace::marketplace.description'))
            ->body(view('lavero-admin-marketplace::index', [
                'extensions' => $extensions,
                'stats' => $stats,
                'installTargetLabel' => $target['label'],
                'installTargetFallback' => $target['fallback'],
            ]));
    }

    public function runAction(Request $request, MarketplaceService $service): JsonResponse
    {
        $action = (string) $request->input('action');
        $key = (string) $request->input('key');

        if (!in_array($action, ['install', 'update', 'import', 'remove'], true) || !preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/', $key)) {
            return response()->json([
                'status' => false,
                'message' => 'Invalid action or extension key',
                'output' => '',
            ], 422);
        }

        $result = $service->runAction($action, $key);

        return response()->json($result);
    }

    /**
     * Publish selected resource groups for an installed extension.
     *
     * @param Request            $request HTTP request.
     * @param MarketplaceService $service Marketplace service.
     *
     * @return JsonResponse
     */
    public function publish(Request $request, MarketplaceService $service): JsonResponse
    {
        $key = (string) $request->input('key');
        $rawTypes = $request->input('types', []);
        $force = $request->boolean('force', false);

        if (!preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/', $key) || !is_array($rawTypes)) {
            return response()->json([
                'status'  => false,
                'message' => trans('lavero-admin-marketplace::marketplace.publish_nothing_selected'),
                'output'  => '',
            ], 422);
        }

        $allowed = ['views', 'lang', 'assets', 'config', 'migrations'];
        $types = array_values(array_intersect(
            $allowed,
            array_map('strval', array_filter($rawTypes, 'is_scalar'))
        ));

        if ($types === []) {
            return response()->json([
                'status'  => false,
                'message' => trans('lavero-admin-marketplace::marketplace.publish_nothing_selected'),
                'output'  => '',
            ], 422);
        }

        $result = $service->publishResources($key, $types, $force);

        return response()->json($result, $result['status'] ? 200 : 422);
    }

    public function refresh(MarketplaceService $service): JsonResponse
    {
        $extensions = $service->refreshRepositories();

        return response()->json([
            'status'  => true,
            'message' => trans('lavero-admin-marketplace::marketplace.refreshed_success'),
            'count'   => count($extensions),
        ]);
    }

    public function upload(Request $request, MarketplaceService $service): JsonResponse
    {
        if (!config('admin.extensions.marketplace.allow_zip_upload', true)) {
            return response()->json([
                'status'  => false,
                'message' => 'ZIP uploads are disabled in configuration.',
                'output'  => '',
            ], 403);
        }

        if (!$request->hasFile('archive') || !$request->file('archive')->isValid()) {
            return response()->json([
                'status'  => false,
                'message' => trans('lavero-admin-marketplace::marketplace.upload_invalid_file'),
                'output'  => '',
            ], 422);
        }

        $file = $request->file('archive');
        $tooLarge = (int) $file->getSize() > 80 * 1024 * 1024;
        if ($tooLarge || strtolower((string) $file->getClientOriginalExtension()) !== 'zip') {
            return response()->json([
                'status'  => false,
                'message' => trans($tooLarge
                    ? 'lavero-admin-marketplace::marketplace.archive_too_large'
                    : 'lavero-admin-marketplace::marketplace.upload_invalid_file'),
                'output'  => '',
            ], 422);
        }

        $result = $service->installFromZipFile($file->getRealPath());

        return response()->json($result, $result['status'] ? 200 : 422);
    }
}
