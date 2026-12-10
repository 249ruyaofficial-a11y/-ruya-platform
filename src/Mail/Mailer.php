<?php
namespace Ruya\Mail;

/**
 * Mailer — wraps PHPMailer or falls back to mail()
 * Always use via JobQueue in production
 */
class Mailer
{
    private static array $config = [];

    public static function config(): array
    {
        if (empty(self::$config)) {
            self::$config = [
                'host'     => $_ENV['MAIL_HOST']         ?? getenv('MAIL_HOST')         ?: 'localhost',
                'port'     => (int)($_ENV['MAIL_PORT']   ?? getenv('MAIL_PORT')         ?: 587),
                'user'     => $_ENV['MAIL_USERNAME']      ?? getenv('MAIL_USERNAME')     ?: '',
                'pass'     => $_ENV['MAIL_PASSWORD']      ?? getenv('MAIL_PASSWORD')     ?: '',
                'from'     => $_ENV['MAIL_FROM_ADDRESS']  ?? getenv('MAIL_FROM_ADDRESS') ?: '',
                'fromName' => $_ENV['MAIL_FROM_NAME']     ?? getenv('MAIL_FROM_NAME')    ?: APP_NAME,
                'enc'      => $_ENV['MAIL_ENCRYPTION']    ?? getenv('MAIL_ENCRYPTION')   ?: 'tls',
            ];
        }
        return self::$config;
    }

    /**
     * Send email — uses PHPMailer if available, else mail()
     */
    public static function send(
        string $to,
        string $subject,
        string $htmlBody,
        string $plainText = '',
        array  $attachments = []
    ): bool {
        if (class_exists('PHPMailer\PHPMailer\PHPMailer')) {
            return self::sendViaPhpMailer($to, $subject, $htmlBody, $plainText, $attachments);
        }
        // Fallback
        $headers  = "MIME-Version: 1.0\r\n";
        $headers .= "Content-type: text/html; charset=UTF-8\r\n";
        $headers .= "From: " . self::config()['fromName'] . " <" . self::config()['from'] . ">\r\n";
        return mail($to, $subject, $htmlBody, $headers);
    }

    private static function sendViaPhpMailer(
        string $to,
        string $subject,
        string $htmlBody,
        string $plainText,
        array  $attachments
    ): bool {
        $cfg  = self::config();
        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
        try {
            $mail->isSMTP();
            $mail->Host       = $cfg['host'];
            $mail->SMTPAuth   = !empty($cfg['user']);
            $mail->Username   = $cfg['user'];
            $mail->Password   = $cfg['pass'];
            $mail->SMTPSecure = $cfg['enc'] === 'ssl'
                ? \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS
                : \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
            $mail->Port       = $cfg['port'];
            $mail->CharSet    = 'UTF-8';

            $mail->setFrom($cfg['from'], $cfg['fromName']);
            $mail->addAddress($to);

            $mail->isHTML(true);
            $mail->Subject  = $subject;
            $mail->Body     = $htmlBody;
            $mail->AltBody  = $plainText ?: strip_tags($htmlBody);

            foreach ($attachments as $att) {
                $mail->addAttachment($att['path'], $att['name'] ?? '');
            }

            $mail->send();
            return true;
        } catch (\Throwable $e) {
            \Logger::error('Mail send failed', ['to' => $to, 'error' => $e->getMessage()]);
            return false;
        }
    }

    /** Render a template from views/emails/ */
    public static function renderTemplate(string $template, array $vars = []): string
    {
        // Whitelist template name — no path traversal
        $template = preg_replace('/[^a-z0-9_\-]/', '', strtolower($template));
        if (!$template) return '';

        $file = (defined('RUYA_ROOT') ? RUYA_ROOT : dirname(__DIR__, 2))
              . "/views/emails/{$template}.php";

        if (!file_exists($file)) {
            \Logger::warning("Email template not found: {$template}");
            return '';
        }

        // Sanitize vars — strings only, no objects/closures
        $safeVars = [];
        foreach ($vars as $k => $v) {
            if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $k)) continue; // safe key
            $safeVars[$k] = is_scalar($v) ? (string)$v : '';
        }

        // Isolated scope — vars don't leak to caller
        $render = static function(string $_file, array $_vars): string {
            extract($_vars, EXTR_SKIP);
            ob_start();
            try {
                include $_file;
            } catch (\Throwable $e) {
                ob_end_clean();
                \Logger::error("Email template render failed", ['template' => $_file, 'error' => $e->getMessage()]);
                return '';
            }
            return ob_get_clean() ?: '';
        };

        return $render($file, $safeVars);
    }
}
