<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/', function (Request $request) {
    if ($request->wantsJson() || $request->header('Accept') === 'application/json' || $request->query('format') === 'json') {
        return response()->json([
            'status' => 'ok',
            'service' => 'giam-api',
        ]);
    }

    return view('welcome', [
        'version' => config('app.version', '1.0.0'),
    ]);
});

