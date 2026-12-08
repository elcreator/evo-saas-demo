<?php

namespace EvoSaasDemo\Tests;

use EvoSaasDemo\RetiredGroup;
use PHPUnit\Framework\TestCase;

/** The old "Member articles" group: only the seed's articles leave it; another document keeps it. */
final class RetiredGroupTest extends TestCase
{
    public function testOnlySeededDocumentsLeaveAndTheGroupGoesWhenEmpty(): void
    {
        self::assertSame(['remove' => [10, 11], 'drop' => true], RetiredGroup::plan([10, 11], [10, 11, 12]));
    }

    public function testAnotherDocumentKeepsTheGroup(): void
    {
        self::assertSame(['remove' => [10], 'drop' => false], RetiredGroup::plan([10, 99], [10, 11]));
    }

    public function testNoSeededDocumentInTheGroup(): void
    {
        self::assertSame(['remove' => [], 'drop' => false], RetiredGroup::plan([99], [10, 11]));
    }

    public function testAnEmptyGroupGoes(): void
    {
        self::assertSame(['remove' => [], 'drop' => true], RetiredGroup::plan([], [10]));
    }

    public function testIdsAsStringsFromTheDatabase(): void
    {
        self::assertSame(['remove' => [10], 'drop' => false], RetiredGroup::plan(['10', '99', '10'], ['10']));
    }
}
