<?php
namespace Ruya\Queue\Jobs;

/**
 * RefreshMaterializedViewsJob — بديل الـ trigger المباشر
 * يُشغَّل من cron كل 5 دقائق بدلاً من trigger على كل INSERT
 *
 * Cron schedule: every five minutes (see config/crontab).
 */
class RefreshMaterializedViewsJob
{
    public string $queue = 'low';

    private const VIEWS = [
        'mv_student_progress',
        'mv_institution_stats',
        'mv_attendance_summary',
        'mv_quiz_performance',
    ];

    public function handle(array $payload, \Database $db): void
    {
        // System maintenance job; it is dispatched only with explicit global scope.
        $institutionId = $payload['institution_id'] ?? null;
        \Logger::info('RefreshMaterializedViewsJob started', [
            'institution_id' => $institutionId,
        ]);

        foreach (self::VIEWS as $view) {
            try {
                $start = hrtime(true);
                $db->query("REFRESH MATERIALIZED VIEW CONCURRENTLY {$view}");
                $ms = (int)((hrtime(true) - $start) / 1e6);
                \Logger::info("MV refreshed", ['view' => $view, 'ms' => $ms]);
            } catch (\Throwable $e) {
                \Logger::error("MV refresh failed", ['view' => $view, 'error' => $e->getMessage()]);
            }
        }

        $db->query(
            "INSERT INTO mv_refresh_meta (view_name, last_refresh)
             SELECT v, NOW() FROM unnest(?::text[]) AS v
             ON CONFLICT (view_name) DO UPDATE SET last_refresh = NOW()",
            's', '{' . implode(',', self::VIEWS) . '}'
        );
    }
}
