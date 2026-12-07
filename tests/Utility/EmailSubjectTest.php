<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Utility;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Utility\EmailSubject;
use Symfony\Component\Mime\Email;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

class EmailSubjectTest extends TestCase
{
    #[DataProvider('autoescapeStrategies')]
    public function test_a_subject_is_plain_text_whatever_the_autoescape_strategy(string|false $autoescape): void
    {
        $twig = new Environment(new ArrayLoader(), ['autoescape' => $autoescape]);

        self::assertSame("Welcome to Tom & Jerry's <site>", EmailSubject::render($twig, 'Welcome to {{ website_name }}', ['website_name' => "Tom & Jerry's <site>"]));
    }

    public static function autoescapeStrategies(): iterable
    {
        yield 'html' => ['html'];
        yield 'by template name' => ['name'];
        yield 'off' => [false];
    }

    #[DataProvider('lineBreaks')]
    public function test_a_line_break_in_a_name_cannot_add_a_header(string $lineBreak): void
    {
        $subject = EmailSubject::render(new Environment(new ArrayLoader()), 'Welcome to {{ website_name }}', ['website_name' => 'Site' . $lineBreak . 'Bcc: other@example.com']);
        $headers = (new Email())->subject($subject)->getHeaders()->toString();

        self::assertStringContainsString('other@example.com', $headers);
        self::assertDoesNotMatchRegularExpression('/^Bcc:/mi', str_replace("\r", "\n", $headers));
    }

    public static function lineBreaks(): iterable
    {
        yield 'a line feed' => ["\n"];
        yield 'a carriage return' => ["\r"];
        yield 'both' => ["\r\n"];
    }
}
