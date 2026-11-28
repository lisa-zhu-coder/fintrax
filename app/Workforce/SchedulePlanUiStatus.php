<?php

namespace App\Workforce;

final class SchedulePlanUiStatus
{
    public const UNPLANNED = 'unplanned';

    public const DRAFT = 'draft';

    public const PUBLISHED = 'published';

    public const UNPUBLISHED_CHANGES = 'unpublished_changes';

    public static function label(string $status): string
    {
        return match ($status) {
            self::UNPLANNED => 'Sin planificar',
            self::DRAFT => 'Borrador · Sin publicar',
            self::PUBLISHED => 'Publicado',
            self::UNPUBLISHED_CHANGES => 'Cambios sin publicar',
            default => $status,
        };
    }

    public static function badgeClasses(string $status): string
    {
        return match ($status) {
            self::UNPLANNED => 'bg-slate-100 text-slate-600 dark:bg-slate-700/60 dark:text-slate-300',
            self::DRAFT => 'bg-sky-100 text-sky-800 dark:bg-sky-900/40 dark:text-sky-200',
            self::PUBLISHED => 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-200',
            self::UNPUBLISHED_CHANGES => 'bg-amber-100 text-amber-900 dark:bg-amber-900/40 dark:text-amber-200',
            default => 'bg-slate-100 text-slate-600 dark:bg-slate-700 dark:text-slate-300',
        };
    }

    public static function isPublishable(string $status): bool
    {
        return in_array($status, [self::DRAFT, self::UNPUBLISHED_CHANGES], true);
    }
}
