<?php
// lib/db.php
// Ouverture de la base, avec les mises à niveau qui ne se font qu'une fois.

function open_db(array $config): PDO {
    $db = new PDO('sqlite:' . $config['db_file']);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec('PRAGMA busy_timeout = 5000');

    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 1) {
        // Remplacements en attente de confirmation par e-mail.
        $db->exec('CREATE TABLE IF NOT EXISTS pending_deposits (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            nom TEXT NOT NULL,
            prenom TEXT NOT NULL,
            parent_email TEXT NOT NULL,
            filename TEXT NOT NULL,
            token_hash TEXT NOT NULL UNIQUE,
            created_at INTEGER NOT NULL,
            expiry_at INTEGER NOT NULL
        )');
        // Les noms étaient enregistrés déjà convertis en HTML : « D&#039;Exemple ».
        // Seule l'apostrophe pouvait l'être, les autres caractères spéciaux sont refusés au dépôt.
        $db->exec("UPDATE attestations SET
            nom = replace(nom, '&#039;', ''''),
            prenom = replace(prenom, '&#039;', '''')
            WHERE nom LIKE '%&#039;%' OR prenom LIKE '%&#039;%'");
        $db->exec('PRAGMA user_version = 1');
    }
    return $db;
}
