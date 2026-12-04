<?php

/**
 * LNKX — passerelle apex lnkx.fr → moteur de redirection Symfony (api.lnkx.fr).
 *
 * Appelé uniquement par la réécriture de .htaccess pour les chemins ^/[a-z0-9]{6}$.
 * Exécute le front controller Symfony en forçant Host = lnkx.fr, pour que le slug
 * soit résolu sur le domaine plateforme lnkx.fr (et pas sur api.lnkx.fr ni www).
 */

declare(strict_types=1);

const LNKX_APEX_HOST = 'lnkx.fr';
const LNKX_ALLOWED_HOSTS = ['lnkx.fr', 'www.lnkx.fr'];

function lnkx_not_found(): never
{
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo "Lien introuvable.\n";
    exit;
}

// 1. Le domaine demandé doit être lnkx.fr (ou www, normalisé).
$host = strtolower((string) preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
if (!in_array($host, LNKX_ALLOWED_HOSTS, true)) {
    lnkx_not_found();
}

// 2. Le chemin doit être exactement /<6 caractères [a-z0-9]>.
$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
if (1 !== preg_match('#^/([a-z0-9]{6})$#', $path)) {
    lnkx_not_found();
}

// 3. Méthodes utiles à la redirection (GET/HEAD ; POST pour les liens protégés par mot de passe).
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if (!in_array($method, ['GET', 'HEAD', 'POST'], true)) {
    http_response_code(405);
    header('Allow: GET, HEAD, POST');
    exit;
}

// 4. Localisation du front controller Symfony.
$frontController = getenv('LNKX_API_FRONT_CONTROLLER') ?: ($_SERVER['LNKX_API_FRONT_CONTROLLER'] ?? $_SERVER['REDIRECT_LNKX_API_FRONT_CONTROLLER'] ?? '');
if ('' === $frontController) {
    $frontController = dirname(__DIR__).'/api.lnkx.fr/public/index.php';
}
$frontController = realpath($frontController) ?: '';
if ('' === $frontController || !is_file($frontController)) {
    error_log('[lnkx r.php] front controller introuvable, définir LNKX_API_FRONT_CONTROLLER');
    http_response_code(503);
    header('Retry-After: 60');
    echo "Service momentanément indisponible.\n";
    exit;
}

// 5. Environnement vu par Symfony : Host forcé à lnkx.fr, script = index.php de l'API.
$_SERVER['HTTP_HOST'] = LNKX_APEX_HOST;
$_SERVER['SERVER_NAME'] = LNKX_APEX_HOST;
unset($_SERVER['HTTP_X_FORWARDED_HOST']);
$_SERVER['SCRIPT_FILENAME'] = $frontController;
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';
$_SERVER['DOCUMENT_ROOT'] = dirname($frontController);
$_SERVER['REQUEST_URI'] = $path.(isset($_SERVER['QUERY_STRING']) && '' !== $_SERVER['QUERY_STRING'] ? '?'.$_SERVER['QUERY_STRING'] : '');
$_SERVER['LNKX_VIA_APEX'] = '1';

chdir(dirname($frontController));

// symfony/runtime exécute $_SERVER['SCRIPT_FILENAME'] : on inclut le front controller tel quel.
require $frontController;
