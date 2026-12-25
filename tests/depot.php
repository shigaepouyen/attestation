<?php
// Tests des dépôts : php tests/depot.php
// L'application est copiée dans un dossier temporaire ; db/ et storage/ ne sont jamais touchés.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/attestation-test-' . bin2hex(random_bytes(4));
mkdir("$tmp/db", 0755, true);
mkdir("$tmp/storage/logs", 0755, true);
foreach (['public', 'lib', 'cron'] as $dir) {
    exec('cp -R ' . escapeshellarg("$root/$dir") . ' ' . escapeshellarg("$tmp/$dir"));
}
$config = require "$root/config_exemple.php";
foreach (['storage_dir' => 'storage/uploads', 'log_dir' => 'storage/logs', 'db_file' => 'db/attestations.sqlite', 'csv_path' => 'storage/logs/receptions.csv'] as $k => $p) {
    $config[$k] = "$tmp/$p";
}
$config['smtp']['enabled'] = false;
file_put_contents("$tmp/config.php", '<?php return ' . var_export($config, true) . ';');
require "$root/lib/db.php";
require "$root/lib/deposits.php";

// Base au format d'avant, avec un nom déjà converti en HTML
$db = new PDO("sqlite:$tmp/db/attestations.sqlite");
$db->exec('CREATE TABLE attestations (id INTEGER PRIMARY KEY AUTOINCREMENT, nom TEXT NOT NULL, prenom TEXT NOT NULL,
    parent_email TEXT NOT NULL UNIQUE, filename TEXT NOT NULL, token TEXT NOT NULL UNIQUE, uploaded_at INTEGER NOT NULL,
    expiry_at INTEGER NOT NULL, reminder_sent INTEGER DEFAULT 0, deleted_at INTEGER DEFAULT NULL)');
