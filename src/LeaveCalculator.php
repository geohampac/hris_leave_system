<?php
class LeaveCalculator
{
    public static function calculateDays(string $startDate, string $endDate): int
    {
        $start = new DateTime($startDate);
        $end   = new DateTime($endDate);
        if ($end < $start) {
            throw new InvalidArgumentException('End date cannot be earlier than start date.');
        }
        return (int)$start->diff($end)->days + 1;
    }

    public static function hasSufficientCredits(int $balance, int $requestedDays): bool
    {
        return $requestedDays > 0 && $balance >= $requestedDays;
    }
}
