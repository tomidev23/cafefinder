<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\PostAuthRedirect;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class EmailVerificationNotificationController extends Controller
{
    /**
     * Send a new email verification notification.
     */
    public function store(Request $request, PostAuthRedirect $redirect): RedirectResponse
    {
        if ($request->user()->hasVerifiedEmail()) {
            return $redirect->to($request, route('dashboard', absolute: false));
        }

        $request->user()->sendEmailVerificationNotification();

        $target = $request->session()->previousUrl() === route('profile.edit')
            ? 'profile.edit'
            : 'verification.notice';

        return redirect()->route($target)->with('status', 'verification-link-sent');
    }
}
