<?php
namespace Ruya\Core;

/**
 * Dedicated, least-privilege database interface for account authentication.
 *
 * This connection is intentionally separate from ruya_app. It can read
 * identity and membership records before a tenant has been selected, but it
 * cannot access tenant business tables or update/delete user identities.
 */
final class AuthDatabase
{
    private static ?\PDO $connection = null;

    private static function connection(): \PDO
    {
        if (self::$connection instanceof \PDO) {
            return self::$connection;
        }

        if (!defined('DB_AUTH_USER') || DB_AUTH_USER !== 'ruya_auth'
            || !defined('DB_AUTH_PASS') || DB_AUTH_PASS === '') {
            throw new \RuntimeException('Dedicated ruya_auth database credentials are required');
        }

        $sslMode = defined('DB_SSLMODE') ? DB_SSLMODE : 'prefer';
        $dsn = 'pgsql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';sslmode=' . $sslMode;
        if ($sslMode === 'verify-full') {
            if (!defined('DB_SSLROOTCERT') || !is_readable(DB_SSLROOTCERT)) {
                throw new \RuntimeException('DB_SSLROOTCERT is required for the authentication database connection');
            }
            $dsn .= ';sslrootcert=' . DB_SSLROOTCERT;
        }

        self::$connection = new \PDO($dsn, DB_AUTH_USER, DB_AUTH_PASS, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        self::$connection->exec("SET timezone = 'Asia/Riyadh'");

        return self::$connection;
    }

    public static function fetchOne(string $sql, string $types = '', mixed ...$params): ?array
    {
        $pdo = self::connection();
        $stmt = $pdo->prepare($sql);
        self::bind($stmt, $types, $params);
        $stmt->execute();
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * Create a global identity and (when supplied) its first institution
     * membership atomically using the restricted authentication role.
     */
    public static function createUser(array $data, ?int $institutionId, ?string $roleInInstitution): int
    {
        $allowed = ['username', 'email', 'password', 'role_id'];
        $data = array_intersect_key($data, array_flip($allowed));
        if (count($data) !== 4) {
            throw new \InvalidArgumentException('Invalid user identity fields');
        }

        $pdo = self::connection();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }

        try {
            $columns = array_keys($data);
            $sql = 'INSERT INTO public.users (' . implode(', ', $columns) . ') VALUES ('
                . implode(', ', array_fill(0, count($columns), '?')) . ') RETURNING user_id';
            $stmt = $pdo->prepare($sql);
            self::bind($stmt, self::inferTypes(array_values($data)), array_values($data));
            $stmt->execute();
            $row = $stmt->fetch();
            if (!$row) {
                throw new \RuntimeException('Failed to create user identity');
            }
            $userId = (int)$row['user_id'];

            if ($institutionId !== null) {
                if ($institutionId <= 0 || !$roleInInstitution) {
                    throw new \InvalidArgumentException('A valid institution membership is required');
                }
                $membership = $pdo->prepare(
                    'INSERT INTO public.institution_users (institution_id, user_id, role_in_inst)
                     VALUES (?, ?, ?)'
                );
                self::bind($membership, 'iis', [$institutionId, $userId, $roleInInstitution]);
                $membership->execute();
            }

            if ($ownsTransaction) {
                $pdo->commit();
            }
            return $userId;
        } catch (\Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Run an identity-only operation with a transaction-local authenticated
     * user context. The setting is reset automatically when the transaction ends.
     */
    private static function withAuthUserContext(int $userId, callable $operation): mixed
    {
        if ($userId <= 0) {
            throw new \InvalidArgumentException('A positive authentication user ID is required');
        }

        $pdo = self::connection();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }

        try {
            if (!$ownsTransaction) {
                $state = $pdo->query("SELECT current_setting('ruya.auth_user_id', true) AS auth_user_id")
                    ->fetch(\PDO::FETCH_ASSOC) ?: [];
                if (($state['auth_user_id'] ?? '') !== (string)$userId) {
                    throw new \LogicException('An authentication transaction cannot change user context');
                }
            }

            $context = $pdo->prepare("SELECT set_config('ruya.auth_user_id', ?, true)");
            $context->execute([(string)$userId]);

            $result = $operation($pdo);
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return $result;
        } catch (\Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function createMfaPendingSession(int $userId, string $token, ?string $ipAddress): void
    {
        if ($userId <= 0 || strlen($token) !== 64 || !ctype_xdigit($token)) {
            throw new \\InvalidArgumentException('Invalid MFA pending session input');
        }

        self::withAuthUserContext($userId, static function (\\PDO $pdo) use ($userId, $token, $ipAddress): void {
            $stmt = $pdo->prepare(
                'INSERT INTO public.mfa_pending_sessions (session_token, user_id, ip_address)
                 VALUES (?, ?, ?::inet)
                 ON CONFLICT (session_token) DO NOTHING'
            );
            $stmt->execute([$token, $userId, $ipAddress]);
            if ($stmt->rowCount() !== 1) {
                throw new \\RuntimeException('Could not create an MFA pending session');
            }
        });
    }


    public static function consumeMfaPendingSession(string $token): ?int
    {
        if (strlen($token) !== 64 || !ctype_xdigit($token)) {
            return null;
        }

        $row = self::fetchOne(
            'SELECT public.ruya_consume_mfa_pending_session(?) AS user_id',
            's',
            $token
        );
        return isset($row['user_id']) ? (int)$row['user_id'] : null;
    }

    public static function fetchMfaSecret(int $userId): ?string
    {
        return self::withAuthUserContext($userId, static function (\PDO $pdo) use ($userId): ?string {
            $stmt = $pdo->prepare(
                'SELECT secret FROM public.user_mfa_secrets
                 WHERE user_id = ? AND confirmed_at IS NOT NULL'
            );
            $stmt->execute([$userId]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            return $row ? (string)$row['secret'] : null;
        });
    }

    public static function consumeMfaBackupCode(int $userId, string $codeHash): bool
    {
        return self::withAuthUserContext($userId, static function (\PDO $pdo) use ($userId, $codeHash): bool {
            $stmt = $pdo->prepare(
                'UPDATE public.user_mfa_backup_codes
                    SET used_at = NOW()
                  WHERE user_id = ? AND code_hash = ? AND used_at IS NULL
                RETURNING code_id'
            );
            $stmt->execute([$userId, $codeHash]);
            return (bool)$stmt->fetch(\PDO::FETCH_ASSOC);
        });
    }

    public static function storePasswordReset(int $userId, string $tokenHash, string $expiresAt): void
    {
        if ($userId <= 0 || !preg_match('/^[a-f0-9]{64}$/i', $tokenHash)) {
            throw new \InvalidArgumentException('Invalid password reset request');
        }

        self::withAuthUserContext($userId, static function (\PDO $pdo) use ($userId, $tokenHash, $expiresAt): void {
            $stmt = $pdo->prepare(
                'INSERT INTO public.password_resets (user_id, token_hash, expires_at)
                 VALUES (?, ?, ?)
                 ON CONFLICT (user_id) DO UPDATE
                    SET token_hash = EXCLUDED.token_hash,
                        expires_at = EXCLUDED.expires_at,
                        created_at = NOW()'
            );
            $stmt->execute([$userId, $tokenHash, $expiresAt]);
        });
    }

    public static function findPasswordReset(string $tokenHash): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/i', $tokenHash)) {
            return null;
        }
        return self::fetchOne(
            'SELECT * FROM public.ruya_find_password_reset(?)',
            's',
            $tokenHash
        );
    }

    /**
     * Complete a password reset atomically without granting the web role
     * broad UPDATE access to the global users table.
     */
    public static function resetPassword(int $userId, string $passwordHash): void
    {
        self::withAuthUserContext($userId, static function (\PDO $pdo) use ($userId, $passwordHash): void {
            $update = $pdo->prepare(
                'UPDATE public.users SET password = ?, updated_at = NOW() WHERE user_id = ?'
            );
            self::bind($update, 'si', [$passwordHash, $userId]);
            $update->execute();

            if ($update->rowCount() !== 1) {
                throw new \RuntimeException('The account could not be updated');
            }

            $deleteReset = $pdo->prepare('DELETE FROM public.password_resets WHERE user_id = ?');
            $deleteReset->execute([$userId]);

            $revokeTokens = $pdo->prepare(
                'UPDATE public.api_tokens SET is_revoked = TRUE WHERE user_id = ?'
            );
            $revokeTokens->execute([$userId]);
        });
    }

    private static function inferTypes(array $values): string
    {
        return implode('', array_map(
            static fn($value) => is_int($value) ? 'i' : (is_float($value) ? 'd' : 's'),
            $values
        ));
    }

    private static function bind(\PDOStatement $stmt, string $types, array $params): void
    {
        foreach ($params as $index => $value) {
            $type = $value === null ? \PDO::PARAM_NULL : match($types[$index] ?? 's') {
                'i' => \PDO::PARAM_INT,
                'b' => \PDO::PARAM_BOOL,
                default => \PDO::PARAM_STR,
            };
            $stmt->bindValue($index + 1, $value, $type);
        }
    }
}
