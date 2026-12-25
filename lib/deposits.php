<?php
// lib/deposits.php
// Règles de dépôt : durée de validité et remplacement confirmé par e-mail.

const PENDING_DAYS = 7;          // durée de vie du lien de confirmation
const MAX_PENDING_PER_DAY = 5;   // demandes de remplacement par adresse et par 24 h

/** Dernière date de validité acceptée (Y-m-d) : une attestation vaut 6 mois. */
function max_expiry_date(array $config): string {
    $months = max(1, (int)($config['max_validity_months'] ?? 6));
    return date('Y-m-d', strtotime("+{$months} months"));
}

/**
 * Enregistre l'attestation de cette adresse, à la place de la précédente s'il y en a une.
 * Renvoie [identifiant, ancien fichier] : l'appelant efface l'ancien fichier une fois
 * la transaction validée.
 */
function save_deposit(PDO $db, array $d): array {
    $stmt = $db->prepare('SELECT id, filename FROM attestations WHERE parent_email = ? COLLATE NOCASE ORDER BY uploaded_at DESC');
    $stmt->execute([$d['parent_email']]);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC);
    $values = [$d['nom'], $d['prenom'], $d['filename'], bin2hex(random_bytes(24)), time(), $d['expiry_at']];

    if ($existing) {
        $db->prepare('UPDATE attestations SET nom=?, prenom=?, filename=?, token=?, uploaded_at=?, expiry_at=?, reminder_sent=0, deleted_at=NULL WHERE id=?')
           ->execute([...$values, $existing['id']]);
        return [(int)$existing['id'], $existing['filename']];
    }
    $db->prepare('INSERT INTO attestations (nom, prenom, filename, token, uploaded_at, expiry_at, parent_email) VALUES (?,?,?,?,?,?,?)')
       ->execute([...$values, $d['parent_email']]);
    return [(int)$db->lastInsertId(), null];
}

/** Une attestation encore valable existe-t-elle pour cette adresse ? */
function has_active_deposit(PDO $db, string $email): bool {
    $stmt = $db->prepare('SELECT 1 FROM attestations WHERE parent_email = ? COLLATE NOCASE AND deleted_at IS NULL AND expiry_at > ?');
    $stmt->execute([$email, time()]);
    return (bool)$stmt->fetchColumn();
}

/** Met un remplacement en attente. Renvoie le jeton à envoyer par e-mail, ou null si trop de demandes. */
function add_pending(PDO $db, array $d): ?string {
    $stmt = $db->prepare('SELECT COUNT(*) FROM pending_deposits WHERE parent_email = ? COLLATE NOCASE AND created_at > ?');
    $stmt->execute([$d['parent_email'], time() - 86400]);
    if ((int)$stmt->fetchColumn() >= MAX_PENDING_PER_DAY) return null;

    $token = bin2hex(random_bytes(24));
    $db->prepare('INSERT INTO pending_deposits (nom, prenom, parent_email, filename, token_hash, created_at, expiry_at) VALUES (?,?,?,?,?,?,?)')
       ->execute([$d['nom'], $d['prenom'], $d['parent_email'], $d['filename'], hash('sha256', $token), time(), $d['expiry_at']]);
    return $token;
}

function find_pending(PDO $db, string $token): ?array {
    $stmt = $db->prepare('SELECT * FROM pending_deposits WHERE token_hash = ? AND created_at > ?');
    $stmt->execute([hash('sha256', $token), time() - PENDING_DAYS * 86400]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Supprime les remplacements jamais confirmés, fichier compris. Renvoie leur nombre. */
function purge_pending(PDO $db, array $config): int {
    $stmt = $db->prepare('SELECT id, filename FROM pending_deposits WHERE created_at <= ?');
    $stmt->execute([time() - PENDING_DAYS * 86400]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        delete_stored_file($config, $row['filename']);
        $db->prepare('DELETE FROM pending_deposits WHERE id = ?')->execute([$row['id']]);
    }
    return count($rows);
}

function delete_stored_file(array $config, ?string $filename): void {
    if ($filename === null || $filename === '') return;
    $path = rtrim($config['storage_dir'], '/') . '/' . basename($filename);
    if (is_file($path)) @unlink($path);
}
