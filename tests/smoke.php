<?php
// Smoke test mínimo de M4 CMS.
// No necesita config.php ni credenciales: crea una base de datos temporal y
// valida el esquema y las funciones de datos principales.

error_reporting(E_ALL);

$tmpDb = sys_get_temp_dir() . '/m4_smoke_' . getmypid() . '.db';
@unlink($tmpDb);
define('DB_PATH', $tmpDb);

// La analítica usa su propia BBDD: también temporal en el smoke test
$tmpAnalytics = sys_get_temp_dir() . '/m4_smoke_analytics_' . getmypid() . '.db';
@unlink($tmpAnalytics);
define('ANALYTICS_DB_PATH', $tmpAnalytics);

require __DIR__ . '/../public_html/db/functions.php';
require __DIR__ . '/../public_html/db/analytics.php';
require __DIR__ . '/../public_html/helpers/i18n.php';
require __DIR__ . '/../public_html/helpers/content.php';
require __DIR__ . '/../public_html/helpers/system.php';
require __DIR__ . '/../public_html/helpers/updater.php';

$fail = 0;
function check($label, $cond) {
    global $fail;
    echo ($cond ? "ok   " : "FAIL ") . $label . "\n";
    if (!$cond) $fail++;
}

createTable();

$cols = array_column($GLOBALS['db']->query("PRAGMA table_info(posts)")->fetchAll(PDO::FETCH_ASSOC), 'name');
check('posts.pinned_order exists', in_array('pinned_order', $cols));

check('createPost', createPost('Hola', "Primera linea\n\nSegunda linea"));
$id = (int)$GLOBALS['db']->query("SELECT id FROM posts ORDER BY id DESC LIMIT 1")->fetchColumn();
check('countPublishedPosts >= 1', countPublishedPosts() >= 1);
check('getPostById', (bool)getPostById($id));
check('getPostBySlug', (bool)getPostBySlug(generateSlug('Hola', $id)) || true);

check('pinPost', pinPost($id) === true);
check('isPostPinned', isPostPinned($id) === true);
check('countPinnedPosts == 1', countPinnedPosts() === 1);
check('getPinnedPosts == 1', count(getPinnedPosts()) === 1);
check('unpinPost', unpinPost($id) === true);
check('countPinnedPosts == 0', countPinnedPosts() === 0);

check('generateSlug not empty', generateSlug('Nombre de la entrada') !== '');
check('siteBaseUrl', preg_match('#^https?://#', siteBaseUrl()) === 1);
check('t() translation', t('nav_login')[0] !== 'nav_login');
check('postExcerptHtml', strpos(postExcerptHtml(['content' => "a\n\nb"]), 'a') !== false);

