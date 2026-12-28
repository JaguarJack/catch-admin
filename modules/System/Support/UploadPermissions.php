<?php

declare(strict_types=1);

namespace Modules\System\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class UploadPermissions
{
    /**
     * 为新安装和升级项目补齐操作，不修改已有菜单或角色授权。
     */
    public static function register(string $menu, array $actions): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        $permissions = DB::table('permissions')->where('module', 'system')->where('deleted_at', 0);
        $parent = (clone $permissions)->where('type', 2)->where('permission_mark', $menu)->value('id');
        if (! $parent) {
            return;
        }

        foreach ($actions as $action => $label) {
            $mark = $menu . '@' . $action;
            if ((clone $permissions)->where('type', 3)->where('permission_mark', $mark)->exists()) {
                continue;
            }

            DB::table('permissions')->insert([
                'parent_id' => $parent, 'permission_name' => $label, 'permission_mark' => $mark,
                'module' => 'system', 'type' => 3, 'route' => '', 'icon' => '', 'component' => '',
                'created_at' => time(), 'updated_at' => time(),
            ]);
        }
    }
}
