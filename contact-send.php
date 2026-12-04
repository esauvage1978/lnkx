<?php
declare(strict_types=1);

/**
 * LNKX - handler du formulaire de contact (/contact/).
 *
 * - GET ?init=1 : renvoie {"t":<heure serveur>,"s":<signature>} (jeton horodaté, signé HMAC).
 * - POST        : valide, applique les anti-spam, envoie avec mail() vers contact@lnkx.fr,
 *                 puis redirige vers /contact/?ok=1 ou /contact/?err=<code>.
 *
 * Aucun secret dans ce fichier : la clé HMAC est générée au premier appel et stockée
 * hors webroot, dans ../lnkx-contact-data/ (créé si absent, avec .htaccess « deny »).
 */

const CONTACT_TO       = 'contact@lnkx.fr';
const CONTACT_FROM     = 'contact@lnkx.fr';
const CONTACT_MIN_AGE  = 3;        // secondes minimum entre le chargement de la page et l'envoi
const CONTACT_MAX_AGE  = 86400;    // jeton valable 24 h
const CONTACT_RATE_MAX = 3;        // envois par IP et par heure
const CONTACT_RATE_WIN = 3600;

$SUJETS = [
    'offre'    => 'Activation d’une offre',
    'api'      => 'Accès API',
    'question' => 'Autre question',
];

function data_dir(): string
{
    $dir = getenv('LNKX_CONTACT_DATA') ?: dirname(__DIR__) . '/lnkx-contact-data';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    $ht = $dir . '/.htaccess';
    if (is_dir($dir) && !is_file($ht)) {
        @file_put_contents($ht, "# Données privées : accès web interdit\nRequire all denied\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n");
    }
    return $dir;
}

function hmac_key(string $dir): string
{
    $f = $dir . '/hmac.key';
    if (!is_file($f)) {
        @file_put_contents($f, bin2hex(random_bytes(32)), LOCK_EX);
        @chmod($f, 0600);
    }
    $k = (string) @file_get_contents($f);
    return $k !== '' ? $k : 'fallback-' . __FILE__;
}

function sign(int $t, string $key): string
{
    return hash_hmac('sha256', 'lnkx-contact|' . $t, $key);
}

function finish(string $query): void
{
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex, nofollow');
    header('Location: /contact/?' . $query . ($query === 'ok=1' ? '' : '#formulaire'), true, 303);
    exit;
}

function clean_line(string $s, int $max): string
{
    $s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s) ?? '';
    $s = trim(preg_replace('/\s+/u', ' ', $s) ?? '');
    return mb_substr($s, 0, $max, 'UTF-8');
}

function mime_header(string $s): string
{
    return '=?UTF-8?B?' . base64_encode($s) . '?=';
}

function log_line(string $dir, string $msg): void
{
    @file_put_contents($dir . '/contact.log', date('c') . ' ' . $msg . "\n", FILE_APPEND | LOCK_EX);
}

header('X-Robots-Tag: noindex, nofollow');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$dir = data_dir();
$key = hmac_key($dir);

// --- Jeton horodaté (appelé par le JS de la page au chargement) ---
if ($method === 'GET' && isset($_GET['init'])) {
    $t = time();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['t' => $t, 's' => sign($t, $key)]);
    exit;
}

if ($method !== 'POST') {
    header('Location: /contact/', true, 303);
    exit;
}

// --- Honeypot : champ caché « societe_site » ; un robot le remplit. Réponse neutre, aucun envoi. ---
if (trim((string) ($_POST['societe_site'] ?? '')) !== '') {
    log_line($dir, 'honeypot ip=' . substr(hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . $key), 0, 12));
    finish('ok=1');
}

