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

        if ($accion === 'mis_eventos') {
            $propios = ActividadComunidadModel::obtenerPorUsuario($sessionUser['id'], $limit);
            foreach ($propios as &$ev) {
                $ev['es_propio'] = true;
            }
            unset($ev);

            self::json(200, [
                'ok'                => true,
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
        RateLimitMiddleware::check('social_write', 20, 60, (string)$sessionUser['id']);

        $tipoEvento = strtolower(trim((string)($body['tipo_evento'] ?? '')));
        if (!in_array($tipoEvento, ActividadComunidadModel::TIPOS_VALIDOS, true)) {
            self::json(422, [
                'ok'    => false,
                'error' => 'Tipo de evento inválido. Usa rutina_completada, racha_activa, parque_favorito o logro_desbloqueado.',
            ]);
        }

        $tituloSinTags = strip_tags((string)($body['titulo'] ?? ''));
        $tituloLimpio  = preg_replace('/\s+/u', ' ', trim($tituloSinTags)) ?? trim($tituloSinTags);
        $tituloLen     = mb_strlen($tituloLimpio, 'UTF-8');
        if ($tituloLen < 3 || $tituloLen > ActividadComunidadModel::MAX_TITULO_LEN) {
            self::json(422, [
                'ok'    => false,
                'error' => sprintf(
                    'El título debe tener entre 3 y %d caracteres.',
                    ActividadComunidadModel::MAX_TITULO_LEN
                ),
            ]);
        }

        $mensajeSinTags = strip_tags((string)($body['mensaje'] ?? ''));
        $mensajeLimpio  = preg_replace('/\s+/u', ' ', trim($mensajeSinTags)) ?? trim($mensajeSinTags);
        $mensajeLen     = mb_strlen($mensajeLimpio, 'UTF-8');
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

        // Respetar preferencia de privacidad del usuario (usuarios.compartir_actividad_publica)
        $permitePublico = UsuarioModel::comparteActividadPublica($sessionUser['id']);
        $visibilidadSolicitada = strtolower(trim((string)($body['visibilidad'] ?? '')));

        if ($visibilidadSolicitada === 'privado') {
            $visibilidadFinal = 'privado';
        } elseif ($visibilidadSolicitada === 'publico') {
            $consentimientoExplicito = !empty($body['consentimiento_explicito']);
            $visibilidadFinal = ($permitePublico || $consentimientoExplicito) ? 'publico' : 'privado';
        } else {
            $visibilidadFinal = $permitePublico ? 'publico' : 'privado';
        }

        $evento = ActividadComunidadModel::crearEvento(
            $sessionUser['id'],
            $tipoEvento,
            $tituloLimpio,
            $mensajeLimpio,
            $metadatos,
            $visibilidadFinal
        );
        $evento['es_propio'] = true;

        $notaPrivacidad = ($visibilidadSolicitada === 'publico' && $visibilidadFinal === 'privado')
            ? 'Actividad guardada como privada según tu configuración de privacidad en Ajustes.'
            : ($visibilidadFinal === 'publico'
                ? 'Publicación compartida en el muro de la comunidad.'
                : 'Actividad registrada en tu historial privado.');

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

        $idRaw = $_GET['id'] ?? $body['id'] ?? 0;
        $id = is_numeric($idRaw) ? (int)$idRaw : 0;
        if ($id <= 0) {
            self::json(400, ['ok' => false, 'error' => 'Identificador de publicación inválido.']);
        }

        $eliminado = ActividadComunidadModel::eliminarEvento($id, $sessionUser['id']);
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
