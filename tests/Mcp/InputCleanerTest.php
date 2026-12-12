<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Mcp;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Helper\RichText\CleanedInput;
use Silverback\ApiComponentsBundle\Helper\RichText\RichTextCleaner;
use Silverback\ApiComponentsBundle\Mcp\InputCleaner;
use Silverback\ApiComponentsBundle\Mcp\ToolRefusedException;

#[CoversClass(InputCleaner::class)]
final class InputCleanerTest extends TestCase
{
    public function test_a_tool_keeps_only_images_on_the_configured_hosts(): void
    {
        $cleaner = new InputCleaner(new RichTextCleaner(['cdn.example']));

        $cleaned = $cleaner->clean(['v' => '<p>a</p><img src="https://cdn.example/a.jpg"><img src="https://other.example/b.jpg" alt="B">', 'n' => ['w' => '<img src="https://other.example/c.jpg">']]);

        self::assertEquals(new CleanedInput(['v' => '<p>a</p><img src="https://cdn.example/a.jpg" /><img alt="B" />', 'n' => ['w' => '<img />']], ['v', 'n.w']), $cleaned);
    }

    public function test_a_tool_never_keeps_a_data_image(): void
    {
        $cleaned = (new InputCleaner(new RichTextCleaner(['cdn.example'])))->clean(['v' => '<p>a</p><img src="data:image/png;base64,iVBORw0KGgo=" alt="A">']);

        self::assertEquals(new CleanedInput(['v' => '<p>a</p><img alt="A" />'], ['v']), $cleaned);
    }

    public function test_a_tool_keeps_a_heading_id_only_when_the_module_can_link_to_it(): void
    {
        $cleaned = (new InputCleaner(new RichTextCleaner()))->clean(['v' => '<h2 id="hours">Hours</h2><h3 id="1 bad">Bad</h3><p id="hours">x</p>']);

        self::assertEquals(new CleanedInput(['v' => '<h2 id="hours">Hours</h2><h3>Bad</h3><p>x</p>'], ['v']), $cleaned);
    }

    public function test_a_tool_keeps_a_language_and_direction_only_when_they_are_valid(): void
    {
        $cleaned = (new InputCleaner(new RichTextCleaner()))->clean(['v' => '<p lang="fr-CA" dir="RTL">a</p><p lang="en_GB" dir="sideways" class="c">b</p>']);

        self::assertEquals(new CleanedInput(['v' => '<p lang="fr-CA" dir="RTL">a</p><p class="c">b</p>'], ['v']), $cleaned);
    }

    public function test_a_refused_value_refuses_the_tool_call_with_its_path_and_reason(): void
    {
        $this->expectExceptionObject(new ToolRefusedException('a.b: the text contains a null character or is not valid UTF-8.'));

        (new InputCleaner(new RichTextCleaner()))->clean(['a' => ['b' => "\0"]]);
    }
}
