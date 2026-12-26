<?php
declare(strict_types=1);

namespace wise\attachment\tests\Unit;

use PHPUnit\Framework\TestCase;

class HelperTest extends TestCase
{
    public function testHelperFunctionsAreRegisteredIdempotently(): void
    {
        $file = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'image' . DIRECTORY_SEPARATOR . 'helper.php';

        require_once $file;
        require_once $file;

        $this->assertTrue(function_exists('attachment_image'));
        $this->assertTrue(function_exists('wise_image'));
    }
}
