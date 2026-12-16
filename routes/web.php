<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

Route::get('/', fn () => redirect('/admin'));

Route::middleware('auth')->group(function () {
    Route::get('/download/{filename}', function ($filename) {
        $history = \App\Models\BackupHistory::where('filename', $filename)->whereNotNull('cloud_path')->first();

        if ($history) {
            set_time_limit(0);

            // Content-Length makes the browser flag a download that broke midway
            return response()->streamDownload(
                fn () => $history->cloud()->stream($history->cloud_path),
                $filename,
                ['Content-Length' => $history->filesize]
            );
        }

        $storage = \Illuminate\Support\Facades\Storage::disk('databases');

        return $storage->download($filename);
    });
});
