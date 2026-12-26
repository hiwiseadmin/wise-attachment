# wiseadmin/wise-attachment

> 适用：WiseAdmin 1.0+ / PHP 8.1+ / ThinkPHP 8
> 状态：稳定
> 可独立使用：是（库能力：存储驱动 / 模型 / 上传 Trait / 图片引擎；Web 路由默认关闭，见「HTTP 路由」）
> 直接依赖：`topthink/framework`、`topthink/think-orm`、`wiseadmin/wise-support`
> 可选依赖：`topthink/think-migration`、`qiniu/php-sdk`、`aliyuncs/oss-sdk-php`、`qcloud/cos-sdk-v5`、`ext-gd`、`ext-imagick`、`ext-curl`、`ext-ftp`、`ext-fileinfo`
> 生态入口：[WiseAdmin 框架](https://www.wiseadmin.top/) · [文档](https://docs.wiseadmin.top/) · Demo：`composer create-project wiseadmin/framework`

为 ThinkPHP 提供的多驱动附件管理包 —— 支持本地、FTP、七牛云、阿里云 OSS、腾讯云 COS 五种存储，内置图片处理与独立命名空间的图片引擎（`wise\image`），集成软删除、多态关联、版本与操作日志。

[![PHP](https://img.shields.io/badge/PHP-%3E%3D8.1-blue)](https://www.php.net)
[![ThinkPHP](https://img.shields.io/badge/ThinkPHP-%5E8.0-green)](https://www.thinkphp.cn)
[![License](https://img.shields.io/badge/license-Apache%202.0-brightgreen)](LICENSE)
[![Packagist](https://img.shields.io/badge/packagist-wiseadmin%2Fwise--attachment-orange)](https://packagist.org/packages/wiseadmin/wise-attachment)

---

## 特性

| 模块 | 说明 |
|------|------|
| 多驱动存储 | 本地 / FTP / 七牛云 Kodo / 阿里云 OSS / 腾讯云 COS，统一 `StorageDriverInterface` |
| 上传安全 | 扩展名白名单 + 可执行扩展名拦截 + 文件大小限制 + 幻数检测 + 图片安全重写（剥离 EXIF/恶意尾字节） |
| 分片上传 | `AttachmentUploadTrait` 支持分片上传、去重（SHA256）、失败重试与断路器 |
| 多态关联 | `HasAttachment` Trait，任意模型挂载即可获得附件关联能力 |
| 模型体系 | 附件 / 关联 / 版本 / 分类 / 操作日志五个模型，附件记录支持软删除 |
| 图片工具 | `wise\attachment\tools\ImageProcessor`：缩略图 / 水印 / 裁剪 / 旋转（GD） |
| 图片引擎 | `wise\image\`：GD / Imagick 驱动、处理器链、URL 参数与样式、HTTP 协商缓存、文件/Redis 缓存、SSRF 防护的远程抓取、URL 签名 / 防盗链 / IP 黑名单 |
| 自动清理 | `wise:attachment:clean` 清理过期附件与孤儿分片；`wise:image:cache-*` 治理图片缓存 |

---

## 安装

```bash
composer require wiseadmin/wise-attachment
```

按需安装可选依赖：

```bash
# 云存储 SDK
composer require qiniu/php-sdk          # 七牛云 Kodo
composer require aliyuncs/oss-sdk-php   # 阿里云 OSS
composer require qcloud/cos-sdk-v5      # 腾讯云 COS

# 图片引擎可选扩展
# ext-gd        默认 GD 驱动与上传图片重写（必需能力之一，建议安装）
# ext-imagick   性能更优、格式更多的图片驱动
# ext-curl      远程图片抓取（通过 IP 绑定防 SSRF；缺失时降级 stream 直连）
# ext-ftp       FTP 存储驱动
```

数据库表：包内携带 5 个迁移（`attachment`、`attachment_relation`、`attachment_version`、`attachment_category`、`attachment_log`），按框架迁移流程执行即可。

---

## 5 分钟最小示例

```php
use wise\attachment\factory\AttachmentStore;
use wise\attachment\model\AttachmentModel;

$store = app(AttachmentStore::class);

// 1) 上传文件到默认驱动（默认 local）
$result = $store->driver()->upload('/tmp/photo.jpg', 'avatars/user_1.jpg');
// 返回：['url' => '/uploads/avatars/user_1.jpg', 'path' => 'avatars/user_1.jpg', 'size' => ..., 'mime_type' => ..., 'storage' => 'local', 'width' => ..., 'height' => ...]

// 2) 保存附件记录（字段与 attachment 表一致）
$attachment = AttachmentModel::create([
    'storage'     => 'local',
    'object_name' => $result['path'],
    'url'         => $result['url'],
    'size'        => $result['size'],
    'mime_type'   => $result['mime_type'],
    'image_width' => $result['width'],
    'image_height'=> $result['height'],
    'is_image'    => $result['width'] > 0 ? 1 : 0,
]);
```

---

## 配置说明

配置文件位于包内 `config/wise-attachment.php`，宿主可在项目 `config/wise-attachment.php` 覆盖。下表列出主要配置段与键（完整注释见配置文件）：

| 配置段 | 关键键 | 说明 |
|:--|:--|:--|
| 顶层 | `default_driver` | 默认驱动：`local` / `ftp` / `qiniu` / `alioss` / `cos` |
| `drivers.local` | `root_path`、`base_url`、`app_secret` | 本地存储根目录、访问前缀、临时签名 URL 的 HMAC 密钥（`temporaryUrl()` 需要非空） |
| `drivers.ftp` | `host`、`port`、`username`、`password`、`root`、`passive`、`ssl`、`timeout`、`base_url` | FTP 存储 |
| `drivers.qiniu` | `access_key`、`secret_key`、`bucket`、`domain`、`base_path`、`use_https` | 七牛云 Kodo |
| `drivers.alioss` | `access_key`、`secret_key`、`bucket`、`endpoint`、`domain`、`base_path`、`use_ssl`、`is_cname` | 阿里云 OSS |
| `drivers.cos` | `access_key`、`secret_key`、`bucket`、`region`、`domain`、`base_path`、`use_https`、`app_id` | 腾讯云 COS |
| `image` | `driver`、`default_quality`、`whitelist_sizes`、`max_width`、`max_height`、`thumb_dir`、`watermark.*`、`font_path`、`use_wise_image` | `ImageProcessor` / 本地缩略图配置 |
| `image_engine` | `driver`、`cache.*`、`security.*`、`remote.*`、`response.*`、`styles`、`auto_webp`、`default_quality` | `wise\image` 图片引擎配置（详见配置注释） |
| `upload` | `url`、`allowed_ext`、`image_ext`、`max_size`、`max_chunks`、`path_format`、`name_strategy`、`enable_dedup` | 上传限制与接口默认地址 |
| `security` | `magic_number_check`、`image_rewrite`、`keep_original`、`original_dir`、`blocked_extensions` | 上传安全策略 |
| `clean` | `retention_days`、`batch_size` | 过期附件与孤儿分片清理 |
| `circuit` | `failure_threshold`、`timeout`、`key_prefix`、`store` | 存储驱动断路器 |
| `web` | `enable`（**默认 false**）、`prefix`、`middleware`、`groups.attachment.*` | 包路由开关与中间件（见「HTTP 路由」） |

> 说明：`drivers.*.base_path` 非空时，上传返回的 `path` 仍为相对对象名（如 `2025/01/01/a.jpg`），驱动在访问存储时自动拼接 `base_path`，后续 `url/delete/copy/move` 传入同一 `path` 即可。

---

## 使用指南

### 1. 直接操作驱动

```php
use wise\attachment\factory\AttachmentStore;

$store = app(AttachmentStore::class);

$result = $store->driver()->upload('/tmp/photo.jpg', 'avatars/user_1.jpg');
$result = $store->qiniu()->upload('/tmp/photo.jpg', 'avatars/user_1.jpg'); // 指定驱动

$url   = $store->driver()->url('avatars/user_1.jpg');
$url   = $store->driver()->url('avatars/user_1.jpg', ['size' => 'thumb']); // 预设尺寸 / 图片处理参数
$exists = $store->driver()->exists('avatars/user_1.jpg');
$size   = $store->driver()->size('avatars/user_1.jpg');
$mime   = $store->driver()->mimeType('avatars/user_1.jpg');
$store->driver()->delete('avatars/user_1.jpg');
```

驱动接口：

```php
interface DriverInterface
{
    public function upload(string $localPath, string $objectName): array;
    public function delete(string $objectName): bool;
    public function url(string $objectName, array $options = []): string;
    public function exists(string $objectName): bool;
    public function size(string $objectName): int;
    public function mimeType(string $objectName): string;
    public function getDriverName(): string;
    // 另提供 copy / move / listFiles / makeDirectory / deleteDirectory / temporaryUrl /
    // deleteMultiple / lastModified / getMetadata / setVisibility / getVisibility
}
```

> 本地驱动内置路径约束：`objectName` 必须是相对存储根目录的路径，包含 `..`、盘符或空字节会抛出 `InvalidArgumentException`。`copy()` 在 FTP 驱动上不支持原生复制，返回 `false`，调用方需自行降级；FTP 扩展的网络调用为同步阻塞，Swoole/Workerman 常驻运行时建议将大文件上传交由队列处理。

### 2. 上传 Trait（可选）

`AttachmentUploadTrait` 提供 `attachmentUpload(Request $request)` 统一上传入口（常规上传 + 分片上传），需要宿主控制器提供文件上传路由与登录鉴权。校验链：扩展名白名单 → 可执行扩展名拦截 → 文件大小 → 幻数检测；图片额外重写（`image_rewrite`）以剥离恶意代码。分片上传在合并完成后统一执行幻数/体积校验。

```php
use wise\attachment\traits\AttachmentUploadTrait;

class AttachmentController
{
    use AttachmentUploadTrait;

    // 路由示例：POST /api/attachment/upload
    // 分片参数：chunk（从 0 开始）、chunks（总分片数）、chunk_id（可选会话种子）、filename（原文件名）
}
```

安全说明：

- 默认 `upload.allowed_ext` 不包含 `svg`；即使手动加入，`attachmentRewriteImage()` 也会拒绝 SVG（防存储型 XSS）。
- `security.keep_original=true` 时，原图备份到 `security.original_dir`（留空为 `runtime/wise-attachment/originals`），而非上传临时目录。
- 分片临时目录位于系统临时目录 `wise_attachment_chunks/`，由 `wise:attachment:clean` 按保留天数自动清理孤儿目录。

### 3. 模型与多态关联

```php
use think\Model;
use wise\attachment\traits\HasAttachment;

class Article extends Model
{
    use HasAttachment;

    // 可选：自定义关联类型标识，默认使用模型完整类名
    // protected $relationType = 'article';
}

$article = Article::find(1);

$article->attach($attachmentId);        // 添加关联（幂等）
$article->attach([1, 2, 3]);
$attachments = $article->getAttachments(); // 获取附件模型集合
$urls = $article->getAttachmentUrls(['size' => 'thumb']);
$article->syncAttachment([1, 3, 5]);    // 同步关联（先清空再添加）
$article->detach($attachmentId);        // 移除单个关联
$article->detachAttachments([1, 2]);    // 批量移除
$article->clearAttachments();           // 清理全部关联

// 建议模型删除事件自动清理关联
protected static function init()
{
    static::afterDelete(function ($model) {
        $model->clearAttachments();
    });
}
```

其他模型：`AttachmentModel`（主表，软删除 + 变更记录）、`AttachmentRelation`（多态关联）、`AttachmentVersion`（版本记录）、`AttachmentCategory`（分类树）、`AttachmentLog`（操作日志，配合 `LoggableAttachment` Trait）。

版本与回滚：

```php
$attachment->createVersion($uploadResult, $operatorId, '更新图片');
$attachment->rollbackToVersion(1);
$attachment->getProcessedUrl(['size' => 'thumb']);
```

### 4. 删除与清理

```php
// 软删除附件记录（物理文件保留，进入回收站/可还原）
$attachment->delete();

// 物理删除存储文件
$store->driver()->delete($attachment->object_name);
```

```bash
# 清理超过保留期的软删除附件（默认仅删除无业务引用的记录）
php think wise:attachment:clean

php think wise:attachment:clean --days=7     # 覆盖保留天数
php think wise:attachment:clean --force      # 强制删除（跳过引用检查）
php think wise:attachment:clean --dry-run    # 仅预览
```

清理命令同时会清理超过保留期的孤儿分片目录；远程删除返回失败时保留数据库记录并计入错误数。

### 5. 图片处理工具（ImageProcessor）

```php
use wise\attachment\tools\ImageProcessor;

$processor = new ImageProcessor();
$processor->load('/path/to/image.jpg')
    ->resize(800, 600)
    ->quality(90)
    ->save('/path/to/output.jpg');

// 按预设尺寸/参数生成缩略图（返回临时文件路径）
$thumb = $processor->process('/path/to/image.jpg', ['size' => 'thumb']);
$thumb = $processor->process('/path/to/image.jpg', ['width' => 320, 'height' => 240, 'mode' => 'fit']);
```

- 尺寸受 `image.whitelist_sizes` 约束（单边尺寸同样校验）；白名单为空时允许任意尺寸。
- `image.watermark.enabled=true` 且图片尺寸达到 `min_width/min_height` 时，会自动应用配置的文字/图片水印；调用参数中的 `watermark_text` / `watermark_image` 优先。
- 输出临时文件位于系统临时目录，文件名仅使用安全字符；输出格式跟随源图扩展名（支持 jpg/png/gif/webp/bmp）。
- 受信任场景可继续使用 `processEnhanced()` 桥接至 `wise\image` 引擎。

### 6. 图片引擎（`wise\image`）

```php
use wise\image\facade\Image;

// 快捷函数：attachment_image($source)（兼容别名 wise_image($source)）
$saved = attachment_image('/path/to/a.jpg')
    ->parseUrlParams('resize,w_200,h_200/quality,q_80')
    ->save('/path/to/thumb.jpg');

// 或直接使用 ImageManager
$manager = new \wise\image\ImageManager($config);
$manager->open('/path/to/a.jpg')->resize(200, 200, 'lfit')->format('webp')->save('/path/to/a.webp');
```

图片引擎配置位于 `config/wise-attachment.php` 的 `image_engine` 段：

- 驱动：`gd` / `imagick`；处理器：`resize` / `crop` / `watermark` / `format` / `quality` / `rotate` / `blur` / `brightness` / `contrast`（可通过 `ExtPoints::IMAGE_PROCESSOR` 扩展/覆盖）。
- 缓存：`cache.driver` 支持 `file` / `redis`；`cache.lock` 可将单飞锁切换到 `file` / `redis` / `database`。
- 安全：`security.referer`（防盗链）、`security.signature`（URL 签名，启用后 `secret` 必须非空，否则拒绝访问）、`security.ip_blacklist`（支持 IPv4/IPv6 CIDR）、`security.origin_protect`、`security.max_width/max_height`（解码前预检，防大图内存耗尽）、`security.allowed_formats`、`security.file_root`（建议设置为上传根目录）。
- 远程抓取：`remote.enabled` 默认关闭；开启后协议限定、host 黑白名单、DNS 解析后公网 IP 校验、cURL `CURLOPT_RESOLVE` 绑定 / stream 按已校验 IP 直连、手动重定向逐跳校验、大小与超时限制、内容类型与 `getimagesizefromstring` 双重确认。远程抓取为同步网络请求，Swoole 常驻下请确保开启 cURL hook 或使用队列。
- 响应：`response.*` 控制 `Cache-Control` / `ETag` / `Last-Modified` 协商缓存，通过 `response()` 返回 `think\Response`。
- 图片缓存命令：

```bash
php think wise:image:cache-clear     # 清空图片缓存与远程副本
php think wise:image:cache-prune     # 按天数清理缓存
php think wise:image:stats           # 查看缓存占用
```

### 7. HTTP 路由

包内 `RouteRegistrar` 以配置驱动注册以下路由（默认 `web.enable=false`，不注册）：

```
POST   {prefix}/upload    -> \app\api\controller\Attachment@upload
GET    {prefix}/list      -> \app\api\controller\Attachment@getList
GET    {prefix}/info      -> \app\api\controller\Attachment@info
GET    {prefix}/download  -> \app\api\controller\Attachment@download
DELETE {prefix}/delete    -> \app\api\controller\Attachment@delete
```

本包不包含 HTTP 控制器。若宿主提供 `\app\api\controller\Attachment` 与对应登录校验中间件，可在宿主 `config/wise-attachment.php` 中开启：

```php
'web' => [
    'enable'     => true,
    'prefix'     => 'api/attachment',
    'middleware' => [],
    'groups' => [
        'attachment' => [
            'enable'     => true,
            'middleware' => [[\app\common\middleware\AttachmentLogin::class, []]],
        ],
    ],
],
```

> 未配置鉴权中间件且开启路由时，上传/删除接口将直接暴露，请务必先在宿主控制器或 `web.groups.attachment.middleware` 中配置登录校验。

---

## 目录结构

```
wise-attachment/
├── composer.json
├── config/
│   └── wise-attachment.php              # 配置文件（所有配置段）
├── database/
│   └── migrations/                      # 5 张表迁移
└── src/
    ├── attachment/                      # 命名空间 wise\attachment\
    │   ├── AttachmentServiceProvider.php
    │   ├── RouteRegistrar.php           # 配置驱动路由（默认关闭）
    │   ├── RequestState/                # 请求级状态重置
    │   ├── command/Clean.php            # wise:attachment:clean
    │   ├── driver/                      # Local / Ftp / Qiniu / Alioss / Cos / DriverInterface
    │   ├── exception/                   # 断路器异常
    │   ├── factory/AttachmentStore.php  # 驱动工厂（核心入口）
    │   ├── model/                       # Attachment / Relation / Version / Category / Log
    │   ├── tools/ImageProcessor.php     # 缩略图/水印/裁剪工具（GD）
    │   └── traits/                      # AttachmentUploadTrait / HasAttachment / LoggableAttachment
    └── image/                           # 命名空间 wise\image\
        ├── ImageServiceProvider.php
        ├── ImageManager.php             # 图片处理入口
        ├── StatsCollector.php
        ├── helper.php                   # attachment_image() / wise_image()
        ├── cache/                       # CacheManager / CachePathResolver
        ├── command/                     # wise:image:cache-clear / cache-prune / stats
        ├── driver/                      # GD / Imagick
        ├── event/                       # 处理前/后/缓存命中事件
        ├── exception/                   # ErrorCode / ImageException
        ├── facade/Image.php
        ├── processor/                   # 内置处理器链
        ├── remote/RemoteFetcher.php     # 远程抓取（SSRF 防护）
        ├── security/Signer.php          # URL 签名
        └── util/PositionHelper.php
```

---

## 依赖关系

- **必需**：`topthink/framework ^8.0`、`topthink/think-orm ^3.0`、`wiseadmin/wise-support`
- **可选（suggest）**：`qiniu/php-sdk`、`aliyuncs/oss-sdk-php`、`qcloud/cos-sdk-v5`、`topthink/think-migration`、`ext-gd`、`ext-imagick`、`ext-curl`、`ext-ftp`、`ext-fileinfo`

## 许可证

Apache-2.0（见 `LICENSE`）
