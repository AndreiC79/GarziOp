<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
require PROJECT_ROOT . '/app/McpOAuth.php';
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
try {
    $base = mcpBase();
    $resource = $base . '/mcp.php';
    $action = (string)($_GET['action'] ?? 'metadata');
    if ($action === 'metadata') mcpJson([
        'issuer'=>$base,'authorization_endpoint'=>$base.'/mcp-oauth.php?action=authorize',
        'token_endpoint'=>$base.'/mcp-oauth.php?action=token','registration_endpoint'=>$base.'/mcp-oauth.php?action=register',
        'response_types_supported'=>['code'],'grant_types_supported'=>['authorization_code','refresh_token'],
        'code_challenge_methods_supported'=>['S256'],'token_endpoint_auth_methods_supported'=>['none'],
        'scopes_supported'=>['read','write','offline_access']
    ]);
    if ($action === 'resource') mcpJson(['resource'=>$resource,'authorization_servers'=>[$base],'scopes_supported'=>['read','write'],'bearer_methods_supported'=>['header']]);
    if ($action === 'register') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') mcpJson(['error'=>'invalid_request'],405);
        $input = json_decode(file_get_contents('php://input'),true);
        $uris = $input['redirect_uris'] ?? [];
        if (!is_array($uris) || !$uris || count($uris)>8) throw new DomainException('redirect_uris invalid');
        foreach ($uris as $uri) {
            if (!is_string($uri) || strlen($uri)>2048 || !filter_var($uri,FILTER_VALIDATE_URL) || parse_url($uri,PHP_URL_FRAGMENT) !== null || parse_url($uri,PHP_URL_USER) !== null
                || (!str_starts_with($uri,'https://') && !preg_match('~^http://(localhost|127\.0\.0\.1)(:\d+)?/~',$uri))) throw new DomainException('redirect_uri invalid');
        }
        $client = ['client_id'=>bin2hex(random_bytes(24)), 'client_name'=>substr((string)($input['client_name'] ?? 'Aplicatie AI'),0,100), 'redirect_uris'=>array_values($uris),'token_endpoint_auth_method'=>'none'];
        mcpStore(function (&$store) use ($client) {
            if (count($store['clients'] ?? [])>=2000) throw new DomainException('Registration capacity reached');
            $store['clients'][$client['client_id']] = $client;
        });
        mcpJson($client,201);
    }
    $db = Database::connect($config['database']);
    if ($action === 'token') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') mcpJson(['error'=>'invalid_request'],405);
        $result = mcpStore(function (&$store) use ($db,$resource) {
            $clientId = (string)($_POST['client_id'] ?? '');
            if (!isset($store['clients'][$clientId])) throw new DomainException('invalid_client');
            if (isset($_POST['resource']) && $_POST['resource'] !== $resource) throw new DomainException('invalid_target');
            if (($_POST['grant_type'] ?? '') === 'authorization_code') {
                $key = hash('sha256',(string)($_POST['code'] ?? ''));
                $grant = $store['codes'][$key] ?? null;
                $verifier = (string)($_POST['code_verifier'] ?? '');
                $challenge = rtrim(strtr(base64_encode(hash('sha256',$verifier,true)),'+/','-_'),'=');
                if (!$grant || $grant['client_id'] !== $clientId || $grant['redirect_uri'] !== ($_POST['redirect_uri'] ?? '')
                    || !preg_match('/^[A-Za-z0-9._~-]{43,128}$/D',$verifier) || !hash_equals($grant['challenge'],$challenge)) throw new DomainException('invalid_grant');
                $result = mcpIssue($db,$store,$grant);
                unset($store['codes'][$key]);
                return $result;
            }
            if (($_POST['grant_type'] ?? '') === 'refresh_token') {
                $key = hash('sha256',(string)($_POST['refresh_token'] ?? ''));
                $grant = $store['refresh'][$key] ?? null;
                if (!$grant || $grant['client_id'] !== $clientId) throw new DomainException('invalid_grant');
                $stmt=$db->prepare('SELECT revoked_at FROM api_tokens WHERE id=?'); $stmt->execute([$grant['token_id']]); $row=$stmt->fetch();
                if (!$row || $row['revoked_at'] !== null) throw new DomainException('invalid_grant');
                $result=mcpIssue($db,$store,$grant);
                $db->prepare('UPDATE api_tokens SET revoked_at=NOW() WHERE id=?')->execute([$grant['token_id']]);
                unset($store['refresh'][$key]);
                return $result;
            }
            throw new DomainException('unsupported_grant_type');
        });
        mcpJson($result);
    }
    if ($action !== 'authorize') mcpJson(['error'=>'not_found'],404);
    $error = '';
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $grant = ['client_id'=>(string)($_GET['client_id'] ?? ''),'redirect_uri'=>(string)($_GET['redirect_uri'] ?? ''),
            'challenge'=>(string)($_GET['code_challenge'] ?? ''),'state'=>(string)($_GET['state'] ?? ''),'scope'=>(string)($_GET['scope'] ?? 'read'),'resource'=>$resource];
        $client=mcpStore(fn(&$store)=>$store['clients'][$grant['client_id']] ?? null);
        $requestedScopes = array_values(array_filter(explode(' ', trim($grant['scope']))));
        if (!$client || !in_array($grant['redirect_uri'],$client['redirect_uris'],true) || ($_GET['response_type'] ?? '') !== 'code'
            || ($_GET['code_challenge_method'] ?? '') !== 'S256' || !preg_match('/^[A-Za-z0-9_-]{43}$/D',$grant['challenge'])
            || !$requestedScopes || array_diff($requestedScopes,['read','write','offline_access']) || ($_GET['resource'] ?? $resource) !== $resource) throw new DomainException('Cerere de autorizare invalida.');
        $grant['offline_access'] = in_array('offline_access', $requestedScopes, true);
        $grant['scope'] = in_array('write', $requestedScopes, true) ? 'write' : 'read';
        $flow = bin2hex(random_bytes(24));
        $_SESSION['mcp_flows'][$flow] = ['grant'=>$grant,'client'=>$client,'expires'=>time()+600];
    } else {
        verify_csrf();
        $flow=(string)($_POST['flow'] ?? '');
    }
    $pending=$_SESSION['mcp_flows'][$flow] ?? null;
    if (!$pending || $pending['expires']<time()) throw new DomainException('Autorizarea a expirat. Reincepe conectarea.');
    $grant=$pending['grant']; $client=$pending['client'];
    $user=Auth::user($db);
    if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['login'])) {
        if (Auth::attempt($db,(string)($_POST['username'] ?? ''),(string)($_POST['password'] ?? ''))) $user=Auth::user($db);
        else $error='Date incorecte sau cont blocat temporar.';
    }
    $permissions=$user ? mcpPermissions($db,(int)$user['id'],$grant['scope']) : [];
    if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['decision'])) {
        if ($_POST['decision']==='allow') {
            if (!$user || !$permissions) throw new DomainException('Acces MCP neactivat sau parola temporara. Contacteaza administratorul.');
            $code=bin2hex(random_bytes(32)); $grant['user_id']=(int)$user['id'];
            mcpStore(function (&$store) use ($grant,$code) { $store['codes'][hash('sha256',$code)]=$grant+['expires'=>time()+120]; });
            $params=['code'=>$code,'state'=>$grant['state'],'iss'=>$base];
            $db->prepare('INSERT INTO audit_logs(user_id,action,entity_type,after_data) VALUES(?,"mcp.authorized","oauth",?)')->execute([$user['id'],json_encode(['client'=>$client['client_name'],'scope'=>$grant['scope']])]);
        } else $params=['error'=>'access_denied','state'=>$grant['state']];
        unset($_SESSION['mcp_flows'][$flow]);
        header('Location: '.$grant['redirect_uri'].(str_contains($grant['redirect_uri'],'?')?'&':'?').http_build_query($params)); exit;
    }
} catch (DomainException $e) { mcpJson(['error'=>'invalid_request','error_description'=>$e->getMessage()],400); }
catch (Throwable $e) { error_log('MCP OAuth: '.$e->getMessage()); mcpJson(['error'=>'server_error','error_description'=>'Configurarea MCP nu este disponibila.'],503); }
?>
<!doctype html><html lang="ro"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Conectare AI securizata</title>
<link rel="stylesheet" href="assets/app.css"><body><main style="max-width:560px;margin:6vh auto;padding:24px;background:white;border-radius:20px">
<h1>Conecteaza aplicatia AI</h1><p>Aplicatie: <strong><?= e($client['client_name']) ?></strong></p><p>Destinatie: <?= e(parse_url($grant['redirect_uri'],PHP_URL_HOST)) ?></p>
<p>Acces solicitat: <?= $grant['scope']==='write'?'citire si modificare, in limitele drepturilor contului':'numai citire' ?>. Actiunile sunt jurnalizate.</p>
<?php if ($error): ?><p role="alert"><?= e($error) ?></p><?php endif ?>
<form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="flow" value="<?= e($flow) ?>">
<?php if (!$user): ?><label>Utilizator<input name="username" autocomplete="username" required></label><label>Parola<input name="password" type="password" autocomplete="current-password" required></label><button name="login" value="1">Autentificare</button>
<?php else: ?><p>Cont: <strong><?= e($user['username']) ?></strong></p>
<?php if (!$permissions): ?><p>Accesul MCP trebuie activat din Administrare. Parola temporara trebuie schimbata in platforma.</p><?php endif ?>
<button name="decision" value="allow" <?= !$permissions?'disabled':'' ?>>Permite conectarea</button><button name="decision" value="deny">Refuza</button><?php endif ?>
</form><p>Conexiunea poate fi revocata din Administrare, lista tokenurilor MCP.</p></main></body></html>
