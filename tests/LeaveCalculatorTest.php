<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/LeaveCalculator.php';

final class LeaveCalculatorTest extends TestCase
{
    public function testCalculateDaysInclusive(): void
    {
        $this->assertSame(3, LeaveCalculator::calculateDays('2026-12-10', '2026-12-12'));
    }

    public function testSufficientCredits(): void
    {
        $this->assertTrue(LeaveCalculator::hasSufficientCredits(15, 5));
        $this->assertFalse(LeaveCalculator::hasSufficientCredits(3, 5));
    }
}
