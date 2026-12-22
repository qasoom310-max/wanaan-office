<?php

use App\Http\Controllers\FareSeoRingController;
use Illuminate\Support\Facades\Route;

/*
 * What the ERP's own pages call from a person's browser. No session or cookies here:
 * the call comes from another address and carries nothing.
 */

Route::post('ring/fare-seo', FareSeoRingController::class)->middleware('throttle:30,1')->name('ring.fare-seo');
