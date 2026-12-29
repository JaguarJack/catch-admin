# 上传安全升级

本次变更涉及主项目、catchadmin/core 和管理端 web。先部署包含 tokenForObject 的 core，再同步更新后端和管理端。未升级 core 时，OSS、COS 直传会拒绝签发凭证，本地上传仍可用。部署后重新加载常驻进程与缓存。

- 普通上传、分片和云直传共用扩展名限制。HTML、SVG、XML、JS 等主动内容即使已写入历史白名单也会被拒绝。DOC 请走文件上传。
- 未合并分片移至 storage/app/private/temp/chunks。多节点需共享此目录。旧版未完成任务需重新上传，注意处理旧进度缓存。
- 直传请求 upload/token 需传 driver 和 filename。每个文件单独申请，使用返回的 filename 作为对象键。禁止共享不同对象的临时凭证。已签发的旧凭证可能在过期前仍然有效。
- 旧文件未自动删除。上线前先禁止访问历史主动内容和旧临时目录，盘点并隔离历史文件，检查其他静态域名、历史 URL 和 CDN 缓存。

## 依赖升级

v5 要求 `laravel/framework ^13.49.0`、`laravel/mcp ^1.4.0` 和 `catchadmin/core ^1.3.8`。插件管理器 `catchadmin/plugin ^1.2.4` 仅用于开发环境，支持 Laravel Boost 所需的 Roster 1.x。生产环境请使用 `composer install --no-dev`。

已有的 `composer.lock` 和 `vendor` 不会随源码切换自动更新。拉取 v5 后，在构建环境执行以下命令，核对锁文件中的版本和源码提交后重新构建。

```sh
composer update laravel/framework laravel/mcp laravel/boost laravel/pint catchadmin/core catchadmin/plugin --with-all-dependencies
composer audit
```

Core 1.3.8 修复了新安装时自定义端口的启动命令。升级不会重写已有的 `scripts.dev`。如果旧项目执行 `composer dev` 报 `web: command not found`，请对照 v5 的 `composer.json` 修正 `npx concurrently` 命令的引号，保留原来的 `--host` 和 `--port` 参数。

## 静态资源

上传文件优先用独立域名提供，避免共享管理端 Cookie。云直传内容不经过 PHP，指定对象键无法限制客户端提交的 Content-Type。请在存储桶和 CDN 端强制覆盖响应头，限制源站直连，未校验内容不得在管理端同源内联展示。可参考 [OWASP 上传防护指南](https://cheatsheetseries.owasp.org/cheatsheets/File_Upload_Cheat_Sheet.html)。

Apache 部署请启用 mod_rewrite 和 mod_headers，允许 public/.htaccess 的相应指令。默认规则按站点根目录下的 /uploads/ 生效。自定义 URL 要同步调整。

Nginx 可参考以下配置，按实际站点路径合并。检查本级 add_header 对已有站点响应头继承的影响。上线前运行 nginx -t，在测试站确认响应头和预览行为。

~~~nginx
# http 块
map $uri $upload_disposition {
    default attachment;
    ~*\.(jpe?g|png|gif|bmp|webp|ico|avif)$ "";
}

# server 块，站点 root 指向 public
location ^~ /uploads/ {
    autoindex off;
    location ~* ^/uploads/(temp/chunks(/|$)|.*\.(html?|shtml?|xhtml|xht|mht(ml)?|svgz?|xml|xslt?|m?js|php[0-9]*|phtml|phar)(/|$)) {
        return 403;
    }
    add_header X-Content-Type-Options nosniff always;
    add_header Content-Security-Policy "default-src 'none'; sandbox" always;
    add_header Content-Disposition $upload_disposition always;
    try_files $uri =404;
}
~~~

验收时用无脚本的静态样本确认旧 HTML、SVG、临时分片均不可访问，普通附件强制下载，正常图片仍可预览。云直传需在隔离桶中核对实际凭证范围和 CDN 响应头。

可查阅 [Apache 响应头配置](https://httpd.apache.org/docs/2.4/mod/mod_headers.html)、[Nginx 响应头配置](https://nginx.org/en/docs/http/ngx_http_headers_module.html)、[阿里云 RAM 会话策略](https://www.alibabacloud.com/help/en/ram/user-guide/assume-a-ram-role) 和 [腾讯云 COS 临时密钥指引](https://cloud.tencent.com/document/product/436/14048)。

## 权限和凭证

在已启用权限模块、系统模块的环境执行 System 模块迁移（php artisan catch:migrate System），刷新路由缓存。新安装时由系统菜单填充程序补齐相同操作。升级只添加缺失的操作，不自动给现有角色授权。自定义过菜单标识或移除菜单的项目，需要先确认存在对应父菜单。

| 菜单操作 | 权限标识（system 模块） | 用途 |
| --- | --- | --- |
| 附件管理 → 上传 | systemAttachments@store | 文件、图片、分片、合并、进度查询、云直传凭证、附件登记 |
| 上传配置 → 读取上传配置 | uploadConfig@show | 读取非敏感设置及密钥配置状态 |
| 上传配置 → 保存上传配置 | uploadConfig@store | 保存设置或替换凭证 |

使用上传组件的业务角色需要上传权限，无需上传配置权限。使用配置页面的管理员需读取权限，需要保存时再授予保存权限。全局 GET 放行不适用于上传进度、凭证签发和上传配置读取。

OSS、COS 和七牛凭证只写不回显。读取接口的 configured 返回各凭证字段是否已配置。更新时省略或留空表示保留原值。历史日志和数据库内容不会因升级而重写，需按实际暴露范围检查日志访问记录并轮换可能泄露的密钥。
