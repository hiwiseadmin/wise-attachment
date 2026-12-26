<?php
declare(strict_types=1);

/**
 * UploadController 上传控制器功能测试
 *
 * 测试上传文件校验、常规上传成功、上传失败等场景。
 * 使用真实 think\File 对象避免 SplFileInfo mock 限制。
 */
namespace wise\attachment\tests\Feature;

use PHPUnit\Framework\TestCase;
use think\facade\Config;
use think\Request;
use wise\attachment\traits\AttachmentUploadTrait;
use wise\attachment\driver\DriverInterface;
use wise\attachment\factory\AttachmentStore;

class UploadControllerTest extends TestCase
{
    /**
     * 临时文件目录
     * @var string
     */
    private $tempDir;

    /**
     * @var AttachmentStore
     */
    private $store;

    /**
     * @var DriverInterface&\PHPUnit\Framework\MockObject\MockObject
     */
    private $driverMock;

    /**
     * 测试前准备
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wise_upload_test_' . uniqid('', true);
        mkdir($this->tempDir, 0755, true);

        Config::set([
            'stores' => [
                'wise_attachment_test' => [
                    'type' => 'file',
                    'path' => $this->tempDir . DIRECTORY_SEPARATOR . 'cache',
                ],
            ],
        ], 'cache');
        Config::set([
            'circuit' => ['store' => 'wise_attachment_test'],
        ], 'wise-attachment');

        $this->driverMock = $this->createMock(DriverInterface::class);

        $this->store = $this->getMockBuilder(AttachmentStore::class)
            ->onlyMethods(['driver'])
            ->getMock();

        $this->store->method('driver')
            ->willReturn($this->driverMock);
    }

    /**
     * 测试后清理
     */
    protected function tearDown(): void
    {
        if ($this->tempDir && is_dir($this->tempDir)) {
            $this->delTree($this->tempDir);
        }
        parent::tearDown();
    }

    /**
     * 配置上传限制
     */
    private function configureUploadLimits(string $allowedExt = 'jpg,jpeg,png,gif,pdf', int $maxSizeMb = 50): void
    {
        Config::set([
            'upload'   => array_merge(Config::get('wise-attachment.upload', []), [
                'allowed_ext'   => $allowedExt,
                'max_size'      => $maxSizeMb,
                'path_format'   => 'Y/m/d',
                'name_strategy' => 'md5',
            ]),
            'security' => array_merge(Config::get('wise-attachment.security', []), [
                'magic_number_check' => false,
                'image_rewrite'      => false,
            ]),
        ], 'wise-attachment');
    }


    /**
     * @test 测试上传无文件时返回 400 错误
     */
    public function testUploadWithoutFileReturns400Error(): void
    {
        $this->configureUploadLimits();

        $request = $this->createMockRequest(null, []);

        $controller = $this->createUploadController();
        $response   = $controller->upload($request);

        $data = json_decode($response->getContent(), true);
        $this->assertEquals(400, $data['code']);
        $this->assertStringContainsString('未检测到上传文件', $data['msg']);
    }


    /**
     * @test 测试上传不允许的扩展名返回 422 错误
     */
    public function testUploadWithDisallowedExtensionReturns422Error(): void
    {
        $this->configureUploadLimits('jpg,png,gif');

        $realFile = $this->createRealFile('test.exe', 'application/x-msdownload', 1);
        $request  = $this->createMockRequest($realFile, []);

        $controller = $this->createUploadController();
        $response   = $controller->upload($request);

        $data = json_decode($response->getContent(), true);
        $this->assertEquals(422, $data['code']);
        $this->assertStringContainsString('不允许的文件类型', $data['msg']);
        $this->assertStringContainsString('exe', $data['msg']);
    }


    /**
     * @test 测试上传超大文件返回错误响应
     */
    public function testUploadWithOversizedFileReturnsError(): void
    {
        $this->configureUploadLimits('jpg,png', 1);

        $realFile = $this->createRealFile('large.jpg', 'image/jpeg', 2 * 1024 * 1024 + 1);
        $request  = $this->createMockRequest($realFile, []);

        $controller = $this->createUploadController();
        $response   = $controller->upload($request);

        $data = json_decode($response->getContent(), true);
        $this->assertNotEquals(200, $data['code'], '超大文件不应返回成功响应');
        $this->assertArrayHasKey('msg', $data);
    }


