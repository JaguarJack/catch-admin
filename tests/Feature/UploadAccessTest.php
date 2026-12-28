<?php

declare(strict_types=1);

namespace Tests\Feature;

use Catch\Enums\Code;
use Catch\Exceptions\FailedException;
use Catch\Middleware\AuthMiddleware;
use Catch\Facade\Admin;
use Catch\Support\DB\Query;
use Catch\Support\Macros\Blueprint as CatchBlueprint;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\BootProviders;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Modules\Permissions\Exceptions\PermissionForbidden;
use Modules\Permissions\Middlewares\PermissionGate;
use Modules\System\Http\Controllers\UploadConfigController;
use Modules\User\Models\User;
use Tests\TestCase;

class UploadAccessTest extends TestCase
{
    public function createApplication(): Application
    {
        $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
        $this->traitsUsedByTest = class_uses_recursive(static::class);

        // Providers may query configuration during boot: isolate before any provider registers.
        $app->afterBootstrapping(LoadConfiguration::class, function (Application $app): void {
            // 安装命令发布配置前，测试使用包内默认值。
            if (! $app['config']->has('catch')) {
                $app['config']->set('catch', require $app->basePath('vendor/catchadmin/core/config/catch.php'));
            }
            $app->make('config')->set([
                'database.default' => 'sqlite',
                'database.connections' => [
                    'sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true],
                ],
                'cache.default' => 'array',
                'session.driver' => 'array',
                'logging.default' => 'null',
                'catch.listen_db_log' => false,
                'catch.super_admin' => [],
                'app.debug' => true,
            ]);
        });

        $app->beforeBootstrapping(BootProviders::class, function (): void {
            $this->assertSame('sqlite', DB::connection()->getDriverName());
            $this->assertSame(':memory:', DB::connection()->getDatabaseName());
            (new CatchBlueprint())->boot();

            foreach ([
                'modules/User/database/migrations/2022_12_04_060250_create_users.php',
                'modules/User/database/migrations/2022_12_17_031519_create_log_operate.php',
                'modules/Permissions/database/migrations/2022_12_05_084442_create_roles.php',
                'modules/Permissions/database/migrations/2022_12_06_110551_create_jobs.php',
                'modules/Permissions/database/migrations/2022_12_07_103318_create_permissions.php',
                'modules/Permissions/database/migrations/2022_12_10_061840_create_user_has_roles.php',
                'modules/Permissions/database/migrations/2022_12_10_061919_create_user_has_jobs.php',
                'modules/Permissions/database/migrations/2022_12_10_061857_create_role_has_permissions.php',
                'modules/Permissions/database/migrations/2023_03_01_142043_create_remove_is_inner.php',
                'modules/System/database/migrations/2023_05_08_043214_create_system_dictionary.php',
                'modules/System/database/migrations/2023_05_08_043740_create_system_dictionary_values.php',
                'modules/System/database/migrations/2023_07_27_034017_create_system_config.php',
                'vendor/laravel/sanctum/database/migrations/2019_12_14_000001_create_personal_access_tokens_table.php',
            ] as $migration) {
                (require base_path($migration))->up();
            }
        });

        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    public function test_config_response_only_exposes_public_fields_and_presence_flags(): void
    {
        foreach (['oss' => 'access_key', 'cos' => 'secret_id', 'qiniu' => 'access_key'] as $driver => $field) {
            config(["upload.$driver" => [
                $field => 'fixture-id', 'secret_key' => 'fixture-secret',
                'bucket' => 'images', 'other' => 'internal',
            ]]);
            $data = app(UploadConfigController::class)->show($driver);
            self::assertSame(['bucket' => 'images'], $data['config']);
            self::assertSame([$field => true, 'secret_key' => true], $data['configured']);
            self::assertStringNotContainsString('fixture', json_encode($data));
        }
        $this->expectException(FailedException::class);
        app(UploadConfigController::class)->show('unknown');
    }

    public function test_blank_credentials_preserve_existing_values_and_replacement_is_explicit(): void
    {
        $controller = app(UploadConfigController::class);
        $save = fn ($input) => $controller->store(Request::create('/', 'POST', $input + ['driver' => 'oss']));
        $save(['access_key' => 'first', 'secret_key' => 'old', 'other' => 'ignored']);
        $save(['access_key' => '', 'secret_key' => '  ', 'bucket' => 'images']);
        $values = DB::table('system_config')->pluck('value', 'key');
        self::assertSame('first', $values['upload.oss.access_key']);
        self::assertSame('old', $values['upload.oss.secret_key']);
        self::assertFalse($values->has('upload.oss.other'));
        $save(['secret_key' => 'new']);
        self::assertSame('new', DB::table('system_config')->where('key', 'upload.oss.secret_key')->value('value'));
        $this->expectException(FailedException::class);
        $save(['secret_key' => '********']);
    }

    public function test_sensitive_routes_keep_credentials_out_of_query_log(): void
    {
        $request = $this->matchRoute('POST', 'system/upload/config');
        self::assertTrue($request->route()->getAction('sensitive'));
        $this->app->instance('request', $request);
        Query::listen();
        DB::select('select ? as sample', ['test-credential']);
        $log = new \ReflectionProperty(Query::class, 'log');
        self::assertStringNotContainsString('test-credential', (string) $log->getValue());
        $this->app->instance('request', Request::create('/'));
        DB::select('select 1 as normal_query');
        self::assertStringContainsString('normal_query', (string) $log->getValue());
        $log->setValue(null, null);
    }

    public function test_read_requires_permission_even_when_get_is_allowed(): void
    {
        $this->installActions('uploadConfig', '2026_12_28_100000_add_upload_config_permissions.php');
        $user = $this->login();
        $request = $this->matchRoute('GET', 'system/upload/config/oss');
        self::assertTrue($request->route()->getAction('sensitive'));
        foreach ([true, false] as $allow) {
            config(['catch.request_allowed' => $allow]);
            $this->assertForbidden($request);
        }
        $this->grant($user, 'uploadConfig@show');
        self::assertTrue((new PermissionGate())->handle($request, fn () => true));
        $this->assertForbidden($this->matchRoute('POST', 'system/upload/config'));
    }

    public function test_config_update_records_audit_metadata_without_request_values(): void
    {
        $user = User::query()->create([
            'username' => 'uploader', 'email' => 'admin@example.test',
            'password' => 'test-password', 'status' => 1,
        ]);
        config(['catch.super_admin' => [$user->id]]);
        $this->withToken($user->createToken('upload-test')->plainTextToken)
            ->postJson('/' . config('catch.route.prefix') . '/system/upload/config', [
                'driver' => 'oss', 'access_key' => 'example-id', 'secret_key' => 'test-credential',
            ])->assertOk();
        self::assertSame('test-credential', DB::table('system_config')->where('key', 'upload.oss.secret_key')->value('value'));
        self::assertSame('[]', DB::table('log_operate')->value('params'));
    }

    public function test_all_upload_routes_require_attachment_write_permission_with_cached_routes(): void
    {
        $this->installActions('systemAttachments', '2026_12_28_100100_add_attachment_upload_permission.php');
        $user = $this->login();
        $gate = new PermissionGate();
        $router = app('router');
        $router->setCompiledRoutes($router->getRoutes()->compile());
        $requests = [];
        foreach (['file', 'image', 'chunk', 'merge', 'check', 'token'] as $action) {
            $method = in_array($action, ['check', 'token'], true) ? 'GET' : 'POST';
            $request = $this->matchRoute($method, 'upload/' . $action);
            $requests[] = $request;
            $middleware = $router->gatherRouteMiddleware($request->route());
            self::assertContains(AuthMiddleware::class, $middleware);
            self::assertSame(1, count(array_keys($middleware, PermissionGate::class, true)));
            self::assertSame('system@systemAttachments@store', $request->route()->getAction('catch_permission'));
            foreach ([true, false] as $allow) {
                config(['catch.request_allowed' => $allow]);
                $this->assertForbidden($request);
            }
        }

        $this->grant($user, 'systemAttachments@store');
        foreach ($requests as $request) {
            self::assertTrue($gate->handle($request, fn () => true));
        }
        config(['app.env' => 'demo', 'catch.request_allowed' => true]);
        $this->expectException(FailedException::class);
        $gate->handle($requests[5], fn () => self::fail('Unexpected demo token'));
    }

    public function test_upload_permissions_do_not_change_other_get_routes(): void
    {
        $request = $this->matchRoute('GET', 'areas');
        config(['catch.request_allowed' => true]);
        self::assertTrue((new PermissionGate())->handle($request, fn () => true));
        $this->login();
        config(['catch.request_allowed' => false]);
        $this->assertForbidden($request);
    }

    public function test_authenticated_user_without_permission_cannot_request_cloud_credentials(): void
    {
        $user = User::query()->create([
            'username' => 'reader', 'email' => 'reader@example.test',
            'password' => 'test-password', 'status' => 1,
        ]);
        config(['catch.request_allowed' => true]);
        $this->withToken($user->createToken('upload-test')->plainTextToken)
            ->getJson('/' . config('catch.route.prefix') . '/upload/token?driver=oss&filename=sample.png')
            ->assertJsonPath('code', Code::PERMISSION_FORBIDDEN->value());
    }

    public function test_authorized_non_admin_can_check_upload_progress(): void
    {
        $this->installActions('systemAttachments', '2026_12_28_100100_add_attachment_upload_permission.php');
        $user = User::query()->create([
            'username' => 'writer', 'email' => 'writer@example.test',
            'password' => 'test-password', 'status' => 1,
        ]);
        $this->grant($user, 'systemAttachments@store');
        config(['catch.request_allowed' => false]);
        $this->withToken($user->createToken('upload-test')->plainTextToken)
            ->getJson('/' . config('catch.route.prefix') . '/upload/check?file_hash=' . hash('sha256', 'sample'))
            ->assertOk()->assertJsonFragment(['status' => 'not_started']);
    }

    public function test_system_menu_install_registers_unique_actions_without_granting_roles(): void
    {
        $seeder = require base_path('modules/System/database/seeder/SystemMenusSeeder.php');
        $seeder->run();
        $seeder->run();
        foreach (['systemAttachments@store', 'uploadConfig@show', 'uploadConfig@store'] as $mark) {
            $action = DB::table('permissions')->where('permission_mark', $mark)->sole();
            self::assertSame(3, $action->type);
            self::assertSame(explode('@', $mark)[0], DB::table('permissions')->where('id', $action->parent_id)->value('permission_mark'));
        }
        self::assertSame(0, DB::table('role_has_permissions')->count());
    }

    private function installActions(string $menu, string $migration): void
    {
        DB::table('permissions')->insert([
            'module' => 'system', 'permission_name' => $menu, 'permission_mark' => $menu,
            'route' => '', 'icon' => '', 'component' => '', 'type' => 2,
        ]);
        $migration = require base_path('modules/System/database/migrations/' . $migration);
        $migration->up();
        $migration->up();
        self::assertSame(0, DB::table('role_has_permissions')->count());
    }

    private function login(): User
    {
        $user = new User();
        $user->id = 17;
        Admin::shouldReceive('auth')->andReturn($user);

        return $user;
    }

    private function grant(User $user, string $mark): void
    {
        $role = DB::table('roles')->insertGetId(['role_name' => 'upload']);
        $id = DB::table('permissions')->where('permission_mark', $mark)->sole()->id;
        DB::table('user_has_roles')->insert(['role_id' => $role, 'user_id' => $user->id]);
        DB::table('role_has_permissions')->insert(['role_id' => $role, 'permission_id' => $id]);
    }

    private function matchRoute(string $method, string $path): Request
    {
        $request = Request::create('/' . config('catch.route.prefix') . '/' . $path, $method);
        $route = Route::getRoutes()->match($request);
        self::assertContains(PermissionGate::class, app('router')->gatherRouteMiddleware($route));
        $request->setRouteResolver(fn () => $route);

        return $request;
    }

    private function assertForbidden(Request $request): void
    {
        try {
            (new PermissionGate())->handle($request, fn () => self::fail('Unexpected access'));
        } catch (PermissionForbidden $e) {
            self::assertSame(403, $e->statusCode());
        }
    }
}
