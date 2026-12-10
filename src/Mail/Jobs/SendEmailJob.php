<?php
namespace Ruya\Mail\Jobs;

use Ruya\Mail\Mailer;

/**
 * SendEmailJob — إرسال بريد إلكتروني من Queue
 * Payload: to, subject, template (or body), vars, attachments, attempt
 */
class SendEmailJob
{
    private const MAX_RETRIES    = 3;
    private const BASE_DELAY_SEC = 5;   // 5s → 25s → 125s (exponential)

    // أخطاء دائمة — لا فائدة من إعادة المحاولة
    private const PERMANENT_ERRORS = [
        'invalid address',
        'recipients failed',
        'user unknown',
        '550',  // Mailbox not found
        '551',  // User not local
        '553',  // Mailbox name not allowed
    ];

    public function handle(array $payload, \Database $db): void
    {
        $to          = trim($payload['to']          ?? '');
        $subject     = trim($payload['subject']     ?? '');
        $template    = $payload['template']          ?? '';
        $vars        = $payload['vars']              ?? [];
        $body        = $payload['body']              ?? '';
        $attachments = $payload['attachments']       ?? [];

        // ── Validation ──────────────────────────────────
        if (!$to || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            \Logger::warning('SendEmailJob: invalid or missing to', ['to' => $to]);
            return; // خطأ دائم — لا retry
        }

        if (!$subject) {
            \Logger::warning('SendEmailJob: missing subject', ['to' => $to]);
            return;
        }

        // ── Resolve body ────────────────────────────────
        if ($template && !$body) {
            $body = Mailer::renderTemplate($template, $vars);
        }

        if (!$body) {
            \Logger::warning('SendEmailJob: empty body', ['to' => $to, 'template' => $template]);
            return;
        }

        // ── Send with Retry + Exponential Backoff ───────
        $lastError = '';

        for ($try = 1; $try <= self::MAX_RETRIES; $try++) {

            if ($try > 1) {
                // Exponential backoff: 5s, 25s, 125s
                $delay = self::BASE_DELAY_SEC ** $try;
                \Logger::info('SendEmailJob: retrying', [
                    'to'      => $to,
                    'attempt' => $try,
                    'delay_s' => $delay,
                ]);
                sleep($delay);
            }

            try {
                $ok = Mailer::send($to, $subject, $body, '', $attachments);

                if ($ok) {
                    \Logger::info('Email sent', [
                        'to'      => $to,
                        'subject' => mb_substr($subject, 0, 60),
                        'attempt' => $try,
                    ]);
                    return; // ✅ نجح
                }

                $lastError = 'Mailer::send returned false';

            } catch (\Throwable $e) {
                $lastError = $e->getMessage();

                // خطأ دائم؟ — لا فائدة من المحاولة مجدداً
                foreach (self::PERMANENT_ERRORS as $pattern) {
                    if (stripos($lastError, $pattern) !== false) {
                        \Logger::error('SendEmailJob: permanent failure, aborting retries', [
                            'to'    => $to,
                            'error' => $lastError,
                        ]);
                        return;
                    }
                }

                \Logger::warning('SendEmailJob: attempt failed', [
                    'to'      => $to,
                    'attempt' => $try,
                    'error'   => $lastError,
                ]);
            }
        }

        // استُنفدت كل المحاولات — أطلق Exception ليُسجِّلها الـ JobQueue كـ failed
        throw new \RuntimeException(sprintf(
            'SendEmailJob: failed after %d attempts for <%s>. Last error: %s',
            self::MAX_RETRIES,
            $to,
            $lastError
        ));
    }
}
