<?php
// =====================================================
// app/Models/SubscriptionModel.php
// =====================================================
require_once __DIR__ . '/BaseModel.php';

class SubscriptionModel extends BaseModel {
    protected string $table = 'institution_subscriptions';
    protected string $pk    = 'sub_id';

    // ---- Plans ----

    public function allPlans(): array {
        return $this->db->fetchAll(
            "SELECT * FROM subscription_plans WHERE is_active=TRUE ORDER BY sort_order ASC"
        );
    }

    public function findPlan(string $slug): ?array {
        return $this->db->fetchOne(
            "SELECT * FROM subscription_plans WHERE slug=? AND is_active=TRUE LIMIT 1",
            's', $slug
        );
    }

    // ---- Institution Subscription ----

    public function forInstitution(int $instId): ?array {
        return $this->db->fetchOne(
            "SELECT s.*, p.name as plan_name, p.slug as plan_slug,
             p.max_students, p.max_teachers, p.max_courses,
             p.max_storage_gb, p.features_json
             FROM institution_subscriptions s
             JOIN subscription_plans p ON s.plan_id=p.plan_id
             WHERE s.institution_id=? LIMIT 1",
            'i', $instId
        );
    }

    public function isActive(int $instId): bool {
        $sub = $this->forInstitution($instId);
        if (!$sub) return false;
        return in_array($sub['status'], ['trial','active'])
            && strtotime($sub['current_period_end']) > time();
    }

    public function startTrial(int $instId, string $planSlug = 'basic'): bool {
        $plan = $this->findPlan($planSlug);
        if (!$plan) return false;

        $this->db->query(
            "INSERT INTO institution_subscriptions
             (institution_id, plan_id, status, trial_ends_at, current_period_start, current_period_end)
             VALUES (?,?,'trial', NOW() + INTERVAL '14 days', NOW(), NOW() + INTERVAL '14 days')
             ON CONFLICT (institution_id) DO UPDATE SET
             status='trial',
             trial_ends_at=NOW() + INTERVAL '14 days',
             current_period_end=NOW() + INTERVAL '14 days'",
            'ii', $instId, $plan['plan_id']
        );
        return true;
    }

    public function activate(int $instId, int $planId, int $months = 1): bool {
        $end = date('Y-m-d H:i:s', strtotime("+{$months} months"));
        $this->db->query(
            "INSERT INTO institution_subscriptions
             (institution_id, plan_id, status, current_period_start, current_period_end)
             VALUES (?,?,'active', NOW(), ?)
             ON CONFLICT (institution_id) DO UPDATE SET
             plan_id=EXCLUDED.plan_id, status='active',
             current_period_start=NOW(), current_period_end=EXCLUDED.current_period_end,
             cancelled_at=NULL",
            'iis', $instId, $planId, $end
        );
        return true;
    }

    public function cancel(int $instId, string $reason = ''): void {
        $this->db->query(
            "UPDATE institution_subscriptions
             SET status='cancelled', cancelled_at=NOW(), cancel_reason=?
             WHERE institution_id=?",
            'si', $reason, $instId
        );
    }

    // ---- Limit Checks ----

