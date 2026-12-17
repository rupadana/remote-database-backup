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
        $storage = \Illuminate\Support\Facades\Storage::disk('databases');

        if (! $storage->exists($filename)) {
            $history = \App\Models\BackupHistory::where('filename', $filename)->firstOrFail();
            [$cloud, $path] = $history->cloudCopies()->first() ?? abort(404);

            set_time_limit(0);

            // Content-Length makes the browser flag a download that broke midway
            return response()->streamDownload(fn () => $cloud->stream($path), $filename, ['Content-Length' => $history->filesize]);
        }

        return $storage->download($filename);
    });
});
