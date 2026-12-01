<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require PROJECT_ROOT.'/app/McpOAuth.php';
define('INTERN_MCP_REQUEST', true);
try { $base=mcpBase(); } catch (Throwable) { mcpJson(['error'=>'MCP public_url not configured'],503); }
$auth=(string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
$token=preg_match('/^Bearer (\S+)$/i',$auth,$match) ? $match[1] : '';
$grant=mcpStore(fn(&$store)=>$store['access'][hash('sha256',$token)] ?? null);
if (!$grant || $grant['resource']!==$base.'/mcp.php') {
    header('WWW-Authenticate: Bearer resource_metadata="'.$base.'/mcp-oauth.php?action=resource"');
    mcpJson(['error'=>'authentication_required'],401);
}
if (isset($_SERVER['HTTP_ORIGIN'])) {
    $origin=parse_url($base,PHP_URL_SCHEME).'://'.parse_url($base,PHP_URL_HOST).(parse_url($base,PHP_URL_PORT)?':'.parse_url($base,PHP_URL_PORT):'');
    if ($_SERVER['HTTP_ORIGIN']!==$origin) mcpJson(['error'=>'origin_not_allowed'],403);
}
require_once __DIR__.'/api/_bootstrap.php';
$apiPermissions=array_values(array_intersect($apiPermissions,mcpPermissions($db,(int)$apiUser['id'],$grant['scope'])));
if (!$apiPermissions) apiError('Acces MCP dezactivat.',403);
if ($_SERVER['REQUEST_METHOD']!=='POST') { header('Allow: POST'); mcpJson(['error'=>'method_not_allowed'],405); }
$raw=file_get_contents('php://input');
if (strlen($raw)>65536) mcpJson(['error'=>'request_too_large'],413);
$request=json_decode($raw,true);
if (!is_array($request) || ($request['jsonrpc'] ?? '')!=='2.0' || !is_string($request['method'] ?? null)) mcpJson(['jsonrpc'=>'2.0','id'=>null,'error'=>['code'=>-32600,'message'=>'Invalid request']],400);
$id=$request['id'] ?? null;
if (!array_key_exists('id',$request)) { http_response_code(202); exit; }
function mcpReply(array $result): never { global $id; mcpJson(['jsonrpc'=>'2.0','id'=>$id,'result'=>$result]); }
function mcpFault(int $code,string $message): never { global $id; mcpJson(['jsonrpc'=>'2.0','id'=>$id,'error'=>['code'=>$code,'message'=>$message]]); }
if ($request['method']==='initialize') mcpReply(['protocolVersion'=>'2025-03-26','capabilities'=>['tools'=>['listChanged'=>false]],'serverInfo'=>['name'=>'Intern Maternitatea Giulesti','version'=>'7.14.0'],'instructions'=>'Respecta regulile platformei. Foloseste identificatori din lista. Confirma cu utilizatorul datele pacientei si modificarile inainte de scriere.']);
if ($request['method']==='ping') mcpReply([]);
$string=['type'=>'string']; $integer=['type'=>'integer'];
$range=['date_from'=>$string,'date_to'=>$string];
$tools=[];
$add=function(string $name,string $description,array $properties,array $required,array $permissions,string $endpoint,string $action,bool $write=false) use (&$tools) {
    $tools[$name]=['definition'=>['name'=>$name,'description'=>$description,'inputSchema'=>['type'=>'object','properties'=>(object)$properties,'required'=>$required,'additionalProperties'=>false],
        'annotations'=>['readOnlyHint'=>!$write,'destructiveHint'=>$write,'openWorldHint'=>false]],'permissions'=>$permissions,'endpoint'=>$endpoint,'action'=>$action,'write'=>$write];
};
$add('context','Cont, drepturi, medici si tipuri de operatii.',[],[],['progop.view'],'assistant','capabilities');
$add('guards','Lista garzilor in interval (maxim 366 zile).',$range+['person_id'=>$integer,'specialty'=>$string],['date_from','date_to'],['guards.view'],'assistant','guards');
$add('schedule','Toate operatiile: diagnostice, medici, EXTRA, stare si sali.',$range,['date_from','date_to'],['progop.view'],'assistant','schedule');
$add('best_guard_days','Zilele de garda ordonate dupa numarul operatiilor.',$range+['person_id'=>$integer],['date_from','date_to'],['guards.view','progop.view'],'assistant','best_guard_days');
$add('add_booking','Adauga o programare OG pentru repartizare. EXTRA urmeaza aprobarea curenta.',
    ['date'=>$string,'patientName'=>$string,'doctorId'=>$integer,'operationType'=>$string,'diagnostic'=>$string,'customNotes'=>$string,'after14Confirmed'=>['type'=>'boolean']],
    ['date','patientName','doctorId','operationType'],['progop.create'],'progop-legacy','addSurgeryRequest',true);
$add('move_operation','Muta o operatie existenta in alta zi/sala, respectand drepturile.',
    ['interventionId'=>$integer,'toDate'=>$string,'toRoom'=>$string,'position'=>$integer],['interventionId','toDate','toRoom'],['progop.edit_own'],'progop-legacy','moveIntervention',true);
$add('delete_operation','Sterge logic o operatie, cu jurnalizare.',['interventionId'=>$integer],['interventionId'],['progop.edit_own'],'progop-legacy','deleteIntervention',true);
foreach ($tools as $name=>$tool) {
    $required=$tool['permissions'];
    if ($tool['write'] && in_array('progop.manage_all',$apiPermissions,true)) $required=[];
    if (array_diff($required,$apiPermissions) || ($tool['write'] && $grant['scope']!=='write')) unset($tools[$name]);
}
if ($request['method']==='tools/list') mcpReply(['tools'=>array_values(array_column($tools,'definition'))]);
if ($request['method']!=='tools/call') mcpFault(-32601,'Method not found');
$params=$request['params'] ?? []; $tool=$tools[$params['name'] ?? ''] ?? null;
if (!$tool) mcpFault(-32602,'Unknown or unauthorized tool');
$args=$params['arguments'] ?? [];
if (!is_array($args)) mcpFault(-32602,'Arguments must be an object');
$schema=$tool['definition']['inputSchema'];
if (array_diff($schema['required'],array_keys($args)) || array_diff(array_keys($args),array_keys((array)$schema['properties']))) mcpFault(-32602,'Missing or unexpected argument');
foreach ($args as $key=>$value) {
    $property=((array)$schema['properties'])[$key]; $type=$property['type'];
    if (($type==='string' && !is_string($value)) || ($type==='integer' && !is_int($value)) || ($type==='boolean' && !is_bool($value))) mcpFault(-32602,'Invalid argument type: '.$key);
}
$_GET=$tool['write'] ? [] : ['action'=>$tool['action']]+$args;
$_SERVER['REQUEST_METHOD']=$tool['write']?'POST':'GET';
$GLOBALS['mcpInput']=['action'=>$tool['action']]+$args;
if ($tool['action']==='addSurgeryRequest') $GLOBALS['mcpInput']=['action'=>$tool['action'],'date'=>$args['date'],'intervention'=>$args];
// Reuse existing endpoint validation, permissions, notifications and audit writes.
ob_start(function(string $output) use ($id): string {
    $result=json_decode($output,true);
    $failed=!is_array($result) || !($result['ok'] ?? $result['success'] ?? false);
    if (!is_array($result)) $result=['message'=>'Operatiunea nu a putut fi finalizata.'];
    http_response_code(200);
    return json_encode(['jsonrpc'=>'2.0','id'=>$id,'result'=>['content'=>[['type'=>'text','text'=>json_encode($result,JSON_UNESCAPED_UNICODE)]],'isError'=>$failed]],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
});
require __DIR__.'/api/'.$tool['endpoint'].'.php';
