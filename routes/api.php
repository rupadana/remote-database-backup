<?php

use App\Http\Controllers\AgentController;
use App\Http\Middleware\AuthenticateAgent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    return $request->user();
});

// rdb-agent: push backups without giving this server the database credentials
Route::prefix('agent')
    ->middleware(AuthenticateAgent::class)
    ->group(function () {
        Route::get('config', [AgentController::class, 'config']);
        Route::put('backups', [AgentController::class, 'storeBackup']);
    });
