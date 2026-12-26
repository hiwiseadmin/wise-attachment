<?php
declare(strict_types=1);

/**
 * 附件清理命令
 *
 * 物理删除超过保留期限的软删除附件。
 * 默认仅删除不再被任何业务模型引用的附件（可通过 --force 强制删除）。
 *
 * 使用:
 *   php think wise:attachment:clean                 # 安全清理
 *   php think wise:attachment:clean --days=7         # 保留 7 天
 *   php think wise:attachment:clean --force          # 忽略引用强制清理
 *   php think wise:attachment:clean --dry-run        # 预览将要删除的附件
 */
namespace wise\attachment\command;

use think\console\Command;
use think\console\Input;
use think\console\Output;
use think\console\input\Option;
use think\facade\Config;
use wise\attachment\factory\AttachmentStore;
use wise\attachment\model\AttachmentModel;
use wise\attachment\model\AttachmentRelation;

class Clean extends Command
{
    /**
     * 配置命令
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('wise:attachment:clean')
            ->setDescription('清理超过保留期限的软删除附件')
            ->addOption('days',    'd', Option::VALUE_OPTIONAL, '保留天数（覆盖配置）', null)
            ->addOption('force',   'f', Option::VALUE_NONE,     '强制删除，跳过引用检查')
            ->addOption('dry-run', null, Option::VALUE_NONE,    '预览模式，仅显示将要删除的附件，不实际删除');
    }

    /**
     * 执行清理
     *
     * @param Input  $input
     * @param Output $output
     * @return int
     */
    protected function execute(Input $input, Output $output): int
    {
        $daysOption    = $input->getOption('days');
        $retentionDays = is_numeric($daysOption) ? (int) $daysOption : (int) Config::get('wise-attachment.clean.retention_days', 30);
        if ($retentionDays <= 0) {
            $output->error("保留天数必须大于 0，当前值: {$retentionDays}");
            return 1;
        }
        $batchSize     = (int) Config::get('wise-attachment.clean.batch_size', 100);
        $force         = (bool) $input->getOption('force');
        $dryRun        = (bool) $input->getOption('dry-run');

        $cutoffTime = time() - ($retentionDays * 86400);
        $cutoffDate = date('Y-m-d H:i:s', $cutoffTime);

        $output->info("═══════════════════════════════════");
        $output->info("  附件清理任务启动");
        $output->info("═══════════════════════════════════");
        $output->info("  保留天数: {$retentionDays} 天（截止: " . date('Y-m-d H:i:s', $cutoffTime) . "）");
        $output->info("  批次大小: {$batchSize}");
        $output->info("  执行模式: " . ($dryRun ? '预览模式（不执行删除）' : ($force ? '强制模式（跳过引用检查）' : '安全模式（检查引用）')));
        $output->writeln('');

        $store = app()->make(AttachmentStore::class);

        $totalDeleted   = 0;
        $totalSkipped   = 0;
        $totalErrors    = 0;
        $totalProcessed = 0;

        AttachmentModel::onlyTrashed()
            ->where('delete_time', '<=', $cutoffDate)
            ->chunk($batchSize, function ($attachments) use ($store, $force, $dryRun, $output, &$totalDeleted, &$totalSkipped, &$totalErrors, &$totalProcessed) {
                $referencedIds = [];
                if (!$force) {
                    $ids = array_map('intval', $attachments->column('id'));

                    $referencedIds = array_map('intval', AttachmentRelation::whereIn('attachment_id', $ids)
                        ->distinct()
                        ->column('attachment_id'));

                    $dedupReferencedIds = array_map('intval', AttachmentModel::whereIn('original_attachment_id', $ids)
                        ->where('is_duplicate', 1)
                        ->distinct()
                        ->column('original_attachment_id'));

                    $referencedIds = array_values(array_unique(array_merge($referencedIds, $dedupReferencedIds)));
                }

                foreach ($attachments as $attachment) {
                    $totalProcessed++;

                    if (!$force && in_array($attachment->id, $referencedIds, true)) {
                        $totalSkipped++;
                        if ($output->isVerbose()) {
                            $output->writeln("  [跳过] #{$attachment->id} — 仍被业务模型引用");
                        }
                        continue;
                    }

                    if ($dryRun) {
                        $totalDeleted++;
                        $output->writeln("  [预览] 将删除 #{$attachment->id} — {$attachment->object_name}");
                        continue;
                    }

                    try {
                        $driver  = $store->driver($attachment->storage);
                        $deleted = $driver->delete($attachment->object_name);
                        if ($deleted === false) {
                            throw new \RuntimeException('存储端删除失败');
                        }

                        $attachment->force(true)->delete();

                        $totalDeleted++;
                        if ($output->isVerbose()) {
                            $output->writeln("  [完成] 已删除 #{$attachment->id} — {$attachment->object_name}");
                        }
                    } catch (\Throwable $e) {
                        $totalErrors++;
                        $output->writeln("  [错误] #{$attachment->id} (storage: {$attachment->storage}) — {$e->getMessage()}");
                    }
                }
            });

        $this->cleanupOrphanChunks($cutoffTime, $dryRun, $output);

        $output->writeln('');
        $output->info("═══════════════════════════════════");
        $output->info("  清理完成！");
        $output->info("  处理数量: {$totalProcessed}");
        $output->info("  已删除:   {$totalDeleted}" . ($dryRun ? '（预览模式）' : ''));
        $output->info("  已跳过:   {$totalSkipped}（仍被引用）");
        $output->info("  出错:     {$totalErrors}");
        $output->info("═══════════════════════════════════");

        return 0;
    }

    /**
     * 清理过期孤儿分片目录
     *
     * 分片上传在 upload 阶段写入 `.last_active` 心跳；异常中断/放弃的会话
     * 超过保留期限后由本方法物理清理，避免临时目录无限增长。
     *
     * @param int    $cutoffTime 截止时间戳
     * @param bool   $dryRun     是否仅预览
     * @param Output $output     控制台输出
     * @return void
     */
    protected function cleanupOrphanChunks(int $cutoffTime, bool $dryRun, Output $output): void
    {
        $root = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'wise_attachment_chunks';
        if (!is_dir($root)) {
            return;
        }

        $items = @scandir($root);
        if (!is_array($items)) {
            return;
        }

        $removed = 0;
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $dir = $root . DIRECTORY_SEPARATOR . $item;
            if (!is_dir($dir)) {
                continue;
            }

            $lastActive = @filemtime($dir . DIRECTORY_SEPARATOR . '.last_active');
            if ($lastActive === false) {
                $lastActive = @filemtime($dir);
            }
            if ($lastActive === false || $lastActive > $cutoffTime) {
                continue;
            }

            if ($dryRun) {
                $removed++;
                $output->writeln("  [预览] 将清理孤儿分片目录 — {$item}");
                continue;
            }

            try {
                $this->deleteTree($dir);
                $removed++;
            } catch (\Throwable $e) {
                $output->writeln("  [错误] 分片目录清理失败 {$item} — {$e->getMessage()}");
            }
        }

        if ($removed > 0) {
            $output->writeln("  孤儿分片目录: " . ($dryRun ? "{$removed}（预览）" : $removed));
        }
    }

    /**
     * 递归删除目录及文件
     *
     * @param string $dir 目录路径
     * @return void
     */
    protected function deleteTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $files = @scandir($dir);
        if (!is_array($files)) {
            return;
        }
        foreach ($files as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $file;
            if (is_dir($path)) {
                $this->deleteTree($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
