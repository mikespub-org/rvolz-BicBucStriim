<?php

namespace BicBucStriim\Tests\Calibre;

use BicBucStriim\Calibre\Calibre;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Calibre::class)]
class CustomColumnsTest extends TestCase
{
    public static $cdb1;
    public static $cdb2;
    public static $cdb4;

    /** @var ?Calibre */
    public $calibre;

    public function setUp(): void
    {
        self::$cdb1 = dirname(__DIR__, 2) . '/tests/fixtures/metadata_empty.db';
        self::$cdb2 = dirname(__DIR__, 2) . '/tests/fixtures/lib2/metadata.db';
        self::$cdb4 = dirname(__DIR__, 2) . '/tests/fixtures/lib4/metadata.db';

        $this->calibre = new Calibre(self::$cdb2);
    }

    public function tearDown(): void
    {
        $this->calibre = null;
    }

    # Lots of ccs -- one with multiple values
    public function testCustomColumns(): void
    {
        $ccs = $this->calibre->customColumns(7);
        #print_r($ccs);
        $this->assertEquals(9, count($ccs));
        $this->assertEquals('col2a, col2b', $ccs['Col2']['value']);
    }

    # Ignore series ccs for now
    public function testCustomColumnsIgnoreSeries(): void
    {
        $ccs = $this->calibre->customColumns(5);
        #print_r($ccs);
        $this->assertEquals(0, count($ccs));
    }

    # Only one cc
    public function testCustomColumnsJustOneCC(): void
    {
        $ccs = $this->calibre->customColumns(1);
        $this->assertEquals(1, count($ccs));
    }
}
