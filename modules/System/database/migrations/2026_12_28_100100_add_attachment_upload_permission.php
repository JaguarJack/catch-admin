<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Modules\System\Support\UploadPermissions;

return new class extends Migration
{
    public function up(): void
    {
        UploadPermissions::register('systemAttachments', ['store' => '上传']);
    }

    public function down(): void
    {
        // 权限可能由管理员提前创建，回滚时保留现有角色关系。
    }
};
