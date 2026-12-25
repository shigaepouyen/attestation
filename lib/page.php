<?php
// lib/page.php
// Page simple avec un message. $html est du HTML déjà échappé.

function render_page(string $title, string $html, int $httpCode = 200): never {
    http_response_code($httpCode);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    $title = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
    echo <<<HTML
<!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex">
<title>{$title}</title>
<style>
  body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; background: #f8f9fa; color: #212529; margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; line-height: 1.6; }
  .card { background: #fff; border: 1px solid #dee2e6; border-radius: .5rem; box-shadow: 0 4px 12px rgba(0,0,0,.08); padding: 2.5rem; margin: 1rem; max-width: 600px; }
  h1 { margin-top: 0; font-size: 1.6rem; }
  dt { color: #6c757d; } dd { margin: 0 0 .75rem; font-weight: 600; }
  .btn { display: inline-block; background: #007bff; color: #fff; border: 0; border-radius: .5rem; padding: .75rem 1.5rem; font: inherit; font-weight: 600; text-decoration: none; cursor: pointer; }
  .btn:hover { background: #0056b3; }
</style>
</head>
<body><div class="card"><h1>{$title}</h1>{$html}</div></body>
</html>
HTML;
    exit;
}
