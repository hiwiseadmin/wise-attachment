<?php
declare(strict_types=1);

/**
 * 本地存储驱动
 *
 * 将文件存储在服务器本地磁盘。
 * 支持基本的图片处理 URL 生成（通过 ImageProcessor）。
 */
namespace wise\attachment\driver;

use think\facade\Config;
use wise\attachment\tools\ImageProcessor;
use wise\support\runtime\Runtime;

class Local implements DriverInterface
{
    use \wise\support\connector\StorageConnectorTrait;

    /**
     * 驱动配置
     *
     * @var array
     */
    protected $config;

    /**
     * 图片处理器实例（延迟加载）
     *
     * @var ImageProcessor|null
     */
    protected $imageProcessor = null;

    /**
     * 构造函数
     *
     * @param array $config 驱动配置
     */
    public function __construct(array $config = [])
    {
        $this->config = array_merge(
            Config::get('wise-attachment.drivers.local', []),
            $config
        );
        $this->ensureRootPath();
    }

    /**
     * 确保上传根目录存在
     *
     * @return void
     */
    protected function ensureRootPath(): void
    {
        $rootPath = rtrim($this->config['root_path'], '/\\') . DIRECTORY_SEPARATOR;

        if (!is_dir($rootPath) && !@mkdir($rootPath, 0755, true) && !is_dir($rootPath)) {
            return;
        }
    }