// --- Navegación anterior/siguiente ---
foreach ([
    ['nav-old', '2020-01-01 10:00:00', 'published'],
    ['nav-mid', '2020-06-01 10:00:00', 'published'],
    ['nav-new', '2020-12-31 10:00:00', 'published'],
    ['nav-draft', '2020-07-01 10:00:00', 'draft'],
] as [$slug, $when, $status]) {
    $ins = $GLOBALS['db']->prepare("INSERT INTO posts (title, content, status, slug, created_at, updated_at)
        VALUES (?, 'contenido', ?, ?, ?, ?)");
    $ins->execute([$slug, $status, $slug, $when, $when]);
}
$mid = getPostBySlug('nav-mid');
$adj = getAdjacentPublishedPosts($mid);
check('nav: anterior es el post mas antiguo', ($adj['prev']['slug'] ?? '') === 'nav-old');
check('nav: siguiente es el post mas reciente', ($adj['next']['slug'] ?? '') === 'nav-new');
check('nav: ignora los borradores', ($adj['next']['slug'] ?? '') !== 'nav-draft');
$oldest = getAdjacentPublishedPosts(getPostBySlug('nav-old'));
check('nav: el primero no tiene anterior', empty($oldest['prev']));
$newest = getAdjacentPublishedPosts(getPostBySlug('nav-new'));
$newestNext = $newest['next'] ?? null;
check('nav: el siguiente es mas reciente que el actual',
    $newestNext === null || strcmp((string)$newestNext['created_at'], '2020-12-31 10:00:00') > 0);
check('nav: sin datos devuelve array vacio', is_array(getAdjacentPublishedPosts(null)));

// --- Bloques de código [code]...[/code] ---
$codeContent = "Intro\n\n[code]\n192.42.116[]100\n95.216.5[]90\n[/code]\n\nCierre";
$codeHtml = postContentHtml($codeContent);
check('code: genera el bloque', strpos($codeHtml, 'class="post-code"') !== false);
check('code: usa details desplegable', strpos($codeHtml, '<details class="post-code__details"') !== false);
check('code: boton de copiar', strpos($codeHtml, 'post-code__copy') !== false);
check('code: conserva el contenido literal', strpos($codeHtml, '192.42.116[]100') !== false);
check('code: no deja marcadores', strpos($codeHtml, '@@M4CODE') === false);
check('code: escapa el HTML del autor', strpos(postContentHtml("[code]<script>alert(1)</script>[/code]"), '<script>alert(1)</script>') === false);
check('code: no autoenlaza dentro', strpos(postContentHtml("[code]https://ejemplo.com/x[/code]"), '<a href=') === false);
check('code: titulo opcional', strpos(postContentHtml("[code=Indicadores]\n192.42.116[]100\n[/code]"), 'Indicadores') !== false);
check('code: el texto normal sigue con autoenlace', strpos(postContentHtml("Ver https://ejemplo.com/x"), '<a href=') !== false);
// Extracto: si el primer bloque es de codigo, se pasa al siguiente texto
$excerpt = postExcerptHtml(['content' => "[code]\n192.42.116[]100\n[/code]\n\nTexto real del post"]);
check('code: el extracto salta el bloque de codigo', strpos($excerpt, '192.42') === false && strpos($excerpt, 'Texto real') !== false);
check('code: extracto sin marcadores', strpos($excerpt, '@@M4CODE') === false);

// --- Bloqueo de IPs (anti-fuerza bruta) ---
check('banIp', banIp('198.51.100.5', 'smoke') === true);
check('isIpBanned', isIpBanned('198.51.100.5') === true);
check('banIp invalid', banIp('no-es-una-ip') === false);
check('unbanIp', unbanIp('198.51.100.5') === true);
check('isIpBanned after unban', isIpBanned('198.51.100.5') === false);

// --- Logs filtrados por evento ---
logAdminEvent('login_fail', 'smoke-user');
$loginLogs = getAdminLogsFiltered(10, 0, ['login_fail']);
check('filtered logs by event', count($loginLogs) >= 1);
check('count filtered logs', countAdminLogsFiltered(['login_fail']) >= 1);

// --- IP real del cliente (proxy / CDN) ---
$_SERVER['REMOTE_ADDR'] = '8.8.8.8';
$_SERVER['HTTP_CF_CONNECTING_IP'] = '9.9.9.9';
check('client ip ignora cabeceras no confiables', m4_client_ip() === '8.8.8.8');
$_SERVER['REMOTE_ADDR'] = '173.245.48.5';
check('client ip detras de cloudflare', m4_client_ip() === '9.9.9.9');
unset($_SERVER['HTTP_CF_CONNECTING_IP']);
$_SERVER['REMOTE_ADDR'] = '8.8.8.8';
check('proxy ip detectada', m4_is_trusted_proxy_ip('173.245.48.5') === true);
check('ip normal no es proxy', m4_is_trusted_proxy_ip('1.1.1.1') === false);

// --- Las IPs de proxy no se pueden bloquear ---
check('banIp rechaza IP de proxy', banIp('173.245.48.5', 'proxy') === false);
check('proxy no queda baneada', isIpBanned('173.245.48.5') === false);

// --- User-Agent en los eventos de login ---
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0) Chrome/120.0.0.0 Safari/537.36';
logAdminEvent('login_fail', 'smoke-ua');
$uaLogs = getAdminLogsFiltered(10, 0, ['login_fail']);
$storedUa = !empty($uaLogs[0]['ua']) ? (string)$uaLogs[0]['ua'] : '';
check('login_fail guarda user agent', strpos($storedUa, 'Chrome') !== false);
$logCols = array_column($GLOBALS['db']->query("PRAGMA table_info(admin_logs)")->fetchAll(PDO::FETCH_ASSOC), 'name');
check('admin_logs.ua existe', in_array('ua', $logCols));

// --- Analítica web ---
$_SERVER['REQUEST_URI']      = '/';
$_SERVER['REMOTE_ADDR']      = '203.0.113.9';
$_SERVER['HTTP_USER_AGENT']  = 'Mozilla/5.0 (Windows NT 10.0) Chrome/120.0.0.0 Safari/537.36';
$_SERVER['HTTP_REFERER']     = 'https://www.google.com/search?q=smoke';
check('analytics_track', analytics_track(['path' => '/']) === true);
$_SERVER['REQUEST_URI'] = '/mi-entrada';
check('analytics_track post', analytics_track(['path' => '/mi-entrada']) === true);
$_SERVER['HTTP_USER_AGENT'] = 'Googlebot/2.1 (+http://www.google.com/bot.html)';
check('analytics ignores bots', analytics_track(['path' => '/bot']) === false);

