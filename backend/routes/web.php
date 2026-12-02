<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

/*
|--------------------------------------------------------------------------
| Gardes Web de séparation des portails (si accès direct sur le serveur Laravel)
|--------------------------------------------------------------------------
*/
Route::get('/login', function (Request $request) {
    $user = $request->user();
    if ($user) {
        $user->refreshRoleState();

        return redirect($user->resolveDashboardPath());
    }

    return response()->json([
        'portal' => 'regular',
        'login_endpoint' => '/api/login',
    ], 200);
})->name('login');

Route::get('/super-admin/login', function (Request $request) {
    $user = $request->user();
    if ($user) {
        $user->refreshRoleState();
        if ($user->isSuperAdmin()) {
            return redirect('/super-admin/dashboard');
        }

        abort(403, 'Accès refusé. Cet espace est réservé au Super Administrateur.');
    }

    return response()->json([
        'portal' => 'super_admin',
        'login_endpoint' => '/api/super-admin/login',
    ], 200);
})->name('super-admin.login');

Route::middleware(['auth', 'active', 'super_admin'])->group(function () {
    Route::get('/super-admin/dashboard', function (Request $request) {
        return response()->json([
            'success' => true,
            'portal' => 'super_admin',
            'role' => $request->user()->primaryRoleName(),
        ], 200);
    })->name('super-admin.dashboard');
});

Route::middleware(['auth', 'active', 'regular_user'])->group(function () {
    Route::get('/user/dashboard', function (Request $request) {
        return response()->json([
            'success' => true,
            'portal' => 'regular',
            'redirect_to' => $request->user()->resolveDashboardPath(),
        ], 200);
    })->name('user.dashboard');
});
