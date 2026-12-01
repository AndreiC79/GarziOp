<?php
declare(strict_types=1);

function mcpBase(): string
{
    global $config;
    $url = rtrim((string)($config['mcp']['public_url'] ?? ''), '/');
    if ($url === '') {
        $host = (string)($_SERVER['HTTP_HOST'] ?? '');
        if (!preg_match('/^(localhost|127\.0\.0\.1)(:\d+)?$/D', $host)) {
            throw new RuntimeException('Configureaza mcp.public_url cu adresa HTTPS canonica a directorului public.');
        }
        $url = 'http://' . $host . rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
    }
    if (!filter_var($url, FILTER_VALIDATE_URL) || (!str_starts_with($url, 'https://') && !preg_match('~^http://(localhost|127\.0\.0\.1)(:\d+)?/~', $url))) {
        throw new RuntimeException('Adresa MCP trebuie sa fie HTTPS (HTTP permis numai pe localhost).');
    }
    return $url;
}

function mcpJson(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// Exclusive lock makes authorization-code consumption and refresh rotation single use.
function mcpStore(callable $action): mixed
{
    $dir = PROJECT_ROOT . '/storage/security';
    if (!is_dir($dir) && !mkdir($dir, 0700, true)) throw new RuntimeException('OAuth storage unavailable');
    $file = fopen($dir . '/mcp-oauth.json', 'c+');
    if (!$file || !flock($file, LOCK_EX)) throw new RuntimeException('OAuth storage unavailable');
    try {
        $raw = stream_get_contents($file);
        $store = $raw === '' ? [] : json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        foreach (['codes', 'refresh', 'access'] as $group) {
            foreach ($store[$group] ?? [] as $key => $record) {
                if (($record['expires'] ?? 0) < time()) unset($store[$group][$key]);
            }
        }
        $result = $action($store);
        $json = json_encode($store, JSON_THROW_ON_ERROR);
        rewind($file);
        if (!ftruncate($file, 0) || fwrite($file, $json) !== strlen($json)) throw new RuntimeException('OAuth storage write failed');
        fflush($file);
        return $result;
    } finally { flock($file, LOCK_UN); fclose($file); }
}

function mcpPermissions(PDO $db, int $userId, string $scope): array
{
    $stmt = $db->prepare('SELECT api_access_level,status,must_change_password FROM users WHERE id=?');
    $stmt->execute([$userId]); $user = $stmt->fetch();
    if (!$user || $user['status'] !== 'active' || $user['must_change_password'] || $user['api_access_level'] === 'none') return [];
    $allowed = Auth::permissions($db, $userId);
    $read = ['guards.view', 'progop.view'];
    if ($scope === 'read' || $user['api_access_level'] === 'read') return array_values(array_intersect($allowed, $read));
    if ($user['api_access_level'] === 'schedule') return array_values(array_intersect($allowed, [...$read, 'progop.create', 'progop.edit_own']));
    return $allowed;
}

function mcpIssue(PDO $db, array &$store, array $grant): array
{
    unset($grant['expires']);
    $permissions = mcpPermissions($db, $grant['user_id'], $grant['scope']);
    if (!$permissions) throw new DomainException('Accesul API al contului este dezactivat.');
    $access = 'mcp_' . bin2hex(random_bytes(32));
    $refresh = bin2hex(random_bytes(48));
    $expires = time() + 3600;
    $stmt = $db->prepare('INSERT INTO api_tokens(user_id,name,token_prefix,token_hash,permissions,expires_at,created_by) VALUES(?,?,?,?,?,?,?)');
    $stmt->execute([$grant['user_id'], 'MCP ' . substr($grant['client_id'],0,24), substr($access,0,18), hash('sha256',$access), json_encode($permissions), date('Y-m-d H:i:s',$expires), $grant['user_id']]);
    $grant['token_id'] = (int)$db->lastInsertId();
    $store['access'][hash('sha256',$access)] = $grant + ['expires'=>$expires];
    $store['refresh'][hash('sha256',$refresh)] = $grant + ['expires'=>time()+30*86400];
    return ['access_token'=>$access,'token_type'=>'Bearer','expires_in'=>3600,'refresh_token'=>$refresh,'scope'=>$grant['scope'] . (!empty($grant['offline_access']) ? ' offline_access' : '')];
}
