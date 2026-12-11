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
     * Complete a password reset atomically without granting the web role
     * broad UPDATE access to the global users table.
     */
    public static function resetPassword(int $userId, string $passwordHash): void
    {
        $pdo = self::connection();
        $pdo->beginTransaction();
        try {
            $update = $pdo->prepare(
                'UPDATE public.users SET password = ?, updated_at = NOW() WHERE user_id = ?'
            );
            self::bind($update, 'si', [$passwordHash, $userId]);
            $update->execute();

            if ($update->rowCount() !== 1) {
                throw new \RuntimeException('The account could not be updated');
            }

            $deleteReset = $pdo->prepare('DELETE FROM public.password_resets WHERE user_id = ?');
            self::bind($deleteReset, 'i', [$userId]);
            $deleteReset->execute();

            $revokeTokens = $pdo->prepare(
                'UPDATE public.api_tokens SET is_revoked = TRUE WHERE user_id = ?'
            );
            self::bind($revokeTokens, 'i', [$userId]);
            $revokeTokens->execute();

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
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
