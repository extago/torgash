<?php

use Illuminate\Support\Facades\Route;
use Torgash\ProductStats\Http\Admin\ReportController;

// Loaded by ProductStatsServiceProvider with prefix "admin/product-stats", name prefix "admin.product-stats.".

Route::get('/', [ReportController::class, 'index'])->name('index');