    /**
     * @test 测试成功上传返回 200 和附件数据
     */
    public function testSuccessfulUploadReturns200WithAttachmentData(): void
    {
        $this->configureUploadLimits();

        $this->driverMock->method('upload')
            ->willReturn([
                'url'       => '/uploads/2024/01/01/abc123.jpg',
                'path'      => '2024/01/01/abc123.jpg',
                'size'      => 20480,
                'mime_type' => 'image/jpeg',
                'storage'   => 'local',
                'width'     => 800,
                'height'    => 600,
            ]);
        $this->driverMock->method('getDriverName')
            ->willReturn('local');

        $realFile = $this->createRealFile('photo.jpg', 'image/jpeg', 20480);
        $request  = $this->createMockRequest($realFile, []);

        $controller = $this->createUploadController();
        $response   = $controller->upload($request);

        $data = json_decode($response->getContent(), true);
        $this->assertEquals(0, $data['code']);
        $this->assertEquals('上传成功', $data['msg']);
        $this->assertArrayHasKey('url', $data['data']);
        $this->assertArrayHasKey('size', $data['data']);
        $this->assertArrayHasKey('mime', $data['data']);
        $this->assertArrayHasKey('width', $data['data']);
        $this->assertArrayHasKey('height', $data['data']);
        $this->assertArrayHasKey('is_image', $data['data']);
        $this->assertEquals('/uploads/2024/01/01/abc123.jpg', $data['data']['url']);
        $this->assertEquals(20480, $data['data']['size']);
        $this->assertEquals(800, $data['data']['width']);
        $this->assertEquals(600, $data['data']['height']);
        $this->assertEquals(1, $data['data']['is_image']);
    }


    /**
     * @test 测试上传过程中抛异常返回 500 错误
     */
    public function testUploadExceptionReturns500Error(): void
    {
        $this->configureUploadLimits();

        $this->driverMock->method('upload')
            ->willThrowException(new \RuntimeException('存储服务不可用'));

        $realFile = $this->createRealFile('photo.jpg', 'image/jpeg', 1024);
        $request  = $this->createMockRequest($realFile, []);

        $env    = app('env');
        $before = $env->get('APP_DEBUG');

        $controller = $this->createUploadController();

        $env->set('APP_DEBUG', false);

        try {
            $response = $controller->upload($request);
        } finally {
            $env->set('APP_DEBUG', $before);
        }

        $data = json_decode($response->getContent(), true);
        $this->assertEquals(500, $data['code']);
        $this->assertEquals('上传失败，请稍后重试', $data['msg']);
    }

    /**
     * @test 测试 image_rewrite=false 时 SVG 仍被拒绝（防存储型 XSS）
     */
    public function testSvgIsRejectedEvenWhenImageRewriteDisabled(): void
    {
        $this->configureUploadLimits('jpg,png,svg');

        Config::set([
            'security' => array_merge(Config::get('wise-attachment.security', []), [
                'magic_number_check' => false,
                'image_rewrite'      => false,
            ]),
        ], 'wise-attachment');

        $realFile = $this->createRealFile('evil.svg', 'image/svg+xml', 40);
        file_put_contents($realFile->getPathname(), '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');

        $this->driverMock->expects($this->never())->method('upload');

        $request = $this->createMockRequest($realFile, []);
        $controller = $this->createUploadController();
        $response = $controller->upload($request);
        $data = json_decode($response->getContent(), true);

        $this->assertEquals(500, $data['code']);
        $this->assertNotEquals('上传成功', (string) ($data['msg'] ?? ''));
    }

    /**
     * @test 测试默认幻数校验下分片上传：非首片不被幻数误杀，合并后再校验
     */
    public function testChunkedUploadWithMagicNumberCheckEnabled(): void
    {
        $this->configureUploadLimits('jpg');
        Config::set([
            'upload' => array_merge(Config::get('wise-attachment.upload', []), [
                'allowed_ext'   => 'jpg',
                'max_size'      => 50,
                'path_format'   => 'Y/m/d',
                'name_strategy' => 'md5',
            ]),
            'security' => array_merge(Config::get('wise-attachment.security', []), [
                'magic_number_check' => true,
                'image_rewrite'      => false,
            ]),
        ], 'wise-attachment');

        $this->driverMock->method('upload')->willReturn([
            'url'       => '/uploads/2024/01/01/chunk.jpg',
            'path'      => '2024/01/01/chunk.jpg',
            'size'      => 204,
            'mime_type' => 'image/jpeg',
            'storage'   => 'local',
            'width'     => 0,
            'height'    => 0,
        ]);
        $this->driverMock->method('getDriverName')->willReturn('local');

        $part0 = "\xFF\xD8\xFF\xE0" . str_repeat('A', 100);
        $part1 = str_repeat('B', 100);
        $chunkId = 'chunk_session_' . uniqid('', true);

        $controller = $this->createUploadController();

        $res0 = $controller->upload($this->createMockRequest(
            $this->createUploadedFileFromContent('part0.jpg', $part0),
            ['chunk' => 0, 'chunks' => 2, 'chunk_id' => $chunkId, 'filename' => 'chunk.jpg']
        ));
        $data0 = json_decode($res0->getContent(), true);
        $this->assertEquals(0, $data0['code'], (string) ($data0['msg'] ?? ''));

        $res1 = $controller->upload($this->createMockRequest(
            $this->createUploadedFileFromContent('part1.jpg', $part1),
            ['chunk' => 1, 'chunks' => 2, 'chunk_id' => $chunkId, 'filename' => 'chunk.jpg']
        ));
        $data1 = json_decode($res1->getContent(), true);
        $this->assertEquals(0, $data1['code'], (string) ($data1['msg'] ?? ''));
        $this->assertArrayHasKey('id', $data1['data'] ?? []);
    }

