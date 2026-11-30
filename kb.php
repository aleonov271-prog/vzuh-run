<?php
/* ============================================================
   ВЖУХ — сохранение базы знаний (kb.php)

   Назначение: кладётся в корень сайта рядом с publish.php.
   Редактор базы знаний (kb-editor.html) отправляет POST и файл
   data/knowledge.js перезаписывается целиком.

   Проверка работоспособности: открыть в браузере
   https://ваш-сайт/kb.php — должно ответить
   «{"ok":false,"error":"method"}».

   Безопасность: пароль сравнивается через hash_equals; путь из
   запроса не берётся (пишется только data/knowledge.js);
   атомарная запись (tmp + rename) под flock; две ротируемые
   копии предыдущих версий в data/_backups/.
   ============================================================ */

header('Access-Control-Allow-Origin: *');
header('Content-Type: application/json; charset=utf-8');

/* --- Пароль (тот же, что для публикации) — в secrets.php ------- */
if (is_file(__DIR__ . '/secrets.php')) { require __DIR__ . '/secrets.php'; }
if (!defined('KB_PASSWORD')) { define('KB_PASSWORD', ''); }

/* Лимит размера базы знаний (байт). Текущая база ~1,9 МБ */
define('MAX_CONTENT_BYTES', 3000000);

function respond($ok, $error = '') {
  echo json_encode(array('ok' => $ok, 'error' => $error), JSON_UNESCAPED_UNICODE);
  exit;
}

/* CORS-предзапрос браузера */
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  header('Access-Control-Allow-Methods: POST, OPTIONS');
  header('Access-Control-Allow-Headers: Content-Type');
  respond(true);
}

/* Только POST */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  http_response_code(405);
  respond(false, 'method');
}

$password = isset($_POST['password']) ? (string)$_POST['password'] : '';
$content  = isset($_POST['content'])  ? (string)$_POST['content']  : '';

if (!defined('KB_PASSWORD') || KB_PASSWORD === '') {
  http_response_code(500);
  respond(false, 'password_not_set');
}
if (!hash_equals(KB_PASSWORD, $password)) {
  sleep(1);
  http_response_code(403);
  respond(false, 'wrong_password');
}

/* Нормализация переносов и лимит размера */
$content = str_replace("\r\n", "\n", $content);
if (strlen($content) === 0 || strlen($content) > MAX_CONTENT_BYTES) {
  respond(false, 'size');
}
/* Содержимое должно быть базой знаний (маркер где-то в файле) */
if (strpos($content, 'window.WZ_KNOWLEDGE') === false) {
  respond(false, 'format');
}

/* «</» внутри JSON-строк разорвал бы <script>-тег страницы:
   экранируем по всему файлу (\/ в JS-строках валиден) */
$content = str_replace('</', '<\\/', $content);

$target  = __DIR__ . '/data/knowledge.js';
$backups = __DIR__ . '/data/_backups';

if (!is_dir(dirname($target))) { respond(false, 'no_data_dir'); }
if (!is_dir($backups))         { @mkdir($backups, 0755, true); }

/* Блокировка одновременных записей */
$lockPath = __DIR__ . '/data/knowledge.lock';
$lock = @fopen($lockPath, 'c');
if (!$lock || !flock($lock, LOCK_EX)) {
  if ($lock) { @fclose($lock); }
  http_response_code(500);
  respond(false, 'busy');
}

function kbfail($code, $http = null) {
  global $lock;
  flock($lock, LOCK_UN);
  @fclose($lock);
  if ($http) { http_response_code($http); }
  respond(false, $code);
}

/* --- Резервные копии: .php с «глушилкой» -----------------------------
   .htaccess на Beget статику не защищает (её отдаёт nginx), поэтому копии
   пишем как .php с заголовком exit: по прямой ссылке сервер отдаёт пустоту. */
define('BACKUP_GUARD', "<?php exit; /* резервная копия: по URL не отдаётся */ ?>\n");

function backup_put($path, $data) {
  return @file_put_contents($path, BACKUP_GUARD . $data, LOCK_EX) !== false;
}
function backup_text($path) {
  $t = @file_get_contents($path);
  if ($t === false) { return ''; }
  $p = strpos($t, "?>\n");
  return $p === false ? $t : substr($t, $p + 3);
}
function backup_migrate($dir, $base) {
  $old = $dir . '/' . $base . '.js';
  $new = $dir . '/' . $base . '.php';
  if (is_file($old)) {
    if (!is_file($new)) { backup_put($new, (string)@file_get_contents($old)); }
    @unlink($old);
  }
}

/* Ротация бэкапов ДО записи: prev → prev-2 → затирается.
   Копировать надо ДО rename: после записи $target уже новая версия,
   и бэкап получался копией новой (то есть бесполезным). */
if (!is_dir($backups)) { @mkdir($backups, 0755, true); }
backup_migrate($backups, 'knowledge-prev');
backup_migrate($backups, 'knowledge-prev-2');
if (is_file($target)) {
  if (is_file($backups . '/knowledge-prev.php')) {
    backup_put($backups . '/knowledge-prev-2.php', backup_text($backups . '/knowledge-prev.php'));
  }
  backup_put($backups . '/knowledge-prev.php', (string)@file_get_contents($target));
}

$tmpPath  = $target . '.tmp';
$written  = @file_put_contents($tmpPath, $content, LOCK_EX);
$renamed  = $written !== false && @rename($tmpPath, $target);

if ($written === false || !$renamed) {
  @unlink($tmpPath);
  kbfail('write_failed', 500);
}

flock($lock, LOCK_UN);
@fclose($lock);

respond(true);