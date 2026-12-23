<?php

use App\Http\Controllers\FileController;
use Illuminate\Support\Facades\Route;

Route::get('/', [FileController::class, 'create'])->name('files.create');
Route::get('/files', [FileController::class, 'index'])->name('files.index');
Route::post('/files', [FileController::class, 'store'])->name('files.store');
Route::get('/files/state', [FileController::class, 'state'])->name('files.state');
Route::get('/files/{file:uuid}/row', [FileController::class, 'row'])->name('files.row');
Route::post('/files/{uuid}/restore', [FileController::class, 'restore'])->whereUuid('uuid')->name('files.restore');
Route::get('/files/{file:uuid}/download', [FileController::class, 'download'])->name('files.download');
Route::delete('/files/{file:uuid}', [FileController::class, 'destroy'])->name('files.destroy');
