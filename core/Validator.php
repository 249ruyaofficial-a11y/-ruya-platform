<?php
namespace Ruya\Core;

// =====================================================
// core/Validator.php — Centralized Input Validation
// =====================================================

class Validator
{
    private array $errors = [];
    private array $data   = [];

    public function __construct(array $data)
    {
        $this->data = $data;
    }

    public static function make(array $data, array $rules): self
    {
        $v = new self($data);
        $v->validate($rules);
        return $v;
    }

    public function validate(array $rules): void
    {
        foreach ($rules as $field => $ruleSet) {
            $value = $this->data[$field] ?? null;
            foreach (explode('|', $ruleSet) as $rule) {
                [$ruleName, $param] = array_pad(explode(':', $rule, 2), 2, null);
                $this->applyRule($field, $value, $ruleName, $param);
            }
        }
    }

    private function applyRule(string $field, mixed $value, string $rule, ?string $param): void
    {
        switch ($rule) {
            case 'required':
                if (!self::isPresent($value)) {
                    $this->errors[$field][] = "الحقل {$field} مطلوب";
                }
                break;
            case 'email':
                if ($value !== null && $value !== '' && !self::isEmail($value)) {
                    $this->errors[$field][] = "البريد الإلكتروني غير صالح";
                }
                break;
            case 'min':
                if (is_string($value) && mb_strlen($value) < (int)$param) {
                    $this->errors[$field][] = "الحقل {$field} يجب أن يكون {$param} أحرف على الأقل";
                }
                break;
            case 'max':
                if (is_string($value) && mb_strlen($value) > (int)$param) {
                    $this->errors[$field][] = "الحقل {$field} لا يجب أن يتجاوز {$param} حرفاً";
                }
                break;
            case 'integer':
                if ($value !== null && $value !== '' && !filter_var($value, FILTER_VALIDATE_INT)) {
                    $this->errors[$field][] = "الحقل {$field} يجب أن يكون رقماً صحيحاً";
                }
                break;
            case 'numeric':
                if ($value !== null && $value !== '' && !is_numeric($value)) {
                    $this->errors[$field][] = "الحقل {$field} يجب أن يكون رقماً";
                }
                break;
            case 'in':
                $allowed = explode(',', $param ?? '');
                if ($value !== null && !in_array($value, $allowed)) {
                    $this->errors[$field][] = "القيمة غير مسموحة للحقل {$field}";
                }
                break;

            case 'numeric':
                if ($value !== null && $value !== '' && !is_numeric($value)) {
                    $this->errors[$field][] = "الحقل {$field} يجب أن يكون رقماً";
                }
                break;
            case 'integer':
                if ($value !== null && $value !== '' && filter_var($value, FILTER_VALIDATE_INT) === false) {
                    $this->errors[$field][] = "الحقل {$field} يجب أن يكون عدداً صحيحاً";
                }
                break;
            case 'in':
                $allowed = explode(',', (string)$param);
                if ($value !== null && $value !== '' && !in_array($value, $allowed, true)) {
                    $this->errors[$field][] = "القيمة غير مسموحة في الحقل {$field}";
                }
                break;
            case 'not_in':
                $blocked = explode(',', (string)$param);
                if ($value !== null && in_array($value, $blocked, true)) {
                    $this->errors[$field][] = "القيمة محجوبة في الحقل {$field}";
                }
                break;
            case 'between':
                [$minV, $maxV] = explode(',', (string)$param);
                if ($value !== null && is_numeric($value) && ((float)$value < (float)$minV || (float)$value > (float)$maxV)) {
                    $this->errors[$field][] = "الحقل {$field} يجب أن يكون بين {$minV} و {$maxV}";
                }
                break;
            case 'confirmed':
                $confirm = $this->data[$field . '_confirmation'] ?? null;
                if ($value !== $confirm) {
                    $this->errors[$field][] = "تأكيد الحقل {$field} غير متطابق";
                }
                break;
            case 'unique_email':
                // Placeholder — implement with DB check in controller
                break;

            case 'url':
                if ($value !== null && $value !== '' && !filter_var($value, FILTER_VALIDATE_URL)) {
                    $this->errors[$field][] = "الرابط غير صالح";
                }
                break;
            case 'phone':
                if ($value !== null && $value !== '' && !preg_match('/^\+?[0-9\s\-]{7,20}$/', $value)) {
                    $this->errors[$field][] = "رقم الهاتف غير صالح";
                }
                break;
            case 'regex':
                if ($value !== null && $value !== '' && !preg_match($param, $value)) {
                    $this->errors[$field][] = "قيمة الحقل {$field} غير صالحة";
                }
                break;
            case 'date':
                if ($value !== null && $value !== '' && strtotime($value) === false) {
                    $this->errors[$field][] = "تاريخ {$field} غير صالح";
                }
                break;
            case 'confirmed':
                $confirm = $this->data[$field . '_confirmation'] ?? '';
                if ($value !== $confirm) {
                    $this->errors[$field][] = "الحقل {$field} لا يتطابق مع التأكيد";
                }
                break;
        }
    }