$db->exec("INSERT INTO attestations (nom, prenom, parent_email, filename, token, uploaded_at, expiry_at)
    VALUES ('D&#039;Ancien', 'Test', 'ancien@example.org', 'absent.pdf', 'jetonancien', " . time() . ', ' . (time() + 86400 * 30) . ')');
$db = null;

// mail() écrit dans un fichier au lieu d'envoyer ; s'il existe, « panne » simule un envoi impossible
file_put_contents("$tmp/sendmail.sh", "#!/bin/sh\n[ -e '$tmp/panne' ] && exit 1\ncat >> '$tmp/mails.txt'\n");
chmod("$tmp/sendmail.sh", 0755);
$port = random_int(20000, 40000);
$server = proc_open([PHP_BINARY, '-d', "sendmail_path=$tmp/sendmail.sh", '-S', "127.0.0.1:$port", '-t', "$tmp/public"],
    [['file', '/dev/null', 'r'], ['file', "$tmp/server.log", 'w'], ['file', "$tmp/server.log", 'a']], $pipes);
register_shutdown_function(function () use ($server, $tmp) {
    proc_terminate($server);
    exec('rm -rf ' . escapeshellarg($tmp));
});
usleep(700000);

$failures = 0;
function check($label, $ok) {
    global $failures;
    echo ($ok ? '  ok    ' : '  ECHEC ') . $label . "\n";
    if (!$ok) $failures++;
}
function http($path, $post = null) {
    global $port, $tmp;
    $ch = curl_init("http://127.0.0.1:$port/$path");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => "$tmp/cookies", CURLOPT_COOKIEFILE => "$tmp/cookies"]);
    if ($post !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
    $html = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    unset($ch); // écrit les cookies
    return [$code, $html];
}
function deposit($nom, $email, $expiry, $content) {
    global $tmp;
    preg_match('/name="csrf" value="([^"]+)"/', http('index.php')[1], $m);
    file_put_contents("$tmp/doc.pdf", "%PDF-1.4\n%$content\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
    return http('upload.php', ['csrf' => $m[1], 'website' => '', 'nom' => $nom, 'prenom' => 'Alice', 'email' => $email,
        'expiry_at' => $expiry, 'pdf' => new CURLFile("$tmp/doc.pdf", 'application/pdf', 'doc.pdf')]);
}
function row($email) {
    global $config;
    $stmt = open_db($config)->prepare('SELECT * FROM attestations WHERE parent_email = ?');
    $stmt->execute([$email]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}
function files() { global $tmp; return glob("$tmp/storage/uploads/*.pdf") ?: []; }
function content($email) { global $config; return (string)@file_get_contents($config['storage_dir'] . '/' . row($email)['filename']); }
function mails() { global $tmp; return (string)@file_get_contents("$tmp/mails.txt"); }
function lastLink() { return preg_match_all('/confirm\.php\?token=[0-9a-f]+/', mails(), $m) ? end($m[0]) : ''; }

$ok = date('Y-m-d', strtotime('+5 months'));
$email = 'fictif@example.org';

echo "Premier dépôt\n";
[$code] = deposit("D'Exemple", $email, $ok, 'original');
check('enregistré tout de suite', $code === 200 && str_contains(content($email), 'original'));
check('le nom garde son apostrophe', row($email)['nom'] === "D'Exemple" && str_contains(mails(), "Alice D'Exemple"));
check('les anciens noms sont réparés', row('ancien@example.org')['nom'] === "D'Ancien");
file_put_contents("$tmp/storage/master_token.txt", json_encode(['token' => 'essai', 'expiry' => time() + 60]));
$html = http('rapport.php?token=essai')[1];
check('le rapport affiche les deux noms correctement', str_contains($html, '<td>D&#039;Exemple</td>') && !str_contains($html, '&amp;#039;'));

echo "Dates de validité\n";
[$code, $html] = deposit('Test', 'date@example.org', '2099-01-01', 'x');
check('2099 est refusé', $code === 400 && str_contains($html, 'trop lointaine') && !row('date@example.org'));
[$code] = deposit('Test', 'date@example.org', date('Y-m-d', strtotime('-1 day')), 'x');
check('une date passée est refusée', $code === 400 && !row('date@example.org'));
[$code] = deposit('Test', 'date@example.org', date('Y-m-d', strtotime('+6 months')), 'x');
check('la date proposée par défaut passe', $code === 200 && row('date@example.org'));

echo "Remplacement\n";
$before = row($email);
[$code, $html] = deposit('Intrus', $email, $ok, 'remplacement');
check("rien ne change avant confirmation", $code === 200 && str_contains($html, 'dernière étape') && row($email) == $before && str_contains(content($email), 'original'));
deposit('Intrus', strtoupper($email), $ok, 'majuscules');
check("l'adresse en majuscules ne contourne pas la règle", row($email) == $before && !row(strtoupper($email)));
$link = lastLink();
$first = preg_match('/confirm\.php\?token=[0-9a-f]+/', mails(), $m) ? $m[0] : '';
[$code, $html] = http($first);
check('ouvrir le lien ne suffit pas, il faut confirmer', $code === 200 && str_contains($html, 'Intrus') && row($email) == $before);
[$code] = http('confirm.php', ['token' => 'faux']);
check('un faux jeton est refusé', $code === 404 && row($email) == $before);
$token = substr($first, strlen('confirm.php?token='));
[$code] = http('confirm.php', ['token' => $token]);
check('la confirmation remplace le document', $code === 200 && str_contains(content($email), 'remplacement') && row($email)['nom'] === 'Intrus');
check("l'ancien fichier est supprimé", !is_file($config['storage_dir'] . '/' . $before['filename']));
[$code] = http('confirm.php', ['token' => $token]);
check('le lien ne sert qu\'une fois', $code === 404);

touch("$tmp/panne");
$count = count(files());
$html = deposit('Test', $email, $ok, 'panne')[1];
check("sans e-mail envoyé, l'attestation reste et le fichier est retiré", str_contains($html, 'actuelle est conservée') && count(files()) === $count);
unlink("$tmp/panne");
for ($i = 0; $i < 6; $i++) $code = deposit('Test', $email, $ok, 'abus')[0];
check('les demandes répétées sont limitées', $code === 429);

echo "Attestation expirée\n";
open_db($config)->exec("UPDATE attestations SET expiry_at = 1 WHERE parent_email = '$email'");
[$code] = deposit('Exemple', $email, $ok, 'renouvellement');
check('le renouvellement est direct', $code === 200 && str_contains(content($email), 'renouvellement'));

echo "Journaux et purge\n";
$logs = implode('', array_map('file_get_contents', array_merge(glob("$tmp/storage/logs/*.log"), glob("$tmp/storage/logs/*.csv"))));
check('ni adresse, ni nom, ni IP', $logs !== '' && !preg_match('/fictif@|Exemple|Intrus|127\.0\.0\.1/i', $logs));
file_put_contents("$tmp/storage/logs/upload.log", "[2025-01-01T10:00:00+00:00] vieux secret\nsuite sans date\n[" . date('c') . "] récent\n");
file_put_contents("$tmp/storage/logs/receptions.csv", "2025-01-01T10:00:00+00:00;1;Ancien;Nom;a@example.org;f.pdf\n" . date('c') . ";2;depot\n");
open_db($config)->exec('UPDATE pending_deposits SET created_at = 1');
exec(PHP_BINARY . ' ' . escapeshellarg("$tmp/cron/purge.php"), $out, $exit);
check('les vieilles lignes partent, les récentes restent', trim(preg_replace('/^\[.*?\] /', '', file_get_contents("$tmp/storage/logs/upload.log"))) === 'récent'
    && !str_contains(file_get_contents("$tmp/storage/logs/receptions.csv"), 'example.org') && str_contains(file_get_contents("$tmp/storage/logs/receptions.csv"), ';2;depot'));
$pending = (int)open_db($config)->query('SELECT COUNT(*) FROM pending_deposits')->fetchColumn();
check('les remplacements oubliés sont supprimés, fichiers compris', $exit === 0 && $pending === 0 && count(files()) === 2);

$log = file_get_contents("$tmp/server.log");
check('aucune erreur PHP', !preg_match('/PHP (Warning|Fatal|Notice|Deprecated|Parse)/', $log . implode("\n", $out)));
if (preg_match_all('/PHP (Warning|Fatal|Notice|Deprecated|Parse).*/', $log, $m)) echo implode("\n", array_unique($m[0])) . "\n";

echo $failures ? "\n$failures échec(s)\n" : "\nTout est vert\n";
exit($failures ? 1 : 0);
