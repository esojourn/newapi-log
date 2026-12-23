<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Http\Request;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\SupplierCostController;
use App\Http\Controllers\AlertController;
use App\Http\Controllers\ChannelCostController;
use App\Http\Controllers\ChannelRecoveryController;
use App\Http\Controllers\StatsController;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

Route::get('/', function () {
    if (session('user_token_name')) {
        return redirect('/usage');
    }
    return view('welcome');
});
Route::post('/', [StatsController::class, 'authenticate'])->middleware('throttle:10,1');
Route::get('/usage', [StatsController::class, 'usage'])->name('user.usage');
Route::get('/usage/logs', [StatsController::class, 'usageLogs'])->name('user.usage.logs');
Route::get('/usage/hourly', [StatsController::class, 'usageHourly'])->name('user.usage.hourly');
// 额度预警设置（session 认证，与 /usage 同源；公开的 /user/{apikey} 不提供，
// 那条路径把 key 暴露在 URL 里，不适合承载写操作）
Route::get('/usage/alerts', [AlertController::class, 'userSettings'])->name('user.alerts');
Route::post('/usage/alerts', [AlertController::class, 'userSave'])->middleware('throttle:20,1')->name('user.alerts.save');
Route::post('/usage/alerts/test', [AlertController::class, 'userTest'])->middleware('throttle:5,1')->name('user.alerts.test');

Route::post('/signout', function (Request $request) {
    $request->session()->forget(['user_api_key', 'user_token_name']);
    return redirect('/');
})->name('user.signout');

Route::get('/admin/login', [AdminController::class, 'showLogin'])->name('admin.login');
Route::post('/admin/login', [AdminController::class, 'login'])->middleware('throttle:5,1');
Route::post('/admin/logout', [AdminController::class, 'logout'])->name('admin.logout');

Route::middleware('admin')->group(function () {
    Route::get('/admin', [StatsController::class, 'dashboard'])->name('admin.dashboard');
    Route::get('/admin/cache-trend', [StatsController::class, 'cacheTrend'])->name('admin.cache-trend');
    Route::get('/admin/channel-recovery', [ChannelRecoveryController::class, 'index'])->name('admin.channel-recovery');
    Route::post('/admin/channel-recovery', [ChannelRecoveryController::class, 'save'])
        ->middleware('throttle:20,1')->name('admin.channel-recovery.save');
    Route::get('/admin/channel-costs', [ChannelCostController::class, 'index'])->name('admin.channel-costs');
    Route::prefix('admin/channel-costs')->name('admin.channel-costs.')->middleware('throttle:30,1,supplier-costs')->group(function () {
        Route::post('/suppliers', [SupplierCostController::class, 'save'])->name('suppliers.save');
        Route::post('/suppliers/{supplier}/preview', [SupplierCostController::class, 'preview'])->whereNumber('supplier')->name('suppliers.preview');
        Route::post('/suppliers/{supplier}/import', [SupplierCostController::class, 'import'])->whereNumber('supplier')->name('suppliers.import');
        Route::delete('/bills/{bill}', [SupplierCostController::class, 'destroy'])->whereNumber('bill')->name('bills.destroy');
    });
    Route::get('/admin/channel-costs/preview', [ChannelCostController::class, 'preview'])->name('admin.channel-costs.preview');
    Route::post('/admin/channel-costs/csv-preview', [ChannelCostController::class, 'csvPreview'])
        ->middleware('throttle:20,1')->name('admin.channel-costs.csv-preview');
    Route::post('/admin/channel-costs/batch-preview', [ChannelCostController::class, 'batchPreview'])
        ->middleware('throttle:60,1')->name('admin.channel-costs.batch-preview');
    Route::post('/admin/channel-costs/import', [ChannelCostController::class, 'import'])
        ->middleware('throttle:20,1')->name('admin.channel-costs.import');
    Route::post('/admin/channel-costs/channel-multiplier', [ChannelCostController::class, 'saveChannelMultiplier'])
        ->middleware('throttle:60,1')->name('admin.channel-costs.multiplier');
    Route::post('/admin/channel-costs/channel-multipliers', [ChannelCostController::class, 'saveChannelMultipliers'])
        ->middleware('throttle:30,1')->name('admin.channel-costs.multipliers');
    Route::post('/admin/channel-costs', [ChannelCostController::class, 'store'])
        ->middleware('throttle:30,1')->name('admin.channel-costs.store');
    Route::post('/admin/channel-costs/{record}/recalculate', [ChannelCostController::class, 'recalculate'])
        ->whereNumber('record')->middleware('throttle:20,1')->name('admin.channel-costs.recalculate');
    Route::delete('/admin/channel-costs/{record}', [ChannelCostController::class, 'destroy'])
        ->whereNumber('record')->middleware('throttle:30,1')->name('admin.channel-costs.destroy');
    Route::get('/admin/user/{tokenName}', [StatsController::class, 'userDetail'])->name('admin.user.detail');
    Route::get('/admin/user/{tokenName}/logs', [StatsController::class, 'userLogs'])->name('admin.user.logs');
    Route::get('/admin/user/{tokenName}/logs/export', [StatsController::class, 'userLogsExport'])->name('admin.user.logs.export');
    Route::get('/admin/user/{tokenName}/hourly', [StatsController::class, 'userHourly'])->name('admin.user.hourly');

    Route::get('/admin/alerts', [AlertController::class, 'adminIndex'])->name('admin.alerts');
    Route::post('/admin/alerts/settings', [AlertController::class, 'adminSaveSettings'])->name('admin.alerts.settings');
    Route::post('/admin/alerts/watches', [AlertController::class, 'adminSaveWatches'])->name('admin.alerts.watches');
    Route::post('/admin/alerts/test', [AlertController::class, 'adminTest'])->middleware('throttle:5,1')->name('admin.alerts.test');
    Route::post('/admin/alerts/run', [AlertController::class, 'adminRunNow'])->middleware('throttle:5,1')->name('admin.alerts.run');
});

Route::get('/user/{apikey}', [StatsController::class, 'publicUserDetail'])->name('user.detail');
Route::get('/user/{apikey}/logs', [StatsController::class, 'publicUserLogs'])->name('user.logs');
Route::get('/user/{apikey}/hourly', [StatsController::class, 'publicUserHourly'])->name('user.hourly');