    /**
     * 获取文件的完整本地路径
     *
     * 只接受相对存储根目录的对象名：拒绝 `..`、绝对路径、盘符与空字节，
     * 防止 `delete/copy/move/listFiles` 等操作越出 root_path。
     *
     * @param string $objectName 存储对象名
     * @return string
     * @throws \InvalidArgumentException 对象名非法时
     */
    protected function getFullPath(string $objectName): string
    {
        $root = rtrim(str_replace('\\', '/', (string) ($this->config['root_path'] ?? '')), '/');
        $name = str_replace('\\', '/', trim($objectName));

        if (str_contains($name, "\0")) {
            throw new \InvalidArgumentException('非法的存储对象名');
        }

        $name = ltrim($name, '/');
        $segments = $name === '' ? [] : explode('/', $name);
        $safe = [];
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..' || preg_match('/^[A-Za-z]:$/', $segment) === 1) {
                throw new \InvalidArgumentException("存储对象名包含非法路径段: {$objectName}");
            }
            $safe[] = $segment;
        }

        return $root . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $safe);
    }

    /**
     * 上传文件到本地存储
     *
     * @param string $localPath  本地临时文件路径
     * @param string $objectName 存储对象名（相对路径）
     * @return array 标准化返回信息
     * @throws \RuntimeException
     */
    public function upload(string $localPath, string $objectName): array
    {
        if (trim($objectName, "/\\ \t\n\r\0\x0B") === '') {
            throw new \InvalidArgumentException('存储对象名不能为空');
        }

        $fullPath = $this->getFullPath($objectName);

        $targetDir = dirname($fullPath);
        if (!is_dir($targetDir) && !@mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
            throw new \RuntimeException("上传目录创建失败: {$targetDir}");
        }

        if (@rename($localPath, $fullPath) === false) {
            if (!copy($localPath, $fullPath)) {
                throw new \RuntimeException("文件复制失败: {$objectName}");
            }
            @unlink($localPath);
        }

        $size     = (int) (filesize($fullPath) ?: 0);
        $mimeType = mime_content_type($fullPath) ?: 'application/octet-stream';

        $imageSize = @getimagesize($fullPath);
        $width     = $imageSize ? $imageSize[0] : 0;
        $height    = $imageSize ? $imageSize[1] : 0;

        return [
            'url'       => $this->url($objectName),
            'path'      => $objectName,
            'size'      => $size,
            'mime_type' => $mimeType,
            'storage'   => 'local',
            'width'     => $width,
            'height'    => $height,
        ];
    }

    /**
     * 删除存储中的文件
     *
     * @param string $objectName 存储对象名（相对路径）
     * @return bool
     */
    public function delete(string $objectName): bool
    {
        $fullPath = $this->getFullPath($objectName);
        if (file_exists($fullPath)) {
            return unlink($fullPath);
        }
        return true;
    }

    /**
     * 获取文件访问 URL（支持图片处理参数）
     *
     * @param string $objectName 存储对象名（相对路径）
     * @param array  $options    可选参数：width, height, size, quality
     * @return string
     */
    public function url(string $objectName, array $options = []): string
    {
        $baseUrl = rtrim($this->config['base_url'], '/');

        if (!empty($options)) {
            $thumbUrl = $this->generateThumbnail($objectName, $options);
            if ($thumbUrl !== null) {
                return $thumbUrl;
            }
        }

        return $baseUrl . '/' . ltrim($objectName, '/');
    }

    /**
     * 生成缩略图
     *
     * @param string $objectName 源文件对象名
     * @param array  $options    处理参数
     * @return string|null 缩略图 URL，失败返回 null
     */
    protected function generateThumbnail(string $objectName, array $options): ?string
    {
        $fullPath = $this->getFullPath($objectName);

        if (!file_exists($fullPath)) {
            return null;
        }

        $mime = mime_content_type($fullPath);
        $imageMimes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/bmp'];
        if (!in_array($mime, $imageMimes, true)) {
            return null;
        }

        try {
            $sizeKey = (string) ($options['size'] ?? md5(serialize($options)));
            $sizeKey = preg_replace('/[^A-Za-z0-9_\-]/', '', $sizeKey) ?: md5(serialize($options));

            $thumbDir = trim(str_replace('\\', '/', (string) (\think\facade\Config::get('wise-attachment.image.thumb_dir', 'thumb') ?: 'thumb')), '/');
            $thumbDirParts = [];
            foreach (explode('/', $thumbDir) as $part) {
                if ($part === '' || $part === '.') {
                    continue;
                }
                if ($part === '..') {
                    throw new \InvalidArgumentException('image.thumb_dir 不允许包含 ..');
                }
                $thumbDirParts[] = $part;
            }
            $thumbPrefix = $thumbDirParts === [] ? '' : implode('/', $thumbDirParts) . '/';

            $thumbName  = $thumbPrefix . $sizeKey . '_' . basename($objectName);
            $thumbFull  = $this->getFullPath($thumbName);

            if (file_exists($thumbFull)) {
                return rtrim($this->config['base_url'], '/') . '/' . ltrim($thumbName, '/');
            }

            $processor  = $this->getImageProcessor();
            $thumbPath  = $processor->process($fullPath, $options);

            $thumbDir = dirname($thumbFull);
            if (!is_dir($thumbDir) && !@mkdir($thumbDir, 0755, true) && !is_dir($thumbDir)) {
                return null;
            }

            if (@rename($thumbPath, $thumbFull) === false) {
                if (!copy($thumbPath, $thumbFull)) {
                    @unlink($thumbPath);
                    return null;
                }
                @unlink($thumbPath);
            }

            return rtrim($this->config['base_url'], '/') . '/' . ltrim($thumbName, '/');
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * 获取图片处理器实例
     *
     * @return ImageProcessor
     */
    protected function getImageProcessor(): ImageProcessor
    {
        if ($this->imageProcessor === null) {
            $this->imageProcessor = app()->make(ImageProcessor::class);
        }
        return $this->imageProcessor;
    }

    /**
     * 检查文件是否存在
     *
     * @param string $objectName 存储对象名（相对路径）
     * @return bool
     */
    public function exists(string $objectName): bool
    {
        return file_exists($this->getFullPath($objectName));
    }

    /**
     * 获取文件大小
     *
     * @param string $objectName 存储对象名（相对路径）
     * @return int 文件大小（字节），不存在返回 0
     */
    public function size(string $objectName): int
    {
        $fullPath = $this->getFullPath($objectName);
        return file_exists($fullPath) ? (int) filesize($fullPath) : 0;
    }

    /**
     * 获取文件 MIME 类型
     *
     * @param string $objectName 存储对象名（相对路径）
     * @return string
     */
    public function mimeType(string $objectName): string
    {
        $fullPath = $this->getFullPath($objectName);
        return file_exists($fullPath) ? (mime_content_type($fullPath) ?: 'application/octet-stream') : '';
    }

    /**
     * 获取驱动标识名称
     *
     * @return string
     */
    public function getDriverName(): string
    {
        return 'local';
    }

    /**
     * 复制文件
     *
     * @param string $source      源文件对象名
     * @param string $destination 目标文件对象名
     * @return bool
     */
    public function copy(string $source, string $destination): bool
    {
        $srcPath  = $this->getFullPath($source);
        $destPath = $this->getFullPath($destination);

        if (!file_exists($srcPath)) {
            return false;
        }

        $destDir = dirname($destPath);
        if (!is_dir($destDir)) {
            mkdir($destDir, 0755, true);
        }

        return copy($srcPath, $destPath);
    }

    /**
     * 移动/重命名文件
     *
     * @param string $source      源文件对象名
     * @param string $destination 目标文件对象名
     * @return bool
     */
    public function move(string $source, string $destination): bool
    {
        $srcPath  = $this->getFullPath($source);
        $destPath = $this->getFullPath($destination);

        if (!file_exists($srcPath)) {
            return false;
        }

        $destDir = dirname($destPath);
        if (!is_dir($destDir)) {
            mkdir($destDir, 0755, true);
        }

        return rename($srcPath, $destPath);
    }

    /**
     * 列出目录下的文件
     *
     * @param string $directory 目录路径
     * @param bool   $recursive 是否递归
     * @return array
     */
    public function listFiles(string $directory = '', bool $recursive = false): array
    {
        $dirPath = $this->getFullPath($directory);

        if (!is_dir($dirPath)) {
            return [];
        }

        $files  = [];
        $items  = scandir($dirPath);
        $max    = 1000;
        $count  = 0;

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            if ($count >= $max) {
                break;
            }

            $fullItemPath = $dirPath . DIRECTORY_SEPARATOR . $item;
            $relPath      = ($directory === '') ? $item : $directory . '/' . $item;

            if (is_dir($fullItemPath)) {
                if ($recursive) {
                    $subFiles = $this->listFiles($relPath, true);
                    foreach ($subFiles as $sf) {
                        if ($count >= $max) {
                            break;
                        }
                        $files[] = $sf;
                        $count++;
                    }
                }
            } else {
                $files[] = [
                    'key'           => $relPath,
                    'size'          => (int) filesize($fullItemPath),
                    'last_modified' => (int) filemtime($fullItemPath),
                ];
                $count++;
            }
        }

        return $files;
    }

    /**
     * 创建目录
     *
     * @param string $directory 目录路径
     * @return bool
     */
    public function makeDirectory(string $directory): bool
    {
        if (trim($directory, "/\\ \t\n\r\0\x0B") === '') {
            return false;
        }

        $dirPath = $this->getFullPath($directory);

        if (is_dir($dirPath)) {
            return true;
        }

        return mkdir($dirPath, 0755, true);
    }

    /**
     * 删除目录（含子文件）
     *
     * @param string $directory 目录路径
     * @return bool
     */
    public function deleteDirectory(string $directory): bool
    {
        if (trim($directory, "/\\ \t\n\r\0\x0B") === '') {
            return false;
        }

        $dirPath = $this->getFullPath($directory);

        if (!is_dir($dirPath)) {
            return true;
        }

        $items = scandir($dirPath);
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $fullPath = $dirPath . DIRECTORY_SEPARATOR . $item;

            if (is_dir($fullPath)) {
                $this->deleteDirectory($directory . '/' . $item);
            } else {
                unlink($fullPath);
            }
        }

        return rmdir($dirPath);
    }

    /**
     * 获取临时签名 URL
     *
     * @param string $objectName 存储对象名
     * @param int    $expires    过期秒数
     * @param array  $options    额外选项
     * @return string
     */
    public function temporaryUrl(string $objectName, int $expires = 3600, array $options = []): string
    {
        $secret = $this->config['app_secret'] ?? '';
        if ($secret === '') {
            throw new \RuntimeException('本地存储驱动缺少 app_secret 配置，无法生成安全临时 URL');
        }
        $deadline = time() + $expires;
        $token  = hash_hmac('sha256', $objectName . '|' . $deadline, $secret);

        return $this->url($objectName, $options) . '?token=' . $token . '&expires=' . $deadline;
    }

    /**
     * 批量删除文件
     *
     * @param array $objectNames 对象名数组
     * @return array ['success' => int, 'failed' => int]
     */
    public function deleteMultiple(array $objectNames): array
    {
        $success = 0;
        $failed  = 0;

        foreach ($objectNames as $objectName) {
            if ($this->delete($objectName)) {
                $success++;
            } else {
                $failed++;
            }
        }

        return ['success' => $success, 'failed' => $failed];
    }

    /**
     * 获取文件最后修改时间
     *
     * @param string $objectName 存储对象名
     * @return int Unix 时间戳
     */
    public function lastModified(string $objectName): int
    {
        $fullPath = $this->getFullPath($objectName);

        return file_exists($fullPath) ? (int) filemtime($fullPath) : 0;
    }

    /**
     * 获取文件元数据
     *
     * @param string $objectName 存储对象名
     * @return array
     */
    public function getMetadata(string $objectName): array
    {
        $fullPath = $this->getFullPath($objectName);

        if (!file_exists($fullPath)) {
            return [];
        }

        $stat  = stat($fullPath);
        $mime  = mime_content_type($fullPath) ?: 'application/octet-stream';

        return [
            'size'          => (int) ($stat['size'] ?? 0),
            'mime'          => $mime,
            'last_modified' => (int) ($stat['mtime'] ?? 0),
            'visibility'    => $this->getVisibility($objectName),
        ];
    }

    /**
     * 设置文件可见性
     *
     * @param string $objectName 存储对象名
     * @param string $visibility 'public' 或 'private'
     * @return bool
     */
    public function setVisibility(string $objectName, string $visibility): bool
    {
        $fullPath = $this->getFullPath($objectName);
        $dirPath  = dirname($fullPath);
        $visFile  = $dirPath . DIRECTORY_SEPARATOR . '.visibility';

        $fp = fopen($visFile, 'c+');
        if ($fp === false) {
            return false;
        }

        try {
            $locked = false;
            for ($attempt = 0; $attempt < 50; $attempt++) {
                if (flock($fp, LOCK_EX | LOCK_NB)) {
                    $locked = true;
                    break;
                }
                Runtime::sleep(0.01);
            }

            if (!$locked) {
                fclose($fp);
                return false;
            }

            $raw  = stream_get_contents($fp);
            $data = ($raw !== false && $raw !== '') ? json_decode($raw, true) : [];
            if (!is_array($data)) {
                $data = [];
            }

            $filename        = basename($objectName);
            $data[$filename] = $visibility;

            $encoded = json_encode($data, JSON_UNESCAPED_UNICODE);
            ftruncate($fp, 0);
            rewind($fp);
            $written = fwrite($fp, $encoded);
            return $written === strlen($encoded);
        } finally {
            if (is_resource($fp)) {
                flock($fp, LOCK_UN);
                fclose($fp);
            }
        }
    }

    /**
     * 获取文件可见性
     *
     * @param string $objectName 存储对象名
     * @return string 'public' 或 'private'
     */
    public function getVisibility(string $objectName): string
    {
        $fullPath = $this->getFullPath($objectName);
        $dirPath  = dirname($fullPath);
        $visFile  = $dirPath . DIRECTORY_SEPARATOR . '.visibility';

        if (!file_exists($visFile)) {
            return 'public';
        }

        $fp = fopen($visFile, 'r');
        if ($fp === false) {
            return 'public';
        }

        try {
            $locked = false;
            for ($attempt = 0; $attempt < 20; $attempt++) {
                if (flock($fp, LOCK_SH | LOCK_NB)) {
                    $locked = true;
                    break;
                }
                Runtime::sleep(0.01);
            }

            if (!$locked) {
                return 'public';
            }

            $raw  = stream_get_contents($fp);
            $data = ($raw !== false && $raw !== '') ? json_decode($raw, true) : [];
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }

        if (!is_array($data)) {
            return 'public';
        }

        $filename = basename($objectName);

        return $data[$filename] ?? 'public';
    }
}