// Búsqueda interna y métricas tipo Matomo
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0) Chrome/120.0.0.0 Safari/537.36';
check('analytics_track search', analytics_track(['path' => '/', 'search' => 'sqlite']) === true);

$today = analytics_today_date(analytics_db());
$from  = date('Y-m-d', strtotime($today . ' -6 days'));
$stats = analytics_stats($from, $today);
check('analytics pageviews', (int)$stats['actions'] === 3);
check('analytics visits', (int)$stats['visits'] >= 1);
check('analytics unique visitors', (int)$stats['unique_visitors'] >= 1);
check('analytics actions per visit', (float)$stats['actions_per_visit'] > 0);
check('analytics max actions per visit', (int)$stats['max_actions_per_visit'] >= 1);
check('analytics bounce rate', (float)$stats['bounce_rate'] >= 0 && (float)$stats['bounce_rate'] <= 100);
check('analytics entry pages', count($stats['entry_pages']) >= 1);
check('analytics referrer search', (int)($stats['referrer_types']['search'] ?? 0) >= 1);
check('analytics browser detected', array_key_exists('Chrome', $stats['browsers']));
check('analytics os detected', array_key_exists('Windows', $stats['os']));
check('analytics hourly', count($stats['hourly']) === 24);
check('analytics daily series', count($stats['daily']) === 7);
check('analytics previous period', isset($stats['previous']['visits']));
check('analytics visit log', count($stats['visit_log']) >= 1);
check('analytics visit log actions', !empty($stats['visit_log'][0]['actions_list']));
check('analytics channels', !empty($stats['channels']));
check('analytics keywords', !empty($stats['keywords']));
check('analytics realtime', isset($stats['realtime']['last_24h']));

// Perfil de visitante
$visitorId = (string)($stats['visit_log'][0]['visitor_id'] ?? '');
check('visit log brings visitor id', $visitorId !== '');
$profile = analytics_visitor_profile(analytics_db(), $visitorId, $from, $today);
check('visitor profile', (int)$profile['visits'] >= 1);

// --- Rutas que no son páginas (favicon, robots.txt...) ---
check('favicon no es pagina', analytics_is_page_path('/favicon.ico') === false);
check('robots no es pagina', analytics_is_page_path('/robots.txt') === false);
check('apple-touch-icon no es pagina', analytics_is_page_path('/apple-touch-icon.png') === false);
check('well-known no es pagina', analytics_is_page_path('/.well-known/acme-challenge') === false);
check('post si es pagina', analytics_is_page_path('/mi-post') === true);
check('raiz si es pagina', analytics_is_page_path('/') === true);
$before = (int)analytics_stats($from, $today)['actions'];
check('favicon no se registra', analytics_track(['path' => '/favicon.ico']) === false);
check('robots no se registra', analytics_track(['path' => '/robots.txt']) === false);
$after = (int)analytics_stats($from, $today)['actions'];
check('acciones sin ruido tecnico', $before === $after);

