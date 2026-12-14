<?php
declare(strict_types=1);

/** The four JPS water-level statuses. */
final class Risk
{
    public const NAMES = [0 => 'Normal', 1 => 'Alert', 2 => 'Warning', 3 => 'Danger'];
    public const MALAY = [0 => 'Normal', 1 => 'Waspada', 2 => 'Amaran', 3 => 'Bahaya'];
    public const CSS   = [0 => 'normal', 1 => 'alert', 2 => 'warning', 3 => 'danger'];
    public const COLOR = [0 => '#2E7D4F', 1 => '#E3B505', 2 => '#E06C00', 3 => '#C62828'];

    public static function name(mixed $level): string
    {
        return $level === null ? 'No data' : (self::NAMES[(int) $level] ?? 'Unknown');
    }

    public static function css(mixed $level): string
    {
        return $level === null ? 'none' : (self::CSS[(int) $level] ?? 'none');
    }

    public static function badge(mixed $level, bool $withMalay = false): string
    {
        $label = self::name($level);
        if ($withMalay && $level !== null) {
            $label .= ' <span class="badge-ms">' . self::MALAY[(int) $level] . '</span>';
        }
        return '<span class="badge badge-' . self::css($level) . '">' . $label . '</span>';
    }
}
