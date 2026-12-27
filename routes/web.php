<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return redirect('/admin');
});

// H5/PWA SPA shell; built assets live in public/h5 (npm run build:h5) and is served at /h5/.
Route::get('/h5/{any?}', function () {
    return view('h5');
})->where('any', '.*')->middleware('feature:h5')->name('h5.shell');
