# Changelog

All notable changes to this project will be documented in this file.

## [Unreleased]

## [1.0.4] - 2026-12-26

### 修复
- 本地存储驱动 `getFullPath()` 增加根目录约束，拒绝 `..`、绝对路径与盘符穿越并做 realpath 前缀校验，修复任意文件读/写/删/列目录问题。
- 阿里云 OSS / 七牛 / 腾讯云 COS 驱动修复 `base_path` 重复拼接导致的上传 URL 与后续 delete/move/getMetadata 错位问题。
- 分片上传在默认安全配置下可用：分片仅做扩展名白名单与单片大小校验，幻数/图片重写在合并后执行；校验分片序号范围，并提供孤儿分片清理。
- 修复 SVG 原样放行导致的存储型 XSS 风险，统一上传安全校验；远程抓取补齐 SSRF / DNS 重绑定 / 重定向与大小限制，图片处理补充图片炸弹与内存释放保护。
- 常驻运行时增加请求级状态重置，清理处理器缓存与容器实例（含 GD 资源释放），避免跨请求复用旧 Request。

## [1.0.3] - 2026-11-25

### Added
- 首个公开发布版本

[1.0.3]: https://github.com/hiwiseadmin/wise-attachment/releases/tag/v1.0.3

[Unreleased]: https://github.com/hiwiseadmin/wise-attachment/compare/v1.0.4...HEAD
[1.0.4]: https://github.com/hiwiseadmin/wise-attachment/releases/tag/v1.0.4
