<?php

namespace App\Http\Controllers;

use App\Models\PlatformNotification;
use App\Services\Notifications\PlatformInbox;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Opening a bell item: it is marked read and the person lands where it points. The link is checked again here, so
 * only a page inside this app is ever a destination, whatever was stored.
 */
class NotificationOpenController extends Controller
{
    public function __invoke(Request $request, string $notification): RedirectResponse
    {
        $item = PlatformNotification::withoutGlobalScope('organization')
            ->where('uuid', $notification)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        $item->markAsRead();

        return redirect(PlatformInbox::safeUrl($item->action_url) ?? route('dashboard', absolute: false));
    }
}
