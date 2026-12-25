<?php
// public/confirm.php
// Confirmation, depuis le lien reçu par e-mail, du remplacement d'une attestation.
// Le lien affiche un bouton : les antivirus qui ouvrent les liens des e-mails ne valident rien.

$config = require __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/db.php';
require_once __DIR__ . '/../lib/deposits.php';
require_once __DIR__ . '/../lib/page.php';

$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$token = $_POST['token'] ?? $_GET['token'] ?? '';
$token = is_string($token) ? $token : '';

try {
    $db = open_db($config);
    $confirmed = false;
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $db->exec('BEGIN IMMEDIATE'); // un double clic ne confirme qu'une fois
        $pending = find_pending($db, $token);
        if ($pending) {
            [$id, $oldFile] = save_deposit($db, $pending);
            $db->prepare('DELETE FROM pending_deposits WHERE id = ?')->execute([$pending['id']]);
            $confirmed = true;
        }
        $db->exec('COMMIT');
        if ($confirmed) delete_stored_file($config, $oldFile);
    } else {
        $pending = find_pending($db, $token);
    }
} catch (Throwable $e) {
    error_log('[confirm.php] ' . $e->getMessage());
    render_page('Erreur', '<p>Le service est momentanément indisponible. Réessayez dans quelques minutes.</p>', 500);
}

if (!$pending) {
    render_page('Lien expiré ou déjà utilisé',
        '<p>Si vous avez déjà confirmé, tout est en ordre. Sinon, déposez à nouveau votre attestation.</p>'
        . '<a class="btn" href="index.php">Retourner au formulaire</a>', 404);
}

if ($confirmed) {
    @file_put_contents($config['csv_path'], date('c') . ";{$id};remplacement\n", FILE_APPEND | LOCK_EX);
    render_page('Attestation remplacée',
        '<p>Votre nouvelle attestation est enregistrée, valable jusqu\'au <strong>' . date('d/m/Y', $pending['expiry_at']) . '</strong>. La précédente a été supprimée.</p>');
}

render_page('Remplacer votre attestation ?',
    '<p>Une nouvelle attestation a été déposée avec votre adresse e-mail :</p><dl>'
    . '<dt>Au nom de</dt><dd>' . $h($pending['prenom'] . ' ' . $pending['nom']) . '</dd>'
    . '<dt>Déposée le</dt><dd>' . date('d/m/Y à H:i', $pending['created_at']) . '</dd>'
    . '<dt>Valable jusqu\'au</dt><dd>' . date('d/m/Y', $pending['expiry_at']) . '</dd></dl>'
    . '<p>Ce dépôt ne vient pas de vous ? Fermez cette page : votre attestation actuelle reste en place.</p>'
    . '<form method="post"><input type="hidden" name="token" value="' . $h($token) . '">'
    . '<button class="btn" type="submit">Confirmer le remplacement</button></form>');
