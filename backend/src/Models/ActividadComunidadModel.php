<?php
// ARCHIVO: backend/src/Models/ActividadComunidadModel.php
// Modelo de acceso a datos para el muro social (dbo.actividad_comunidad) en Azure SQL (T-SQL) y MySQL local.
declare(strict_types=1);

namespace App\Models;

use App\Config\Database;
use InvalidArgumentException;
use PDO;

final class ActividadComunidadModel
{
    public const TIPOS_VALIDOS = [
        'rutina_completada',
        'racha_activa',
        'parque_favorito',
        'logro_desbloqueado',
    ];

    public const VISIBILIDADES_VALIDAS = [
        'publico',
        'privado',
    ];

    public const MAX_TITULO_LEN = 120;
    public const MAX_MENSAJE_LEN = 280;

    private static ?bool $tableExistsCache = null;

    /**
     * Verifica de forma segura (cacheado por petición) si la tabla `actividad_comunidad` ya existe.
     * Permite degradación elegante si el código se despliega antes de ejecutar la migración SQL.
     */
    public static function tableExists(?PDO $pdo = null): bool
    {
        if (self::$tableExistsCache !== null) {
            return self::$tableExistsCache;
        }

        try {
            $conn = $pdo ?? Database::getConnection();
            if (Database::isSqlSrv()) {
                $val = $conn->query("SELECT OBJECT_ID(N'dbo.actividad_comunidad', N'U')")->fetchColumn();
                self::$tableExistsCache = ($val !== false && $val !== null);
            } else {
                $stmt = $conn->query("SHOW TABLES LIKE 'actividad_comunidad'");
                self::$tableExistsCache = ($stmt !== false && $stmt->fetch(PDO::FETCH_NUM) !== false);
            }
        } catch (\Throwable $e) {
            self::$tableExistsCache = false;
        }

        return self::$tableExistsCache;
    }

    /**
     * Expresión SQL segura para extraer únicamente el emoji `avatar` sin transferir fotos base64 de 250 KB.
     */
    private static function avatarSelectExpr(bool $isSqlSrv): string
    {
        return $isSqlSrv
            ? "CASE WHEN ISJSON(u.preferencias_json) = 1 THEN JSON_VALUE(u.preferencias_json, '$.avatar') ELSE NULL END AS usuario_avatar"
            : "CASE WHEN JSON_VALID(u.preferencias_json) THEN JSON_UNQUOTE(JSON_EXTRACT(u.preferencias_json, '$.avatar')) ELSE NULL END AS usuario_avatar";
    }