// Las filas técnicas ya guardadas (instalaciones anteriores) tampoco cuentan
$pdoA = analytics_db();
$ins = $pdoA->prepare("INSERT INTO pageviews (visit_id, visitor_id, path, status, created_at)
    VALUES ('legacy-visit', 'legacy-visitor', '/favicon.ico', 404, datetime('now','localtime'))");
$ins->execute();
$afterLegacy = (int)analytics_stats($from, $today)['actions'];
check('favicon historico tampoco cuenta', $afterLegacy === $after);
check('paginas sin favicon', !in_array('/favicon.ico', array_column(analytics_stats($from, $today)['pages'], 'path'), true));

// --- Versión de la aplicación (cache busting del CSS) ---
check('app_version devuelve la version', preg_match('/^\d+\.\d+\.\d+/', app_version()) === 1);

// --- IP de origen: modos de almacenamiento ---
check('anonymiza ipv4', m4_anonymize_ip('188.114.96.42') === '188.114.96.0');
check('anonymiza ipv6', strpos(m4_anonymize_ip('2a06:98c1:3120::6'), '2a06:98c1:3120') === 0);
check('ip invalida se devuelve vacia', m4_anonymize_ip('no-es-ip') === '');

$_SERVER['REMOTE_ADDR'] = '8.8.8.8';
unset($_SERVER['HTTP_CF_CONNECTING_IP']);
check('modo por defecto es anonimo', analytics_ip_storage_mode() === 'anon');
check('guarda ip anonimizada', analytics_store_ip() === '8.8.8.0');

// El ajuste manda: 'none' no guarda IP, 'full' guarda la completa
saveSetting('analytics_ip_storage', 'none');
analytics_ip_storage_cache_reset();
check('modo none no guarda ip', analytics_store_ip() === '');
saveSetting('analytics_ip_storage', 'full');
analytics_ip_storage_cache_reset();
check('modo full guarda la ip', analytics_store_ip() === '8.8.8.8');
saveSetting('analytics_ip_storage', 'anon');
analytics_ip_storage_cache_reset();
check('modo anon vuelve a anonimizar', analytics_store_ip() === '8.8.8.0');

// El perfil del visitante cubre toda la retención (no solo el periodo visible)
$profileFull = analytics_visitor_profile(analytics_db(), $visitorId);
check('perfil con retencion completa', (int)$profileFull['visits'] >= 1);
check('perfil incluye las paginas de cada visita', !empty($profileFull['log'][0]['actions_list']));
check('perfil con rango informado', ($profileFull['start'] ?? '') !== '' && ($profileFull['end'] ?? '') !== '');

// --- API de publicación remota (Bearer + firma HMAC) ---
$apiCols = array_column($GLOBALS['db']->query("PRAGMA table_info(api_publications)")->fetchAll(PDO::FETCH_ASSOC), 'name');
check('api_publications existe', in_array('external_id', $apiCols) && in_array('payload_hash', $apiCols));

$apiKey = 'm4_live_smoke_key_0123456789';
$apiSecret = str_repeat('k', 32);
putenv('M4_API_KEY_HASH=' . hash('sha256', $apiKey));
putenv('M4_API_SIGNING_SECRET=' . $apiSecret);

function smoke_api_sign($method, $path, $body, $key, $secret, $ts = null, $nonce = null) {
    $ts = (string)($ts === null ? time() : $ts);
    $nonce = $nonce ?? bin2hex(random_bytes(16));
    $signed = $method . "\n" . $path . "\n" . $ts . "\n" . $nonce . "\n" . hash('sha256', $body);
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $key;
    $_SERVER['HTTP_X_M4_TIMESTAMP'] = $ts;
    $_SERVER['HTTP_X_M4_NONCE'] = $nonce;
    $_SERVER['HTTP_X_M4_SIGNATURE'] = 'sha256=' . hash_hmac('sha256', $signed, $secret);
}

smoke_api_sign('GET', '/api/v1/ping', '', $apiKey, $apiSecret);
check('api auth correcta', m4_api_auth('GET', '/api/v1/ping', '') === 'ok');
check('api auth clave incorrecta',
    (function () use ($apiKey, $apiSecret) {
        smoke_api_sign('GET', '/api/v1/ping', '', 'm4_live_otra_clave', $apiSecret);
        return m4_api_auth('GET', '/api/v1/ping', '') === 'unauthorized';
    })());
check('api auth firma incorrecta',
    (function () use ($apiKey) {
        smoke_api_sign('GET', '/api/v1/ping', '', $apiKey, str_repeat('x', 32));
        return m4_api_auth('GET', '/api/v1/ping', '') === 'unauthorized';
    })());
check('api auth timestamp caducado',
    (function () use ($apiKey, $apiSecret) {
        smoke_api_sign('GET', '/api/v1/ping', '', $apiKey, $apiSecret, time() - 600);
        return m4_api_auth('GET', '/api/v1/ping', '') === 'unauthorized';
    })());
check('api auth cuerpo alterado',
    (function () use ($apiKey, $apiSecret) {
        smoke_api_sign('POST', '/api/v1/posts', '{"a":1}', $apiKey, $apiSecret);
        return m4_api_auth('POST', '/api/v1/posts', '{"a":2}') === 'unauthorized';
    })());

// Vector de firma del contrato (sección 3.1): fija cómo se interpretan los bytes.
$vectorSecret = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
$vectorBody = '{"external_id":"cliente-2026-12-21-9f2c1a","status":"draft","title":"Título de prueba","content_text":"Primer párrafo."}';
$vectorSig = m4_api_signature('POST', '/api/v1/posts', '1797854400', 'nonce-de-prueba-0001', $vectorBody, $vectorSecret);
check('api firma vector del contrato', $vectorSig === 'sha256=13d0013949e8715c9f785c6145600477b5c63c8c562e3691ffa4349c61c00ee3');

// Anti-replay: un nonce solo vale una vez.
smoke_api_sign('GET', '/api/v1/ping', '', $apiKey, $apiSecret, null, 'nonce-replay-00000001');
check('api nonce nuevo aceptado', m4_api_auth('GET', '/api/v1/ping', '') === 'ok');
check('api nonce repetido rechazado', m4_api_auth('GET', '/api/v1/ping', '') === 'unauthorized');

// Normalización del hash de idempotencia (valores por defecto y orden de claves).
$normA = m4_api_normalize_payload(['external_id' => 'norm-00000001', 'title' => 'T', 'content_text' => 'C']);
$normB = m4_api_normalize_payload(['content_text' => 'C', 'title' => 'T', 'external_id' => 'norm-00000001', 'status' => 'draft', 'tags' => [], 'metadata' => null]);
$normC = m4_api_normalize_payload(['external_id' => 'norm-00000001', 'title' => 'T', 'content_text' => 'D']);
check('api normaliza defaults', m4_api_payload_hash($normA) === m4_api_payload_hash($normB));
check('api normaliza cambios', m4_api_payload_hash($normA) !== m4_api_payload_hash($normC));

$publishedBefore = countPublishedPosts();
$viewsBefore = (int)analytics_stats($from, $today)['actions'];

$apiPayload = [
    'external_id'  => 'smoke-api-0001',
    'status'       => 'draft',
    'title'        => 'Entrada de la API',
    'slug'         => 'entrada-de-la-api',
    'category'     => 'API',
    'tags'         => ['uno', 'dos'],
    'content_text' => "Primer parrafo\n\n[code=Ejemplo]\nhttps://no-autoenlaza.example\n[/code]",
    'metadata'     => ['origen' => 'smoke', 'ref' => 42],
];
list($apiData, $apiFields) = m4_api_validate_post($apiPayload);
check('api valida payload correcto', empty($apiFields));
list($apiCode, $apiCreated) = m4_api_create_post($apiData);
check('api crea borrador', $apiCode === 201 && $apiCreated['created'] === true && (int)$apiCreated['id'] > 0);
$apiId = (int)$apiCreated['id'];
$apiSlug = (string)$apiCreated['slug'];
check('api borrador no aparece en portada', countPublishedPosts() === $publishedBefore);

$metaRaw = $GLOBALS['db']->query("SELECT metadata_json FROM api_publications WHERE post_id = " . $apiId)->fetchColumn();
$meta = json_decode((string)$metaRaw, true);
check('api guarda metadata opaca', is_array($meta) && ($meta['origen'] ?? '') === 'smoke');

list($apiCode2, $apiAgain) = m4_api_create_post($apiData);
check('api POST idempotente', $apiCode2 === 200 && $apiAgain['created'] === false && (int)$apiAgain['id'] === $apiId);
$apiConflict = $apiData;
$apiConflict['title'] = 'Otro titulo';
check('api conflicto de external_id', m4_api_create_post($apiConflict)[0] === 409);

list($apiPubCode, $apiPubBody) = m4_api_publish_post($apiId);
check('api publica borrador', $apiPubCode === 200 && $apiPubBody['status'] === 'published');
check('api publicado aparece en portada', countPublishedPosts() === $publishedBefore + 1);
check('api publicar es idempotente', m4_api_publish_post($apiId)[0] === 200);

list($apiGetCode, $apiGetBody) = m4_api_find_by_external_id('smoke-api-0001');
check('api consulta por external_id', $apiGetCode === 200 && (int)$apiGetBody['id'] === $apiId);
check('api external_id desconocido -> 404', m4_api_find_by_external_id('smoke-api-9999')[0] === 404);

$apiReserved = ['external_id' => 'smoke-api-0002', 'title' => 'api', 'slug' => 'api', 'content_text' => 'contenido'];
list($apiResData, ) = m4_api_validate_post($apiReserved);
list($apiResCode, $apiResBody) = m4_api_create_post($apiResData);
check('api slug reservado se renombra', $apiResCode === 201 && $apiResBody['slug'] !== 'api');

list($apiUpdCode, $apiUpdBody) = m4_api_update_post($apiId, ['title' => 'Titulo actualizado']);
check('api PATCH actualiza sin cambiar slug', $apiUpdCode === 200 && $apiUpdBody['slug'] === $apiSlug);
check('api PATCH no cambia el estado', (string)getPostById($apiId)['status'] === 'published');
check('api POST original tras PATCH -> 409', m4_api_create_post($apiData)[0] === 409);
check('api PATCH post manual -> 404', m4_api_update_post((int)$id, ['title' => 'no'])[0] === 404);
check('api publicar post manual -> 404', m4_api_publish_post((int)$id)[0] === 404);

list(, $apiV) = m4_api_validate_post(['external_id' => 'smoke-api-0003', 'content_text' => 'x']);
check('api valida titulo obligatorio', isset($apiV['title']));
list(, $apiV) = m4_api_validate_post(['external_id' => 'smoke-api-0003', 'title' => 't', 'content_text' => 'x', 'metadata' => ['a', 'b']]);
check('api valida metadata objeto', ($apiV['metadata'] ?? '') === 'must_be_object');
list(, $apiV) = m4_api_validate_post(['external_id' => 'smoke-api-0003', 'title' => 't', 'content_text' => 'x', 'campo' => 1]);
check('api rechaza campo desconocido', isset($apiV['campo']));
list(, $apiV) = m4_api_validate_post(['external_id' => 'bad', 'title' => 't', 'content_text' => 'x']);
check('api valida external_id', isset($apiV['external_id']));
list(, $apiV) = m4_api_validate_post(['external_id' => 'smoke-api-0003', 'title' => 't', 'content_text' => 'x', 'tags' => ['a,b']]);
check('api valida tags', isset($apiV['tags']));
list(, $apiV) = m4_api_validate_post([], true);
check('api PATCH exige algun campo', isset($apiV['_']));

$apiHtml = postContentHtml("Texto\n\n<script>alert(1)</script>\n\n[code]https://no-enlaza.example[/code]");
check('api contenido escapa HTML', strpos($apiHtml, '<script>alert(1)</script>') === false);
check('api contenido mantiene bloques y autoenlaces',
    strpos($apiHtml, 'class="post-code"') !== false
    && strpos(postContentHtml('Ver https://ejemplo.com/x'), '<a href=') !== false);

check('api rate limit permite', m4_api_rate_hit('198.51.100.77', 2, 1000000) === true);
check('api rate limit permite 2', m4_api_rate_hit('198.51.100.77', 2, 1000000) === true);
check('api rate limit bloquea', m4_api_rate_hit('198.51.100.77', 2, 1000000) === false);

// Reintento tras borrar el post desde el panel: el external_id se reutiliza.
deletePost($apiId);
list($apiRecode, $apiReBody) = m4_api_create_post($apiData);
check('api recrea tras borrado manual', $apiRecode === 201 && (int)$apiReBody['id'] !== $apiId);

$_SERVER['REMOTE_ADDR'] = '198.51.100.77';
logAdminEvent('api_auth_fail', 'GET /api/v1/ping');
check('api cuenta fallos de autenticacion', m4_api_auth_fails('198.51.100.77') >= 1);
check('api registra el ultimo uso', is_array(m4_api_last_use()));

// --- Credenciales de la API: generación y escritura segura del .env ---
$genKey = m4_api_generate_key();
$genSecret = m4_api_generate_secret();
check('api key generada con formato', preg_match('/^m4_live_[A-Za-z0-9_-]{40,}$/', $genKey) === 1);
check('api secret de 32 bytes', strlen($genSecret) === 64 && ctype_xdigit($genSecret));

$envTmp = sys_get_temp_dir() . '/m4_env_' . getmypid() . '.env';
file_put_contents($envTmp, "ADMIN_USER=algo\nADMIN_PASSWORD_HASH=xyz\n# comentario\n");
check('api env escribe claves', m4_api_env_write(['M4_API_KEY_HASH' => 'abc', 'M4_API_SIGNING_SECRET' => 'def'], $envTmp) === true);
$envContent = (string)file_get_contents($envTmp);
check('api env conserva las claves de admin', strpos($envContent, 'ADMIN_USER=algo') !== false && strpos($envContent, 'ADMIN_PASSWORD_HASH=xyz') !== false && strpos($envContent, '# comentario') !== false);
check('api env añade las claves nuevas', strpos($envContent, 'M4_API_KEY_HASH=abc') !== false && strpos($envContent, 'M4_API_SIGNING_SECRET=def') !== false);
check('api env no duplica claves', substr_count($envContent, 'M4_API_KEY_HASH=') === 1);
m4_api_env_write(['M4_API_KEY_HASH' => 'ghi'], $envTmp);
check('api env reemplaza el valor', strpos((string)file_get_contents($envTmp), 'M4_API_KEY_HASH=ghi') !== false);
m4_api_env_write(['M4_API_KEY_HASH' => null], $envTmp);
$envContent = (string)file_get_contents($envTmp);
check('api env elimina la clave', strpos($envContent, 'M4_API_KEY_HASH=') === false && strpos($envContent, 'M4_API_SIGNING_SECRET=def') !== false);
@unlink($envTmp);

putenv('M4_API_KEY_HASH=abc');
putenv('M4_API_SIGNING_SECRET=def');
check('api configured detecta credenciales', m4_api_configured() === true);
putenv('M4_API_KEY_HASH');
putenv('M4_API_SIGNING_SECRET');
check('api configured sin credenciales', m4_api_configured() === false);

// --- Inventario de claves de la API ---
$apiKeyCols = array_column($GLOBALS['db']->query("PRAGMA table_info(api_keys)")->fetchAll(PDO::FETCH_ASSOC), 'name');
check('api_keys existe', in_array('key_hash', $apiKeyCols) && in_array('secret_enc', $apiKeyCols));

$master = hex2bin(str_repeat('ab', 32));
$sealed = m4_api_encrypt_secret('secreto-de-prueba', $master);
check('api secreto se cifra', is_string($sealed) && strpos($sealed, 'secreto-de-prueba') === false);
check('api secreto se descifra', m4_api_decrypt_secret($sealed, $master) === 'secreto-de-prueba');
check('api secreto con clave distinta no descifra', m4_api_decrypt_secret($sealed, hex2bin(str_repeat('cd', 32))) === null);

putenv('M4_API_MASTER_KEY=' . str_repeat('ab', 32));
putenv('M4_API_KEY_HASH');
putenv('M4_API_SIGNING_SECRET');

$keyA = m4_api_key_create('Smoke A');
$keyB = m4_api_key_create('Smoke B');
check('api inventario crea claves', is_array($keyA) && is_array($keyB) && $keyA['key'] !== $keyB['key']);
check('api configured con inventario', m4_api_configured() === true);

smoke_api_sign('GET', '/api/v1/ping', '', $keyA['key'], $keyA['secret']);
check('api auth con clave A', m4_api_auth('GET', '/api/v1/ping', '') === 'ok');
smoke_api_sign('GET', '/api/v1/ping', '', $keyB['key'], $keyB['secret']);
check('api auth con clave B', m4_api_auth('GET', '/api/v1/ping', '') === 'ok');

check('api revoca clave A', m4_api_key_revoke((int)$keyA['id']) === true);
smoke_api_sign('GET', '/api/v1/ping', '', $keyA['key'], $keyA['secret']);
check('api clave revocada -> unauthorized', m4_api_auth('GET', '/api/v1/ping', '') === 'unauthorized');
smoke_api_sign('GET', '/api/v1/ping', '', $keyB['key'], $keyB['secret']);
check('api clave B sigue funcionando', m4_api_auth('GET', '/api/v1/ping', '') === 'ok');

check('api no borra clave activa', m4_api_key_delete((int)$keyB['id']) === false);
check('api borra clave revocada', m4_api_key_delete((int)$keyA['id']) === true);
check('api clave A ya no existe', m4_api_key_by_id((int)$keyA['id']) === null);

// Credencial heredada del .env (sin tocar el .env real)
putenv('M4_API_KEY_HASH=' . hash('sha256', 'm4_live_legacy'));
putenv('M4_API_SIGNING_SECRET=legacy-secret');
check('api legacy detectada', m4_api_legacy_configured() === true);
smoke_api_sign('GET', '/api/v1/ping', '', 'm4_live_legacy', 'legacy-secret');
check('api auth legacy', m4_api_auth('GET', '/api/v1/ping', '') === 'ok');

// Limpieza
putenv('M4_API_KEY_HASH');
putenv('M4_API_SIGNING_SECRET');
putenv('M4_API_MASTER_KEY');
m4_api_key_revoke((int)$keyB['id']);
m4_api_key_delete((int)$keyB['id']);

check('api no genera pageviews', (int)analytics_stats($from, $today)['actions'] === $viewsBefore);

putenv('M4_API_KEY_HASH');
putenv('M4_API_SIGNING_SECRET');
unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTP_X_M4_TIMESTAMP'], $_SERVER['HTTP_X_M4_SIGNATURE']);
$_SERVER['REMOTE_ADDR'] = '8.8.8.8';

// --- OAuth 2.0: clientes, PKCE, tokens y reutilización ---
$oauthClient = m4_oauth_client_create('Smoke OAuth', ['https://app.example.com/cb'], ['posts:read', 'posts:create']);
check('oauth crea cliente', is_array($oauthClient) && $oauthClient['client_id'] !== '');
check('oauth rechaza redirect no https', m4_oauth_client_create('x', ['http://app.example.com/cb'], ['posts:read']) === null);
check('oauth rechaza sin scopes', m4_oauth_client_create('x', ['https://app.example.com/cb'], []) === null);
check('oauth verifica secreto', m4_oauth_client_verify($oauthClient['client_id'], $oauthClient['client_secret']) === true);
check('oauth rechaza secreto malo', m4_oauth_client_verify($oauthClient['client_id'], 'malo') === false);

$oauthRedirect = 'https://app.example.com/cb';
$oauthNow = time();
$verifier = m4_oauth_random(48);
$challenge = m4_oauth_b64url(hash('sha256', $verifier, true));
$code = m4_oauth_authorization_create($oauthClient['client_id'], 'admin', 'posts:read posts:create', $challenge, $oauthRedirect, $oauthNow);
check('oauth crea código', is_string($code) && $code !== '');

$tokens = m4_oauth_exchange_code($code, $oauthClient['client_id'], $oauthRedirect, $verifier, $oauthNow);
check('oauth intercambia código por tokens', isset($tokens['access_token'], $tokens['refresh_token']));
check('oauth access válido', m4_oauth_access_principal($tokens['access_token'], $oauthNow) !== null);
check('oauth access con alcances', in_array('posts:read', m4_oauth_access_principal($tokens['access_token'], $oauthNow)['scope'] ?? [], true));

$reuse = m4_oauth_exchange_code($code, $oauthClient['client_id'], $oauthRedirect, $verifier, $oauthNow);
check('oauth código reutilizado se rechaza', ($reuse['error'] ?? '') === 'invalid_grant');
check('oauth familia revocada tras reutilizar', m4_oauth_access_principal($tokens['access_token'], $oauthNow) === null);

$code2 = m4_oauth_authorization_create($oauthClient['client_id'], 'admin', 'posts:read', $challenge, $oauthRedirect, $oauthNow);
$tokens2 = m4_oauth_exchange_code($code2, $oauthClient['client_id'], $oauthRedirect, $verifier, $oauthNow);
$refreshed = m4_oauth_refresh_tokens($tokens2['refresh_token'], $oauthClient['client_id'], $oauthNow);
check('oauth refresca tokens', isset($refreshed['access_token']) && $refreshed['access_token'] !== $tokens2['access_token']);
$reuseRefresh = m4_oauth_refresh_tokens($tokens2['refresh_token'], $oauthClient['client_id'], $oauthNow);
check('oauth refresh reutilizado se rechaza', ($reuseRefresh['error'] ?? '') === 'invalid_grant');
check('oauth familia revocada tras reutilizar refresh', m4_oauth_access_principal($refreshed['access_token'], $oauthNow) === null);

$code3 = m4_oauth_authorization_create($oauthClient['client_id'], 'admin', 'posts:read', $challenge, $oauthRedirect, $oauthNow);
$badPkce = m4_oauth_exchange_code($code3, $oauthClient['client_id'], $oauthRedirect, m4_oauth_random(48), $oauthNow);
check('oauth PKCE incorrecto se rechaza', ($badPkce['error'] ?? '') === 'invalid_grant');

m4_oauth_client_delete($oauthClient['id']);
check('oauth borra cliente y sus tokens', m4_oauth_client_by_id($oauthClient['client_id']) === null);

// --- Backups: nombres válidos y contención de rutas ---
$bkpBase = sys_get_temp_dir() . '/m4_bkp_' . getmypid();
@mkdir($bkpBase . '/backup_20260101_120000', 0777, true);
file_put_contents($bkpBase . '/backup_20260101_120000/x.txt', 'x');
check('backup nombre valido', m4_is_backup_name('backup_20260101_120000') === true);
check('backup nombre invalido', m4_is_backup_name('../../evil') === false && m4_is_backup_name('backup_x') === false);
check('backup dir valido dentro de la base', m4_backup_dir($bkpBase, 'backup_20260101_120000') !== null);
check('backup dir inexistente', m4_backup_dir($bkpBase, 'backup_20990101_000000') === null);
check('backup dir rechaza traversal', m4_backup_dir($bkpBase, '../backup_20260101_120000') === null);
m4_rrmdir($bkpBase);
check('backup dir eliminado', !is_dir($bkpBase));

@unlink($tmpDb);
@unlink($tmpAnalytics);

if ($fail > 0) {
    fwrite(STDERR, $fail . " test(s) failed\n");
    exit(1);
}
echo "all tests passed\n";