    /**
     * @test 测试分片序号越界返回 422
     */
    public function testChunkIndexOutOfRangeIsRejected(): void
    {
        $this->configureUploadLimits('jpg');

        $controller = $this->createUploadController();
        $response = $controller->upload($this->createMockRequest(
            $this->createUploadedFileFromContent('part.jpg', "\xFF\xD8\xFF\xE0" . str_repeat('A', 10)),
            ['chunk' => 5, 'chunks' => 2, 'chunk_id' => 'bad_' . uniqid('', true), 'filename' => 'a.jpg']
        ));
        $data = json_decode($response->getContent(), true);

        $this->assertEquals(422, $data['code']);
    }


    /**
     * 创建用于测试的 Request 对象（使用匿名类绕过 mock 问题）
     *
     * @param mixed $file   文件对象，null 表示无文件
     * @param array $params 请求参数
     * @return Request
     */
    private function createMockRequest($file, array $params): Request
    {
        $fileResult  = $file;
        $paramsArray = $params;

        return new class($fileResult, $paramsArray) extends Request {
            private $mockFile;
            private $mockParams;

            public function __construct($file, $params)
            {
                $this->mockFile   = $file;
                $this->mockParams = $params;
            }

            public function file($name = null)
            {
                return $this->mockFile;
            }

            public function param($name = '', $default = null, $filter = '')
            {
                return $this->mockParams[$name] ?? $default;
            }
        };
    }

    /**
     * 按给定内容创建 UploadedFile mock
     *
     * @param string $name    原文件名
     * @param string $content 文件内容
     * @return \think\file\UploadedFile&\PHPUnit\Framework\MockObject\MockObject
     */
    private function createUploadedFileFromContent(string $name, string $content)
    {
        $path = $this->tempDir . DIRECTORY_SEPARATOR . uniqid('chunk_', true) . '_' . $name;
        file_put_contents($path, $content);
        $ext = pathinfo($name, PATHINFO_EXTENSION);

        $file = $this->getMockBuilder(\think\file\UploadedFile::class)
            ->setConstructorArgs([$path, $name, 'image/jpeg'])
            ->onlyMethods(['getMime', 'getSize', 'getOriginalExtension', 'getOriginalName'])
            ->getMock();

        $file->method('getMime')->willReturn('image/jpeg');
        $file->method('getSize')->willReturn(strlen($content));
        $file->method('getOriginalExtension')->willReturn($ext);
        $file->method('getOriginalName')->willReturn($name);

        return $file;
    }

    /**
     * 创建模拟的 think\File 对象用于测试
     *
     * @param string $name     文件名
     * @param string $mimeType MIME 类型
     * @param int    $minSize  最小文件大小
     * @return \think\File&\PHPUnit\Framework\MockObject\MockObject
     */
    private function createRealFile(string $name, string $mimeType, int $minSize)
    {
        $ext  = pathinfo($name, PATHINFO_EXTENSION);
        $path = $this->tempDir . DIRECTORY_SEPARATOR . $name;

        file_put_contents($path, str_repeat('X', $minSize));

        $file = $this->getMockBuilder(\think\file\UploadedFile::class)
            ->setConstructorArgs([$path, $name, $mimeType])
            ->onlyMethods(['getMime', 'getSize', 'getOriginalExtension', 'getOriginalName'])
            ->getMock();

        $file->method('getMime')->willReturn($mimeType);
        $file->method('getSize')->willReturn($minSize);
        $file->method('getOriginalExtension')->willReturn($ext);
        $file->method('getOriginalName')->willReturn($name);

        return $file;
    }

    /**
     * 创建被测控制器替身
     *
     * 上传能力已从 UploadController 迁移到 AttachmentUploadTrait，
     * 这里用匿名类引入 trait 并注入 AttachmentStore，保持原测试的调用形态（upload()）。
     */
    private function createUploadController(): object
    {
        $store = $this->store;

        return new class($store) {
            use AttachmentUploadTrait;

            public function __construct(\wise\attachment\factory\AttachmentStore $store)
            {
                $this->attachmentStore = $store;
            }

            public function upload(Request $request)
            {
                return $this->attachmentUpload($request);
            }
        };
    }

    /**
     * 递归删除目录
     */
    private function delTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $files = array_diff(scandir($dir) ?: [], ['.', '..']);
        foreach ($files as $file) {
            $path = $dir . DIRECTORY_SEPARATOR . $file;
            is_dir($path) ? $this->delTree($path) : unlink($path);
        }
        rmdir($dir);
    }
}