    public function checkLimit(int $instId, string $resource): array {
        $sub = $this->forInstitution($instId);
        if (!$sub) return ['ok' => false, 'reason' => 'لا يوجد اشتراك نشط'];
        if (!$this->isActive($instId)) return ['ok' => false, 'reason' => 'انتهى اشتراكك — يرجى التجديد'];

        $features = json_decode($sub['features_json'] ?? '[]', true);
        $hasAll   = in_array('all', $features);

        $current = match($resource) {
            'students' => $this->db->count(
                "SELECT COUNT(DISTINCT iu.user_id) c FROM institution_users iu
                 JOIN users u ON iu.user_id=u.user_id
                 WHERE iu.institution_id=? AND u.role_id=?", 'ii', $instId, ROLE_STUDENT),
            'teachers' => $this->db->count(
                "SELECT COUNT(*) c FROM institution_users WHERE institution_id=? AND role_in_inst='teacher'",
                'i', $instId),
            'courses'  => $this->db->count(
                "SELECT COUNT(*) c FROM courses WHERE institution_id=? AND deleted_at IS NULL", 'i', $instId),
            default    => 0,
        };

        $limit = match($resource) {
            'students' => $sub['max_students'],
            'teachers' => $sub['max_teachers'],
            'courses'  => $sub['max_courses'],
            default    => PHP_INT_MAX,
        };

        if ($current >= $limit) {
            return ['ok'=>false,'reason'=>"وصلت للحد الأقصى في خطتك ({$limit} {$resource}). يرجى الترقية"];
        }

        return ['ok' => true, 'current' => $current, 'limit' => $limit];
    }

    public function hasFeature(int $instId, string $feature): bool {
        $sub = $this->forInstitution($instId);
        if (!$sub) return false;
        $features = json_decode($sub['features_json'] ?? '[]', true);
        return in_array('all', $features) || in_array($feature, $features);
    }

    // ---- Branding ----

    public function getBranding(int $instId): array {
        $b = $this->db->fetchOne(
            "SELECT * FROM institution_branding WHERE institution_id=? LIMIT 1", 'i', $instId
        );
        return $b ?: [
            'primary_color' => '#4a6cf7',
            'accent_color'  => '#f59e0b',
            'font_family'   => 'Cairo',
            'logo_url'      => null,
            'custom_css'    => null,
            'footer_text'   => null,
            'custom_domain' => null,
        ];
    }

    public function saveBranding(int $instId, array $data): void {
        $allowed = ['logo_url','favicon_url','primary_color','accent_color',
                    'font_family','custom_css','footer_text','support_email'];
        $safe    = array_intersect_key($data, array_flip($allowed));

        $this->db->query(
            "INSERT INTO institution_branding (institution_id, " . implode(',', array_keys($safe)) . ")
             VALUES (" . $instId . "," . implode(',', array_fill(0, count($safe), '?')) . ")
             ON CONFLICT (institution_id, setting_key) DO UPDATE SET " .
             implode(',', array_map(fn($k) => "$k=EXCLUDED.$k", array_keys($safe))),
            str_repeat('s', count($safe)),
            ...array_values($safe)
        );
    }

    // ---- Invoices ----

    public function createInvoice(int $instId, int $planId, float $amount, string $currency = 'USD'): int|false {
        $number = 'INV-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -6));
        return $this->db->insert(
            "INSERT INTO invoices (institution_id, plan_id, amount, currency, status, period_start, period_end, invoice_number)
             VALUES (?,?,?,?,'open', NOW(), NOW() + INTERVAL '1 month',?)",
            'iidss', $instId, $planId, $amount, $currency, $number
        );
    }

    public function getInvoices(int $instId, int $limit = 12): array {
        return $this->db->fetchAll(
            "SELECT i.*, p.name as plan_name
             FROM invoices i JOIN subscription_plans p ON i.plan_id=p.plan_id
             WHERE i.institution_id=? ORDER BY i.created_at DESC LIMIT ?",
            'ii', $instId, $limit
        );
    }

    // ---- Usage ----

    public function recordUsage(int $instId): void {
        $month    = date('Y-m');
        $students = $this->db->count(
            "SELECT COUNT(DISTINCT iu.user_id) c FROM institution_users iu
             JOIN users u ON iu.user_id=u.user_id WHERE iu.institution_id=? AND u.role_id=?",
            'ii', $instId, ROLE_STUDENT
        );
        $teachers = $this->db->count(
            "SELECT COUNT(*) c FROM institution_users WHERE institution_id=? AND role_in_inst='teacher'",
            'i', $instId
        );
        $courses  = $this->db->count(
            "SELECT COUNT(*) c FROM courses WHERE institution_id=? AND deleted_at IS NULL", 'i', $instId
        );

        $this->db->query(
            "INSERT INTO institution_usage (institution_id, month_year, active_students, active_teachers, total_courses)
             VALUES (?,?,?,?,?)
             ON CONFLICT (institution_id, year, month) DO UPDATE SET
             active_students=EXCLUDED.active_students,
             active_teachers=EXCLUDED.active_teachers,
             total_courses=EXCLUDED.total_courses,
             recorded_at=NOW()",
            'isiii', $instId, $month, $students, $teachers, $courses
        );
    }
}
