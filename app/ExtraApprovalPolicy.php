<?php

declare(strict_types=1);

final class ExtraApprovalPolicy
{
    public static function canReview(PDO $db, int $userId, string $username): bool
    {
        if (in_array(strtolower($username), ['cucu.andrei', 'traian.maier'], true)) {
            return true;
        }

        return (bool) array_intersect(['platform_admin', 'super_admin'], Auth::roles($db, $userId));
    }
}
