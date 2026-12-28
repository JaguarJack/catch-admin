<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Modules\System\Support\UploadPermissions;

return new class extends Migration
{
    public function up(): void
    {
        UploadPermissions::register('uploadConfig', ['show' => '读取上传配置', 'store' => '保存上传配置']);
    }

    public function down(): void
    {
        // 权限可能由管理员提前创建，回滚时保留现有角色关系。
    }
};
