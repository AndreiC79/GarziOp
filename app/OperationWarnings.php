<?php
declare(strict_types=1);

final class OperationWarnings
{
    private static function path(): string { return PROJECT_ROOT . '/storage/config/operation_warning_limits.json'; }

    public static function limits(): array
    {
        $raw = is_file(self::path()) ? json_decode((string)file_get_contents(self::path()), true) : null;
        return ['cesarean'=>(int)($raw['cesarean'] ?? 10), 'major'=>(int)($raw['major'] ?? 5)];
    }

    public static function save(int $cesarean, int $major): void
    {
        if ($cesarean < 1 || $cesarean > 100 || $major < 1 || $major > 100) throw new DomainException('Pragurile trebuie să fie între 1 și 100.');
        $path = self::path();
        if (!is_dir(dirname($path))) mkdir(dirname($path), 0775, true);
        $temporary = tempnam(dirname($path), 'limits_');
        if ($temporary === false || file_put_contents($temporary, json_encode(['cesarean'=>$cesarean,'major'=>$major], JSON_THROW_ON_ERROR), LOCK_EX) === false || !rename($temporary, $path)) {
            throw new RuntimeException('Pragurile nu au putut fi salvate.');
        }
    }

    public static function category(string $name): string
    {
        $name = mb_strtolower($name);
        if (str_contains($name, 'cezarian')) return 'cesarean';
        if (str_contains($name, 'laparo') || str_contains($name, 'deschis')) return 'major';
        return '';
    }
}
