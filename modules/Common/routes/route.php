<?php

use Catch\Middleware\AuthMiddleware;
use Illuminate\Support\Facades\Route;
use Modules\Common\Http\Controllers\AreaController;
use Modules\Common\Http\Controllers\DemoController;
use Modules\Common\Http\Controllers\LangController;
use Modules\Common\Http\Controllers\OptionController;
use Modules\Common\Http\Controllers\ServerController;
use Modules\Common\Http\Controllers\SettingController;
use Modules\Common\Http\Controllers\UploadController;
use Modules\Permissions\Middlewares\PermissionGate;
use Modules\User\Middlewares\OperatingMiddleware;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

Route::withoutMiddleware([
    PermissionGate::class,
    OperatingMiddleware::class,
])->get('options/{name}', [OptionController::class, 'index']);

// 配置开启
Route::withoutMiddleware([
    AuthMiddleware::class,
    PermissionGate::class,
    OperatingMiddleware::class,
])->prefix('setting')->group(function () {
    Route::get('config', [SettingController::class, 'config']);
});

// 多语言
Route::withoutMiddleware([
    AuthMiddleware::class,
    PermissionGate::class,
    OperatingMiddleware::class,
])->prefix('lang')->group(function () {
    // 语言
    Route::get('{lang}', [LangController::class, 'translate']);
});

Route::prefix('')->group(function () {
    // 普通上传、断点续传和云直传共用附件写入权限。
    Route::group([
        'controller' => UploadController::class,
        'middleware' => PermissionGate::class,
        'catch_permission' => 'system@systemAttachments@store',
    ], function () {
        Route::post('upload/file', 'file');
        Route::post('upload/image', 'image');
        Route::post('upload/chunk', 'chunk');
        Route::post('upload/merge', 'merge');
        Route::get('upload/check', 'checkProgress');
        Route::get('upload/token', 'token');
    });
    // 地区
    Route::controller(AreaController::class)->group(function () {
        Route::get('areas', 'index');
    });
});

Route::get('server/info', [ServerController::class, 'info']);

// demo 路由，可删除
Route::prefix('demo')->group(function () {
    Route::get('exception', [DemoController::class, 'exception']);
    Route::get('dd', [DemoController::class, 'dd']);
});
