<?php
// lib/logs.php
// Journaux : ni nom, ni adresse complète, ni IP, et une durée de conservation limitée.

const LOG_RETENTION_DAYS = 90;

/** « sophie@exemple.fr » devient « s***@exemple.fr ». */
function mask_email(string $email): string {
    $at = strrpos($email, '@');
    return $at ? mb_substr($email, 0, 1) . '***' . substr($email, $at) : '***';
}

/**
 * Retire des journaux les lignes plus vieilles que la durée de conservation.
 * Une ligne sans date suit le sort de la précédente (message d'erreur sur plusieurs lignes).
 * Renvoie le nombre de lignes retirées.
 */
function prune_logs(string $dir, int $days): int {
    if ($days <= 0) return 0;
    $limit = date('Y-m-d', time() - $days * 86400);
    $removed = 0;
    foreach (array_merge(glob($dir . '/*.log') ?: [], glob($dir . '/*.csv') ?: []) as $file) {
        $fp = fopen($file, 'c+');
        if (!$fp) continue;
        if (flock($fp, LOCK_EX)) {
            $keep = '';
            $keepLine = false;
            $removedHere = 0;
            while (($line = fgets($fp)) !== false) {
                if (preg_match('/^[\["]?(\d{4}-\d{2}-\d{2})/', $line, $m)) $keepLine = $m[1] >= $limit;
                if ($keepLine) $keep .= $line;
                else $removedHere++;
            }
            if ($removedHere) {
                ftruncate($fp, 0);
                rewind($fp);
                fwrite($fp, $keep);
                fflush($fp);
                $removed += $removedHere;
            }
            flock($fp, LOCK_UN);
        }
        fclose($fp);
    }
    return $removed;
}
