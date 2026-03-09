<?php
declare(strict_types=1);

/**
 * Resolve shared PDO instance for the RemoteAccessor web layer.
 */
function remoteaccessor_pdo(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $candidates = [];
    $apiBootstrap = __DIR__ . '/API/db.php';
    if (is_file($apiBootstrap)) {
        $candidates[] = static function () use ($apiBootstrap) {
            return require_once $apiBootstrap;
        };
    }

    $candidates[] = static function () {
        return $GLOBALS['pdo'] ?? null;
    };

    foreach (['getPdo', 'getPDO', 'getDb', 'getDbConnection', 'db'] as $factory) {
        if (function_exists($factory)) {
            $candidates[] = static function () use ($factory) {
                return $factory();
            };
        }
    }

    $candidates[] = static function () {
        $dsn = getenv('REMOTEACCESOR_DB_DSN') ?: getenv('DB_DSN');
        $user = getenv('REMOTEACCESOR_DB_USER') ?: getenv('DB_USER');
        $password = getenv('REMOTEACCESOR_DB_PASSWORD') ?: getenv('DB_PASSWORD');

        if ($dsn) {
            return new PDO($dsn, $user ?: null, $password ?: null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
        }

        return null;
    };

    $resolved = null;
    foreach ($candidates as $resolver) {
        try {
            $result = $resolver();
            if ($result instanceof PDO) {
                $resolved = $result;
                break;
            }

            if (isset($result['pdo']) && $result['pdo'] instanceof PDO) {
                $resolved = $result['pdo'];
                break;
            }
        } catch (Throwable $e) {
            /* Try next resolver. */
        }

        if (isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) {
            $resolved = $GLOBALS['pdo'];
            break;
        }
    }

    if (!$resolved instanceof PDO) {
        throw new RuntimeException('Nie można połączyć się z bazą danych. Uzupełnij konfigurację db.php lub zmienne środowiskowe.');
    }

    $resolved->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $resolved->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    try {
        $resolved->exec("SET time_zone = '+00:00'");
    } catch (Throwable $e) {
        /* Ignore if database does not support time zones. */
    }
    $pdo = $resolved;

    return $pdo;
}

function remoteaccessor_track_session_activity(): void
{
    static $tracked = false;

    if ($tracked) {
        return;
    }

    $tracked = true;

    $authPath = __DIR__ . '/lib/auth.php';
    if (!is_file($authPath)) {
        return;
    }

    require_once $authPath;

    try {
        auth_current_user();
    } catch (Throwable $exception) {
        /* Ignore tracking errors. */
    }
}

remoteaccessor_track_session_activity();
