<?php

namespace App\Http\Controllers\API\REST\V1\Dashboard;

use App\Http\Requests\API\REST\V1\Dashboard\Notification\APIDashboardNotificationReadRequest;
use App\Http\Resources\API\REST\V1\Notification\APINotificationIndexResource;
use App\Models\PanelNotification;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Negartarh\APIWrapper\Facades\APIResponse;

class NotificationController
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): Response
    {
        $notifications = PanelNotification::query()
            ->when($request->boolean('unread'), fn ($q) => $q->whereNull('read_at'))
            ->when($request->filled('level'), fn ($q) => $q->where('level', $request->input('level')))
            ->when($request->filled('category'), fn ($q) => $q->where('category', $request->input('category')))
            ->latest('id')
            ->paginate(min(100, max(1, (int) $request->input('per_page', 25))))
            ->withQueryString()
            ->through(fn ($n) => (new APINotificationIndexResource($n))->resolve());

        return APIResponse::ok([
            'notifications' => $notifications,
            'unread' => PanelNotification::whereNull('read_at')->count(),
            'categories' => PanelNotification::query()->whereNotNull('category')->distinct()->orderBy('category')->pluck('category'),
        ]);
    }

    /**
     * Mark some (ids) or all notifications as read.
     */
    public function markRead(APIDashboardNotificationReadRequest $request): Response
    {
        $ids = $request->validated('ids');
        $count = PanelNotification::whereNull('read_at')
            ->when($ids, fn ($q) => $q->whereIn('id', $ids))
            ->update(['read_at' => now()]);

        return APIResponse::ok(['marked' => $count, 'unread' => PanelNotification::whereNull('read_at')->count()]);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(PanelNotification $notification): Response
    {
        $notification->delete();
        return APIResponse::ok(['unread' => PanelNotification::whereNull('read_at')->count()]);
    }

    /**
     * Deletes the read ones only, unread stay until someone looked at them.
     */
    public function clearRead(): Response
    {
        $count = PanelNotification::whereNotNull('read_at')->delete();
        return APIResponse::ok(['deleted' => $count]);
    }
}
