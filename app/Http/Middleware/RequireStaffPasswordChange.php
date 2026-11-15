<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireStaffPasswordChange
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('web');
        if ($user !== null
            && in_array($user->role, User::STAFF_ROLES, true)
            && $user->password_change_required
            && ! $request->routeIs('staff.password.change', 'staff.password.update', 'logout')) {
            $url = route('staff.password.change');

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Choose your own password before continuing.',
                    'change_url' => $url,
                ], 423);
            }

            return redirect()->to($url);
        }

        return $next($request);
    }
}
