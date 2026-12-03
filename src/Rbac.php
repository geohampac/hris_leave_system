<?php
class Rbac
{
    public static function canReviewLeaves(string $role): bool
    {
        return in_array($role, ['Admin', 'HR'], true);
    }

    public static function canManageEmployees(string $role): bool
    {
        return $role === 'Admin';
    }
}
