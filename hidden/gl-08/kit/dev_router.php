<?php
/**
 * Router for `php -S 127.0.0.1:8391 -t html tests/dev_router.php` — the vhost's rewrites (deploy/apache-gl.conf),
 * so the proofs run without Apache: /sso, /sso/logout, /api/v1/health, and the canonical URLs (/x/new, /x/{id}/edit,
 * /x/{id}, /x → x.php or x/index.php). Anything that is a real file is served as it is.
 */
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$root = (getenv('GL_WORK') ?: '/work') . '/html';
if ($path !== '/' && is_file($root . $path)) {
    if (str_ends_with($path, '.webmanifest')) { header('Content-Type: application/manifest+json'); readfile($root . $path); return true; }
    return false;                                             // a static file or a real .php file
}
$map = ['/sso' => '/sso.php', '/sso/logout' => '/sso/logout.php', '/api/v1/health' => '/api/v1/health.php'];
$rel = rtrim($path, '/') ?: '/';
// The slug rewrites (the vhost's rules outside the canonical shape): a target its slice has not built yet answers 404 below, as Apache does.
if (preg_match('#^/i/([a-f0-9]{48})(?:/(claim|print))?$#', $path, $m)) { $_GET['token'] = $m[1]; $_REQUEST['token'] = $m[1]; $target = isset($m[2]) ? "/i/{$m[2]}.php" : '/i.php'; }
elseif (preg_match('#^/statements/([a-z_-]+)$#', $path, $m) && !is_file($root . "/statements/{$m[1]}.php")) { $_GET['statement'] = $m[1]; $_REQUEST['statement'] = $m[1]; $target = '/statements/statement.php'; }
elseif (preg_match('#^/reports/([a-z_-]+)$#', $path, $m) && !is_file($root . "/reports/{$m[1]}.php")) { $_GET['report'] = $m[1]; $_REQUEST['report'] = $m[1]; $target = '/reports/report.php'; }
elseif (preg_match('#^/(.+)/([0-9]+)/([a-z_-]+)$#', $rel, $m) && is_file($root . '/' . $m[1] . '/' . $m[3] . '.php')) { $target = '/' . $m[1] . '/' . $m[3] . '.php'; $_GET['id'] = $m[2]; $_REQUEST['id'] = $m[2]; }   // a page of a record: /invoices/{id}/print → invoices/print.php?id=
elseif (isset($map[$rel])) { $target = $map[$rel]; }
elseif ($rel === '/') { $target = '/index.php'; }
elseif (preg_match('#^/(.+)/new$#', $rel, $m) && is_file($root . '/' . $m[1] . '/form.php')) { $target = '/' . $m[1] . '/form.php'; }
elseif (preg_match('#^/(.+)/([0-9]+)/edit$#', $rel, $m) && is_file($root . '/' . $m[1] . '/form.php')) { $target = '/' . $m[1] . '/form.php'; $_GET['id'] = $m[2]; $_REQUEST['id'] = $m[2]; }
elseif (preg_match('#^/(.+)/([0-9]+)$#', $rel, $m) && is_file($root . '/' . $m[1] . '/view.php')) { $target = '/' . $m[1] . '/view.php'; $_GET['id'] = $m[2]; $_REQUEST['id'] = $m[2]; }
elseif (is_file($root . $rel . '.php')) { $target = $rel . '.php'; }
elseif (is_file($root . $rel . '/index.php')) { $target = $rel . '/index.php'; }
else { http_response_code(404); echo 'Not found'; return true; }
if (!is_file($root . $target)) { http_response_code(404); echo 'Not found'; return true; }     // a rewrite to a file its slice has not built yet: 404, as Apache answers
$_SERVER['SCRIPT_NAME'] = $target;
$_SERVER['SCRIPT_FILENAME'] = $root . $target;
chdir(dirname($root . $target));
require $root . $target;
return true;
