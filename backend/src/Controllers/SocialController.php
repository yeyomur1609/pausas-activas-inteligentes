<?php
// ARCHIVO: backend/src/Controllers/SocialController.php
// Controlador del muro social comunitario (/api/social.php): lectura paginada, publicación y eliminación segura.
declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Middleware\CorsMiddleware;
use App\Middleware\CsrfMiddleware;
use App\Middleware\RateLimitMiddleware;
use App\Models\ActividadComunidadModel;
use App\Models\UsuarioModel;
use InvalidArgumentException;

final class SocialController
{
    public static function handle(): void
    {
        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $body   = self::readJsonBody();

        if ($method === 'GET') {
            self::handleGet();
        }

        if ($method === 'POST') {
            self::handlePost($body);
        }

        if ($method === 'DELETE') {
            self::handleDelete($body);
        }

        self::json(405, ['ok' => false, 'error' => 'Método HTTP no permitido en /api/social.php.']);
    }

    private static function handleGet(): never
    {
        $sessionUser = AuthMiddleware::requireAuth();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        RateLimitMiddleware::check('social_get', 60, 60, (string)$sessionUser['id']);

        $accion = strtolower(trim((string)($_GET['accion'] ?? 'feed')));
        $limit  = isset($_GET['limit']) && is_numeric($_GET['limit']) ? (int)$_GET['limit'] : 20;
        $offset = isset($_GET['offset']) && is_numeric($_GET['offset']) ? (int)$_GET['offset'] : 0;
        $limit  = max(1, min(50, $limit));
        $offset = max(0, $offset);

        // Degradación elegante si la tabla aún no se migra en Azure SQL
        if (!ActividadComunidadModel::tableExists()) {
            self::json(200, [
                'ok'                => true,
                'disponible'        => false,
                'eventos'           => [],
                'total'             => 0,
                'limit'             => $limit,
                'offset'            => $offset,
                'hay_mas'           => false,
                'usuario_id_actual' => $sessionUser['id'],
            ]);
        }

        if ($accion === 'mis_eventos') {
            $propios = ActividadComunidadModel::obtenerPorUsuario($sessionUser['id'], $limit);
            foreach ($propios as &$ev) {
                $ev['es_propio'] = true;
            }
            unset($ev);

            self::json(200, [
                'ok'                => true,
                'disponible'        => true,
                'eventos'           => $propios,
                'total'             => count($propios),
                'limit'             => $limit,
                'offset'            => 0,
                'hay_mas'           => false,
                'usuario_id_actual' => $sessionUser['id'],
            ]);
        }

        $eventos = ActividadComunidadModel::obtenerFeedPublico($limit, $offset);
        $total   = ActividadComunidadModel::contarFeedPublico();

        foreach ($eventos as &$ev) {
            $ev['es_propio'] = ((int)($ev['usuario_id'] ?? 0) === $sessionUser['id']);
        }
        unset($ev);

        self::json(200, [
            'ok'                => true,
            'disponible'        => true,
            'eventos'           => $eventos,
            'total'             => $total,
            'limit'             => $limit,
            'offset'            => $offset,
            'hay_mas'           => ($offset + count($eventos)) < $total,
            'usuario_id_actual' => $sessionUser['id'],
        ]);
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function handlePost(array $body): never
    {
        $sessionUser = AuthMiddleware::requireAuth();
        CsrfMiddleware::validateOrFail($body);

        // Validar existencia y estado activo de la cuenta directamente en base de datos
        $usuarioDb = UsuarioModel::findById($sessionUser['id']);
        if ($usuarioDb === null) {
            self::json(401, ['ok' => false, 'requiere_login' => true, 'error' => 'Tu sesión ya no es válida. Inicia sesión nuevamente.']);
        }
        if (!(bool)($usuarioDb['activo'] ?? true)) {
            self::json(403, ['ok' => false, 'error' => 'Tu cuenta no está activa para publicar en la comunidad.']);
        }

        $maxWritesPerMin = !empty($usuarioDb['email_verificado']) ? 20 : 5;
        RateLimitMiddleware::check('social_write', $maxWritesPerMin, 60, (string)$sessionUser['id']);

        if (!ActividadComunidadModel::tableExists()) {
            self::json(503, [
                'ok'    => false,
                'error' => 'El muro de la comunidad aún está inicializándose en la base de datos. Intenta más tarde.',
            ]);
        }

        $tipoEvento = strtolower(trim((string)($body['tipo_evento'] ?? '')));
        if (!in_array($tipoEvento, ActividadComunidadModel::TIPOS_VALIDOS, true)) {
            self::json(422, [
                'ok'    => false,
                'error' => 'Tipo de evento inválido. Usa rutina_completada, racha_activa, parque_favorito o logro_desbloqueado.',
            ]);
        }

        // Validar tipo estricto y sanitizar ANTES de validar longitudes
        if (!is_string($body['titulo'] ?? null) || !is_string($body['mensaje'] ?? null)) {
            self::json(422, [
                'ok'    => false,
                'error' => 'El título y el mensaje deben ser cadenas de texto válidas.',
            ]);
        }

        $tituloLimpio = ActividadComunidadModel::sanitizarTexto($body['titulo'], 0);
        $tituloLen    = mb_strlen($tituloLimpio, 'UTF-8');
        if ($tituloLen < 3 || $tituloLen > ActividadComunidadModel::MAX_TITULO_LEN) {
            self::json(422, [
                'ok'    => false,
                'error' => sprintf(
                    'El título debe tener entre 3 y %d caracteres.',
                    ActividadComunidadModel::MAX_TITULO_LEN
                ),
            ]);
        }

        $mensajeLimpio = ActividadComunidadModel::sanitizarTexto($body['mensaje'], 0);
        $mensajeLen    = mb_strlen($mensajeLimpio, 'UTF-8');
        if ($mensajeLen < 3 || $mensajeLen > ActividadComunidadModel::MAX_MENSAJE_LEN) {
            self::json(422, [
                'ok'    => false,
                'error' => sprintf(
                    'El mensaje debe tener entre 3 y %d caracteres.',
                    ActividadComunidadModel::MAX_MENSAJE_LEN
                ),
            ]);
        }

        $metadatos = null;
        if (isset($body['metadatos'])) {
            if (is_array($body['metadatos'])) {
                $metadatos = $body['metadatos'];
            } elseif (is_string($body['metadatos']) && trim($body['metadatos']) !== '') {
                $decoded = json_decode($body['metadatos'], true);
                if (is_array($decoded)) {
                    $metadatos = $decoded;
                }
            }
        }

        // Techo estricto de privacidad en servidor: respeta siempre `usuarios.compartir_actividad_publica`
        $permitePublico = (bool)($usuarioDb['compartir_actividad_publica'] ?? $usuarioDb['preferencias']['compartir_actividad_publica'] ?? true);
        $visibilidadSolicitada = strtolower(trim((string)($body['visibilidad'] ?? '')));
        $visibilidadFinal = ($visibilidadSolicitada === 'privado' || !$permitePublico) ? 'privado' : 'publico';

        try {
            $evento = ActividadComunidadModel::crearEvento(
                $sessionUser['id'],
                $tipoEvento,
                $tituloLimpio,
                $mensajeLimpio,
                $metadatos,
                $visibilidadFinal
            );
        } catch (InvalidArgumentException $e) {
            self::json(422, ['ok' => false, 'error' => $e->getMessage()]);
        }

        $evento['es_propio'] = true;

        $notaPrivacidad = (!$permitePublico && $visibilidadSolicitada !== 'privado')
            ? 'Publicación guardada en "Mis publicaciones" (privada) según tu ajuste de privacidad.'
            : ($visibilidadFinal === 'publico'
                ? 'Publicación compartida en el muro de la comunidad.'
                : 'Publicación guardada en tu historial privado.');

        self::json(201, [
            'ok'      => true,
            'mensaje' => $notaPrivacidad,
            'evento'  => $evento,
        ]);
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function handleDelete(array $body): never
    {
        $sessionUser = AuthMiddleware::requireAuth();
        CsrfMiddleware::validateOrFail($body);
        RateLimitMiddleware::check('social_delete', 20, 60, (string)$sessionUser['id']);

        if (!ActividadComunidadModel::tableExists()) {
            self::json(503, [
                'ok'    => false,
                'error' => 'El muro de la comunidad aún está inicializándose en la base de datos.',
            ]);
        }

        $idRaw = $_GET['id'] ?? $body['id'] ?? 0;
        $id = is_numeric($idRaw) ? (int)$idRaw : 0;
        if ($id <= 0) {
            self::json(400, ['ok' => false, 'error' => 'Identificador de publicación inválido.']);
        }

        // Permitir moderación únicamente si el rol admin está confirmado en BD y cuenta activa
        $esAdminVerificado = false;
        if (($sessionUser['rol'] ?? 'usuario') === 'admin') {
            $dbUser = UsuarioModel::findById($sessionUser['id']);
            $esAdminVerificado = ($dbUser !== null && (bool)($dbUser['activo'] ?? false) && ($dbUser['rol'] ?? '') === 'admin');
        }

        $eliminado = ActividadComunidadModel::eliminarEvento($id, $sessionUser['id'], $esAdminVerificado);
        if (!$eliminado) {
            self::json(404, [
                'ok'    => false,
                'error' => 'No se encontró la publicación o no tienes permisos para eliminarla.',
            ]);
        }

        self::json(200, [
            'ok'      => true,
            'id'      => $id,
            'mensaje' => 'Publicación eliminada del muro de la comunidad.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function readJsonBody(): array
    {
        $raw = file_get_contents('php://input');
        if (is_string($raw) && trim($raw) !== '') {
            $dec = json_decode($raw, true);
            if (is_array($dec)) {
                return $dec;
            }
        }
        return $_POST;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function json(int $status, array $payload): never
    {
        CorsMiddleware::sendJson($status, $payload);
    }
}
