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
