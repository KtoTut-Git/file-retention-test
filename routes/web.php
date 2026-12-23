<?php

use App\Http\Controllers\FileController;
use Illuminate\Support\Facades\Route;

Route::get('/', [FileController::class, 'create'])->name('files.create');
Route::get('/files', [FileController::class, 'index'])->name('files.index');
Route::post('/files', [FileController::class, 'store'])->name('files.store');
Route::get('/files/{file:uuid}/download', [FileController::class, 'download'])->name('files.download');
Route::delete('/files/{file:uuid}', [FileController::class, 'destroy'])->name('files.destroy');