// --- Jeton horodaté : présent, signé, ni trop récent (< 3 s) ni trop ancien ---
$t = (string) ($_POST['t'] ?? '');
$s = (string) ($_POST['s'] ?? '');
if (!ctype_digit($t) || $s === '' || !hash_equals(sign((int) $t, $key), $s)) {
    finish('err=jeton');
}
$age = time() - (int) $t;
if ($age < CONTACT_MIN_AGE) {
    log_line($dir, 'trop-rapide age=' . $age);
    finish('err=rapide');
}
if ($age > CONTACT_MAX_AGE) {
    finish('err=expire');
}

// --- Validation serveur ---
$nom     = clean_line((string) ($_POST['nom'] ?? ''), 100);
$email   = trim((string) ($_POST['email'] ?? ''));
$sujetK  = (string) ($_POST['sujet'] ?? '');
$message = str_replace(["\r\n", "\r"], "\n", (string) ($_POST['message'] ?? ''));
$message = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $message) ?? '');

if ($nom === '' || mb_strlen($nom, 'UTF-8') < 2) {
    finish('err=nom');
}
if (strlen($email) > 190 || preg_match('/[\r\n\x00,;<>"\s]/', $email) === 1 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
    finish('err=email');
}
if (!isset($SUJETS[$sujetK])) {
    finish('err=sujet');
}
$len = mb_strlen($message, 'UTF-8');
if ($len < 10) {
    finish('err=court');
}
if ($len > 5000) {
    finish('err=long');
}

// --- Limite : 3 envois par IP et par heure (stockage hors webroot) ---
$ip   = (string) ($_SERVER['REMOTE_ADDR'] ?? 'inconnue');
$hash = hash_hmac('sha256', $ip, $key);
$rf   = $dir . '/rate.json';
$fh   = @fopen($rf, 'c+');
if ($fh !== false && flock($fh, LOCK_EX)) {
    $raw  = stream_get_contents($fh);
    $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
    $data = is_array($data) ? $data : [];
    $now  = time();
    foreach ($data as $h => $times) {
        $data[$h] = array_values(array_filter((array) $times, static fn($x) => is_int($x) && $x > $now - CONTACT_RATE_WIN));
        if ($data[$h] === []) {
            unset($data[$h]);
        }
    }
    $mine = $data[$hash] ?? [];
    if (count($mine) >= CONTACT_RATE_MAX) {
        flock($fh, LOCK_UN);
        fclose($fh);
        log_line($dir, 'limite ip=' . substr($hash, 0, 12));
        finish('err=limite');
    }
    $mine[] = $now;
    $data[$hash] = $mine;
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($data));
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
} else {
    // Impossible de tenir le compteur : on refuse plutôt que d'ouvrir la porte au spam.
    log_line($dir, 'rate-file-indisponible');
    finish('err=envoi');
}

// --- Construction du mail (aucune donnée visiteur dans les en-têtes hors valeurs nettoyées) ---
$sujet   = 'Contact lnkx.fr : ' . $SUJETS[$sujetK];
$ua      = clean_line((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 200);
$corps   = "Message reçu via le formulaire de contact de lnkx.fr\n"
         . "-----------------------------------------------\n"
         . "Nom     : $nom\n"
         . "E-mail  : $email\n"
         . 'Sujet   : ' . $SUJETS[$sujetK] . "\n"
         . "-----------------------------------------------\n\n"
         . $message . "\n\n"
         . "-----------------------------------------------\n"
         . 'IP : ' . $ip . ' | ' . date('d/m/Y H:i:s') . " | $ua\n";

$headers = [
    'From: ' . CONTACT_FROM,
    'Reply-To: ' . $email,
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'Content-Transfer-Encoding: base64',
    'X-LNKX-Form: contact',
];
$body = rtrim(chunk_split(base64_encode($corps), 76, "\r\n"));

$ok = @mail(CONTACT_TO, mime_header($sujet), $body, implode("\r\n", $headers), '-f' . CONTACT_FROM);
if (!$ok) {
    log_line($dir, 'mail() a echoue');
    finish('err=envoi');
}
log_line($dir, 'envoye ip=' . substr($hash, 0, 12));
finish('ok=1');
