<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Permissions\Middlewares\PermissionGate;
use Modules\System\Http\Controllers\AsyncTaskController;
use Modules\System\Http\Controllers\ConnectorLogController;
use Modules\System\Http\Controllers\CronTasksController;
use Modules\System\Http\Controllers\CronTasksLogController;
use Modules\System\Http\Controllers\DictionaryController;
use Modules\System\Http\Controllers\DictionaryValuesController;
use Modules\System\Http\Controllers\DomainConfigController;
use Modules\System\Http\Controllers\McpTokensController;
use Modules\System\Http\Controllers\PersonalAccessTokensController;
use Modules\System\Http\Controllers\RouteController;
use Modules\System\Http\Controllers\SchemaController;
use Modules\System\Http\Controllers\SmsConfigController;
use Modules\System\Http\Controllers\SystemAttachmentCategoryController;
use Modules\System\Http\Controllers\SystemAttachmentsController;
use Modules\System\Http\Controllers\SystemSmsCodeController;
use Modules\System\Http\Controllers\SystemSmsTemplateController;
use Modules\System\Http\Controllers\UploadConfigController;
use Modules\System\Http\Controllers\WebhookController;
use Modules\System\Http\Controllers\WechatConfigController;
use Modules\System\Http\Controllers\SettingController;

Route::prefix('system')->group(function () {
    Route::apiResource('dictionary', DictionaryController::class);
    Route::put('dictionary/enable/{id}', [DictionaryController::class, 'enable']);
    Route::post('dictionary/enums/{id}', [DictionaryController::class, 'enums']);

    Route::apiResource('dic/values', DictionaryValuesController::class);
    Route::put('dic/values/enable/{id}', [DictionaryValuesController::class, 'enable']);
    // 上传管理
    Route::group(['middleware' => PermissionGate::class, 'sensitive' => true], function () {
        Route::post('upload/config', [UploadConfigController::class, 'store']);
        Route::group(['catch_permission' => 'system@uploadConfig@show'], function () {
            Route::get('upload/config/{driver?}', [UploadConfigController::class, 'show']);
        });
    });
    // 附件管理
    Route::apiResource('attachments', SystemAttachmentsController::class)->only(['index', 'store', 'destroy']);
    Route::apiResource('attachment/category', SystemAttachmentCategoryController::class)->except(['show']);
    // 设置
    Route::post('setting', [SettingController::class, 'store'])->name('system.setting.store');
    Route::get('setting', [SettingController::class, 'show'])->name('system.setting.show');
    // 短信配置
    Route::post('sms/config', [SmsConfigController::class, 'store']);
    Route::get('sms/config/{driver?}', [SmsConfigController::class, 'show']);
    // 短信模板
    Route::apiResource('sms/template', SystemSmsTemplateController::class);
    Route::apiResource('system/sms/code', SystemSmsCodeController::class)->only(['index', 'destroy']);
    Route::apiResource('mcp/tokens', McpTokensController::class)
        ->only(['index', 'store', 'destroy'])
        ->parameters(['tokens' => 'id'])
        ->where(['id' => '[0-9]+']);
    Route::post('mcp/tokens/{id}/rotate', [McpTokensController::class, 'rotate'])->whereNumber('id');
    Route::get('mcp/tokens/{id}/usage-logs', [McpTokensController::class, 'usageLogs'])->whereNumber('id');
    // next

});
