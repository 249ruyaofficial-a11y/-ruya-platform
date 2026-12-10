<?php
namespace Ruya\Upload;

/**
 * ClamAvScanner — يتحدث مباشرة مع clamd (ClamAV daemon) عبر بروتوكول
 * INSTREAM على TCP، بدل استدعاء clamscan CLI لكل ملف.
 *
 * لماذا لا clamscan CLI؟
 *   - clamscan يُعيد تحميل قاعدة بيانات الفيروسات كاملة (مئات الميغابايت)
 *     في كل استدعاء — غير عملي على الإطلاق لمسار رفع ملفات في الإنتاج.
 *   - clamd (daemon) يحمّل القاعدة مرة واحدة عند الإقلاع ويبقيها بالذاكرة،
 *     ويُفحص كل ملف خلال ميلي ثانية عبر socket.
 *
 * البروتوكول: راجع "INSTREAM" في توثيق ClamAV الرسمي —
 * https://docs.clamav.net/manual/Usage/Scanning.html
 */
class ClamAvScanner
{
    public const STATUS_CLEAN    = 'clean';
    public const STATUS_INFECTED = 'infected';
    public const STATUS_ERROR    = 'error';

    private const CHUNK_SIZE = 8192; // بايت لكل chunk في INSTREAM

    public function __construct(
        private string $host = 'clamav',
        private int    $port = 3310,
        private float  $timeout = 10.0
    ) {
    }

    /**
     * يفحص ملفاً محلياً عبر clamd.
     *
     * @return array{status:string, signature:?string, message:?string}
     */
    public function scanFile(string $filePath): array
    {
        $handle = @fopen($filePath, 'rb');
        if ($handle === false) {
            return self::result(self::STATUS_ERROR, null, 'تعذّر فتح الملف للفحص');
        }

        try {
            $socket = @fsockopen($this->host, $this->port, $errno, $errstr, $this->timeout);
            if ($socket === false) {
                return self::result(
                    self::STATUS_ERROR,
                    null,
                    "تعذّر الاتصال بخدمة فحص الفيروسات ({$this->host}:{$this->port}) — {$errstr}"
                );
            }

            stream_set_timeout($socket, (int)ceil($this->timeout));

            try {
                fwrite($socket, "zINSTREAM\0");

                while (!feof($handle)) {
                    $chunk = fread($handle, self::CHUNK_SIZE);
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    fwrite($socket, self::frameChunk($chunk));
                }
                // chunk بطول صفر = نهاية الـ stream (مطلوب من البروتوكول)
                fwrite($socket, self::frameChunk(''));

                $response = '';
                $meta     = stream_get_meta_data($socket);
                while (!feof($socket) && empty($meta['timed_out'])) {
                    $part = fread($socket, 4096);
                    if ($part === false || $part === '') {
                        break;
                    }
                    $response .= $part;
                    $meta      = stream_get_meta_data($socket);
                }

                if (!empty($meta['timed_out'])) {
                    return self::result(self::STATUS_ERROR, null, 'انتهت مهلة الاتصال بخدمة فحص الفيروسات');
                }
            } finally {
                fclose($socket);
            }

            return self::parseResponse($response);
        } finally {
            fclose($handle);
        }
    }

    /**
     * يبني frame واحد لبروتوكول INSTREAM:
     * 4 بايت big-endian لطول الـ chunk، ثم محتوى الـ chunk نفسه.
     */
    public static function frameChunk(string $chunk): string
    {
        return pack('N', strlen($chunk)) . $chunk;
    }

    /**
     * يحلل رد clamd النصي، أمثلة حقيقية:
     *   "stream: OK"
     *   "stream: Eicar-Test-Signature FOUND"
     *   "stream: <error message> ERROR"
     *
     * @return array{status:string, signature:?string, message:?string}
     */
    public static function parseResponse(string $response): array
    {
        $response = trim($response, " \0\n\r\t");

        if ($response === '') {
            return self::result(self::STATUS_ERROR, null, 'رد فارغ من خدمة فحص الفيروسات');
        }

        if (str_ends_with($response, 'OK')) {
            return self::result(self::STATUS_CLEAN, null, null);
        }

        if (str_contains($response, 'FOUND')) {
            $sig = trim(str_replace(['stream:', 'FOUND'], '', $response));
            return self::result(self::STATUS_INFECTED, $sig !== '' ? $sig : null, $response);
        }

        return self::result(self::STATUS_ERROR, null, $response);
    }

    /** @return array{status:string, signature:?string, message:?string} */
    private static function result(string $status, ?string $signature, ?string $message): array
    {
        return ['status' => $status, 'signature' => $signature, 'message' => $message];
    }
}