    /**
     * Crea un evento social en `actividad_comunidad` con validación y consulta parametrizada.
     *
     * @param array<string, mixed>|null $metadatos
     * @return array<string, mixed>
     */
    public static function crearEvento(
        int $usuarioId,
        string $tipoEvento,
        string $titulo,
        string $mensaje,
        ?array $metadatos = null,
        string $visibilidad = 'publico'
    ): array {
        $tipoLimpio = strtolower(trim($tipoEvento));
        if (!in_array($tipoLimpio, self::TIPOS_VALIDOS, true)) {
            throw new InvalidArgumentException('Tipo de evento social no válido.');
        }

        $tituloLimpio = self::sanitizarTexto($titulo, self::MAX_TITULO_LEN);
        if ($tituloLimpio === '') {
            throw new InvalidArgumentException('El título de la publicación es obligatorio.');
        }

        $mensajeLimpio = self::sanitizarTexto($mensaje, self::MAX_MENSAJE_LEN);
        if ($mensajeLimpio === '') {
            throw new InvalidArgumentException('El mensaje de la publicación es obligatorio.');
        }

        $visibilidadLimpia = strtolower(trim($visibilidad));
        if (!in_array($visibilidadLimpia, self::VISIBILIDADES_VALIDAS, true)) {
            $visibilidadLimpia = 'publico';
        }

        $metadatosJson = self::serializarMetadatos($metadatos);

        $pdo = Database::getConnection();
        $isSqlSrv = Database::isSqlSrv();

        if ($isSqlSrv) {
            $stmt = $pdo->prepare(
                'INSERT INTO actividad_comunidad (
                    usuario_id, tipo_evento, titulo, mensaje, metadatos, visibilidad, creado_en
                 )
                 OUTPUT INSERTED.id
                 VALUES (
                    :uid, :tipo, :titulo, :mensaje, :metadatos, :visibilidad, SYSUTCDATETIME()
                 )'
            );
        } else {
            $stmt = $pdo->prepare(
                'INSERT INTO actividad_comunidad (
                    usuario_id, tipo_evento, titulo, mensaje, metadatos, visibilidad, creado_en
                 ) VALUES (
                    :uid, :tipo, :titulo, :mensaje, :metadatos, :visibilidad, UTC_TIMESTAMP()
                 )'
            );
        }

        $stmt->bindValue(':uid', $usuarioId, PDO::PARAM_INT);
        $stmt->bindValue(':tipo', $tipoLimpio, PDO::PARAM_STR);
        $stmt->bindValue(':titulo', $tituloLimpio, PDO::PARAM_STR);
        $stmt->bindValue(':mensaje', $mensajeLimpio, PDO::PARAM_STR);
        $stmt->bindValue(
            ':metadatos',
            $metadatosJson,
            $metadatosJson === null ? PDO::PARAM_NULL : PDO::PARAM_STR
        );
        $stmt->bindValue(':visibilidad', $visibilidadLimpia, PDO::PARAM_STR);
        $stmt->execute();

        if ($isSqlSrv) {
            $inserted = $stmt->fetchColumn();
            $nuevoId = ($inserted !== false && is_numeric($inserted)) ? (int)$inserted : Database::lastInsertId($pdo);
        } else {
            $nuevoId = Database::lastInsertId($pdo);
        }

        return self::obtenerPorId($nuevoId) ?? [
            'id'                => $nuevoId,
            'usuario_id'        => $usuarioId,
            'usuario_nombre'    => 'Miembro de la Comunidad',
            'usuario_ocupacion' => 'estudiante',
            'usuario_avatar'    => '🧘',
            'tipo_evento'       => $tipoLimpio,
            'titulo'            => $tituloLimpio,
            'mensaje'           => $mensajeLimpio,
            'metadatos'         => $metadatos,
            'visibilidad'       => $visibilidadLimpia,
            'creado_en'         => gmdate('Y-m-d\TH:i:s\Z'),
            'fecha_legible'     => date('d/m/Y H:i'),
        ];
    }

    /**
     * Obtiene el muro público paginado (solo usuarios activos, ordenado del más reciente al más antiguo).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function obtenerFeedPublico(int $limit = 20, int $offset = 0): array
    {
        $pdo = Database::getConnection();
        $isSqlSrv = Database::isSqlSrv();
        $lim = max(1, min(50, $limit));
        $off = max(0, $offset);
        $avatarExpr = self::avatarSelectExpr($isSqlSrv);

        $sql = $isSqlSrv
            ? "SELECT a.id,
                      a.usuario_id,
                      a.tipo_evento,
                      a.titulo,
                      a.mensaje,
                      a.metadatos,
                      a.visibilidad,
                      a.creado_en,
                      COALESCE(u.nombre, N'Miembro de la Comunidad') AS usuario_nombre,
                      COALESCE(u.ocupacion, N'estudiante') AS usuario_ocupacion,
                      {$avatarExpr}
               FROM actividad_comunidad a
               INNER JOIN usuarios u ON u.id = a.usuario_id AND u.activo = 1
               WHERE a.visibilidad = :visibilidad
               ORDER BY a.creado_en DESC, a.id DESC
               OFFSET CAST(:offset AS INT) ROWS FETCH NEXT CAST(:limit AS INT) ROWS ONLY"
            : "SELECT a.id,
                      a.usuario_id,
                      a.tipo_evento,
                      a.titulo,
                      a.mensaje,
                      a.metadatos,
                      a.visibilidad,
                      a.creado_en,
                      COALESCE(u.nombre, 'Miembro de la Comunidad') AS usuario_nombre,
                      COALESCE(u.ocupacion, 'estudiante') AS usuario_ocupacion,
                      {$avatarExpr}
               FROM actividad_comunidad a
               INNER JOIN usuarios u ON u.id = a.usuario_id AND u.activo = 1
               WHERE a.visibilidad = :visibilidad
               ORDER BY a.creado_en DESC, a.id DESC
               LIMIT :limit OFFSET :offset";

        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(':visibilidad', 'publico', PDO::PARAM_STR);
        $stmt->bindValue(':offset', $off, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $lim, PDO::PARAM_INT);
        $stmt->execute();

        return array_map([self::class, 'hydrateRow'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Devuelve el total de eventos públicos de usuarios activos para paginación exacta.
     */
    public static function contarFeedPublico(): int
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) AS total
             FROM actividad_comunidad a
             INNER JOIN usuarios u ON u.id = a.usuario_id AND u.activo = 1
             WHERE a.visibilidad = :visibilidad'
        );
        $stmt->execute([':visibilidad' => 'publico']);
        return (int)($stmt->fetchColumn() ?: 0);
    }

    /**
     * Obtiene las publicaciones (públicas y privadas) pertenecientes a un usuario.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function obtenerPorUsuario(int $usuarioId, int $limit = 20): array
    {
        $pdo = Database::getConnection();
        $isSqlSrv = Database::isSqlSrv();
        $lim = max(1, min(50, $limit));
        $avatarExpr = self::avatarSelectExpr($isSqlSrv);

        $sql = $isSqlSrv
            ? "SELECT a.id,
                      a.usuario_id,
                      a.tipo_evento,
                      a.titulo,
                      a.mensaje,
                      a.metadatos,
                      a.visibilidad,
                      a.creado_en,
                      COALESCE(u.nombre, N'Miembro de la Comunidad') AS usuario_nombre,
                      COALESCE(u.ocupacion, N'estudiante') AS usuario_ocupacion,
                      {$avatarExpr}
               FROM actividad_comunidad a
               INNER JOIN usuarios u ON u.id = a.usuario_id
               WHERE a.usuario_id = :uid
               ORDER BY a.creado_en DESC, a.id DESC
               OFFSET 0 ROWS FETCH NEXT CAST(:limit AS INT) ROWS ONLY"
            : "SELECT a.id,
                      a.usuario_id,
                      a.tipo_evento,
                      a.titulo,
                      a.mensaje,
                      a.metadatos,
                      a.visibilidad,
                      a.creado_en,
                      COALESCE(u.nombre, 'Miembro de la Comunidad') AS usuario_nombre,
                      COALESCE(u.ocupacion, 'estudiante') AS usuario_ocupacion,
                      {$avatarExpr}
               FROM actividad_comunidad a
               INNER JOIN usuarios u ON u.id = a.usuario_id
               WHERE a.usuario_id = :uid
               ORDER BY a.creado_en DESC, a.id DESC
               LIMIT :limit";

        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(':uid', $usuarioId, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $lim, PDO::PARAM_INT);
        $stmt->execute();

        return array_map([self::class, 'hydrateRow'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Elimina una publicación verificando autoría estricta (anti-IDOR) o moderación de administrador.
     */
    public static function eliminarEvento(int $id, int $usuarioId, bool $esAdmin = false): bool
    {
        $pdo = Database::getConnection();
        if ($esAdmin) {
            $stmt = $pdo->prepare('DELETE FROM actividad_comunidad WHERE id = :id');
            $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        } else {
            $stmt = $pdo->prepare(
                'DELETE FROM actividad_comunidad
                 WHERE id = :id AND usuario_id = :uid'
            );
            $stmt->bindValue(':id', $id, PDO::PARAM_INT);
            $stmt->bindValue(':uid', $usuarioId, PDO::PARAM_INT);
        }
        $stmt->execute();

        return $stmt->rowCount() > 0;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function obtenerPorId(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $pdo = Database::getConnection();
        $isSqlSrv = Database::isSqlSrv();
        $top = $isSqlSrv ? 'TOP (1) ' : '';
        $limit = $isSqlSrv ? '' : ' LIMIT 1';
        $nombreFallback = $isSqlSrv ? "N'Miembro de la Comunidad'" : "'Miembro de la Comunidad'";
        $ocupFallback = $isSqlSrv ? "N'estudiante'" : "'estudiante'";
        $avatarExpr = self::avatarSelectExpr($isSqlSrv);

        $stmt = $pdo->prepare(
            "SELECT {$top}a.id,
                    a.usuario_id,
                    a.tipo_evento,
                    a.titulo,
                    a.mensaje,
                    a.metadatos,
                    a.visibilidad,
                    a.creado_en,
                    COALESCE(u.nombre, {$nombreFallback}) AS usuario_nombre,
                    COALESCE(u.ocupacion, {$ocupFallback}) AS usuario_ocupacion,
                    {$avatarExpr}
             FROM actividad_comunidad a
             INNER JOIN usuarios u ON u.id = a.usuario_id
             WHERE a.id = :id{$limit}"
        );
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? self::hydrateRow($row) : null;
    }

    public static function sanitizarTexto(string $texto, int $maxLen): string
    {
        $limpio = strip_tags($texto);
        $limpio = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', '', $limpio) ?? $limpio;
        $limpio = preg_replace('/\s+/u', ' ', trim($limpio)) ?? trim($limpio);
        if ($maxLen > 0 && mb_strlen($limpio, 'UTF-8') > $maxLen) {
            $limpio = mb_substr($limpio, 0, $maxLen, 'UTF-8');
        }
        return $limpio;
    }

    /**
     * @param array<string, mixed>|null $metadatos
     */
    private static function serializarMetadatos(?array $metadatos): ?string
    {
        if ($metadatos === null || $metadatos === []) {
            return null;
        }

        $limpio = [];
        $count = 0;
        foreach ($metadatos as $clave => $valor) {
            if ($count >= 12) {
                break;
            }
            $claveLimpia = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$clave) ?? '';
            if ($claveLimpia === '' || strlen($claveLimpia) > 40) {
                continue;
            }
            if (is_bool($valor) || is_int($valor) || is_float($valor) || $valor === null) {
                $limpio[$claveLimpia] = $valor;
                $count++;
            } elseif (is_string($valor)) {
                $limpio[$claveLimpia] = self::sanitizarTexto($valor, 160);
                $count++;
            }
        }

        if ($limpio === []) {
            return null;
        }

        $json = json_encode($limpio, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json) || strlen($json) > 4096) {
            return null;
        }
        return $json;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function hydrateRow(array $row): array
    {
        $metaDecoded = null;
        if (isset($row['metadatos']) && is_string($row['metadatos']) && trim($row['metadatos']) !== '') {
            $parsed = json_decode($row['metadatos'], true);
            if (is_array($parsed)) {
                $metaDecoded = $parsed;
            }
        }

        $avatar = '🧘';
        if (isset($row['usuario_avatar']) && is_string($row['usuario_avatar'])) {
            $cand = trim($row['usuario_avatar']);
            if ($cand !== '' && $cand !== 'null' && mb_strlen($cand, 'UTF-8') <= 8) {
                $avatar = $cand;
            }
        }

        $rawFecha = trim((string)($row['creado_en'] ?? ''));
        $isoUtc = $rawFecha;
        $fechaLegible = $rawFecha;
        if ($rawFecha !== '') {
            // Normalizar posibles 7 dígitos fraccionarios de DATETIME2(7) para compatibilidad total con PHP 8.3
            $fechaNormalizada = preg_replace('/(\.\d{6})\d+/', '$1', $rawFecha) ?? $rawFecha;
            try {
                $dtUtc = new \DateTimeImmutable($fechaNormalizada, new \DateTimeZone('UTC'));
                $isoUtc = $dtUtc->format('Y-m-d\TH:i:s\Z');
                $tzLocal = new \DateTimeZone(date_default_timezone_get() ?: 'America/Monterrey');
                $fechaLegible = $dtUtc->setTimezone($tzLocal)->format('d/m/Y H:i');
            } catch (\Throwable $e) {
                $isoUtc = $rawFecha;
                $fechaLegible = $rawFecha;
            }
        }

        return [
            'id'                => (int)$row['id'],
            'usuario_id'        => (int)$row['usuario_id'],
            'usuario_nombre'    => (string)($row['usuario_nombre'] ?? 'Miembro de la Comunidad'),
            'usuario_ocupacion' => (string)($row['usuario_ocupacion'] ?? 'estudiante'),
            'usuario_avatar'    => $avatar,
            'tipo_evento'       => (string)($row['tipo_evento'] ?? 'rutina_completada'),
            'titulo'            => (string)($row['titulo'] ?? ''),
            'mensaje'           => (string)($row['mensaje'] ?? ''),
            'metadatos'         => $metaDecoded,
            'visibilidad'       => (string)($row['visibilidad'] ?? 'publico'),
            'creado_en'         => $isoUtc,
            'fecha_legible'     => $fechaLegible,
        ];
    }
}
