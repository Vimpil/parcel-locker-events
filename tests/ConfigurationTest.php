<?php

declare(strict_types=1);

namespace Lockers\Tests;

use PHPUnit\Framework\TestCase;

final class ConfigurationTest extends TestCase
{
    public function testAnEmptyPasswordStaysEmpty(): void
    {
        putenv('LOCKERS_TEST_SETTING=');
        self::assertSame('', setting('LOCKERS_TEST_SETTING', 'default'));
        putenv('LOCKERS_TEST_SETTING');
        self::assertSame('default', setting('LOCKERS_TEST_SETTING', 'default'));
    }
}
