<?php
// ARCHIVO: backend/public/api/social.php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config/database.php';

use App\Controllers\SocialController;
use App\Middleware\CorsMiddleware;

CorsMiddleware::handle();
SocialController::handle();
