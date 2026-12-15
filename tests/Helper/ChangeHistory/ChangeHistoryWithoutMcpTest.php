<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\ChangeHistory;

use PHPUnit\Framework\TestCase;

final class ChangeHistoryWithoutMcpTest extends TestCase
{
    private const array SOURCES = [
        'src/Action/ChangeHistory',
        'src/ChangeHistory',
        'src/EventListener/ChangeHistory',
        'src/Helper/ChangeHistory',
        'src/Helper/SubRequest',
        'src/Command/PurgeChangeHistoryCommand.php',
        'src/Event/ChangeHistoryRestoreEvent.php',
        'src/Security/AssistantAttributes.php',
        'src/Resources/config/services_change_history.php',
    ];

    public function test_no_change_history_source_or_service_names_anything_of_the_mcp_tools(): void
    {
        $root = \dirname(__DIR__, 3);
        $mentions = [];
        foreach (self::SOURCES as $source) {
            $files = is_dir($root . '/' . $source) ? new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $source, \FilesystemIterator::SKIP_DOTS)) : [new \SplFileInfo($root . '/' . $source)];
            foreach ($files as $file) {
                self::assertFileExists($file->getPathname());
                if (1 === preg_match('/ApiComponentsBundle\\\\Mcp\\\\|api_components\.mcp\./', (string) file_get_contents($file->getPathname()))) {
                    $mentions[] = substr($file->getPathname(), \strlen($root) + 1);
                }
            }
        }

        self::assertSame([], $mentions);
    }
}