    public function fails(): bool   { return !empty($this->errors); }
    public function passes(): bool  { return empty($this->errors); }
    public function errors(): array { return $this->errors; }
    public function firstError(): string
    {
        foreach ($this->errors as $fieldErrors) {
            return $fieldErrors[0] ?? '';
        }
        return '';
    }

    // ---- Legacy chaining API (backward-compat with AdminController) ----

    public function required(string $field, string $label = ''): static
    {
        $value = $this->data[$field] ?? null;
        if (!self::isPresent($value)) {
            $this->errors[$field][] = ($label ?: $field) . ' مطلوب';
        }
        return $this;
    }

    public function max(string $field, int $max, string $label = ''): static
    {
        $value = $this->data[$field] ?? null;
        if ($value !== null && mb_strlen((string)$value) > $max) {
            $this->errors[$field][] = ($label ?: $field) . " لا يجب أن يتجاوز {$max} حرفاً";
        }
        return $this;
    }

    public function email(string $field): static
    {
        $value = $this->data[$field] ?? null;
        if ($value !== null && $value !== '' && !self::isEmail((string)$value)) {
            $this->errors[$field][] = 'البريد الإلكتروني غير صالح';
        }
        return $this;
    }

    public function phone(string $field): static
    {
        $value = $this->data[$field] ?? null;
        if ($value !== null && $value !== '' && !preg_match('/^\+?[0-9\s\-]{7,20}$/', (string)$value)) {
            $this->errors[$field][] = 'رقم الهاتف غير صالح';
        }
        return $this;
    }

    public function get(string $field, mixed $default = ''): mixed
    {
        return $this->data[$field] ?? $default;
    }



    // v18 CRITICAL FIX: كانت هذه الدالة static معرَّفة بنفس اسم required()
    // الموجودة أعلاه كـ instance method — خطأ PHP فادح (Cannot redeclare)
    // يمنع تحميل core/Validator.php بالكامل. أُعيدت التسمية إلى isPresent().
    public static function isPresent(mixed $value): bool
    {
        if ($value === null || $value === false) return false;
        return trim((string)$value) !== '';
    }

    public static function isEmail(string $email): bool
    {
        return (bool)filter_var(trim($email), FILTER_VALIDATE_EMAIL);
    }

    public static function inRange(int|float $val, int|float $min, int|float $max): bool
    {
        return $val >= $min && $val <= $max;
    }

    public static function isUrl(string $url): bool
    {
        return (bool)filter_var($url, FILTER_VALIDATE_URL);
    }

    public static function isAlphaNum(string $val): bool
    {
        return (bool)preg_match('/^[a-zA-Z0-9_\-]+$/', $val);
    }

    public static function sanitize(mixed $val, int $maxLen = 255): string
    {
        return \Security::sanitizeString((string)$val, $maxLen);
    }
}
