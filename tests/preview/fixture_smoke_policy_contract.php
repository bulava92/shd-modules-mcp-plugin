<?php
declare(strict_types=1);
use App\Services\Mcp\PreviewFixtureSmokePolicy;
require __DIR__.'/../../backend/host/Services/Mcp/PreviewFixtureSmokePolicy.php';
$count=0;
$check=static function(bool $expected, bool $actual, string $case) use (&$count): void {
    ++$count;
    if ($expected !== $actual) throw new RuntimeException('Fixture-only smoke policy failed: '.$case);
};
$gen=str_repeat('f',32);
$f=['name'=>'mcp904-synthetic','organization_id'=>20,'actor_id'=>30,'project_id'=>40,
    'project_code'=>'mcp904-smoke-'.$gen,'generation'=>$gen];
$p=PreviewFixtureSmokePolicy::fromTrustedFixture($f);
$check(true,$p!==null,'fixed fixture');
foreach (['organization_id'=>1,'actor_id'=>1,'project_id'=>0,'name'=>'other-preview','project_code'=>'real-project',
    'generation'=>str_repeat('x',32)] as $k=>$v) {
    $check(false,PreviewFixtureSmokePolicy::fromTrustedFixture(array_replace($f,[$k=>$v]))!==null,'fixture '.$k);
}
$check(false,PreviewFixtureSmokePolicy::fromTrustedFixture($f+['scope'=>'write'])!==null,'unknown fixture key');
$proof=$f+['project_organization_id'=>20,'project_code_match_count'=>1,
    'actor_fixture_origin_verified'=>true,'project_fixture_origin_verified'=>true];
$check(true,$p->matchesPrivateRows($proof),'genuine synthetic private rows');
foreach (['project_code_match_count'=>2,'project_organization_id'=>91,
    'project_fixture_origin_verified'=>false,'actor_fixture_origin_verified'=>false] as $k=>$v) {
    $check(false,$p->matchesPrivateRows(array_replace($proof,[$k=>$v])),'row '.$k);
}
$b='mcpps_'.str_repeat('E',43);
$row=['access_token_hash'=>hash('sha256',$b),'expires_at'=>1120,'client_id'=>$p->clientId(),'resource'=>$p->resource(),
    'scope'=>PreviewFixtureSmokePolicy::SCOPE,'revoked_at'=>null,'refresh_token_hash'=>null,'actor_id'=>30,'organization_id'=>20];
$check(true,$p->matchesLease($b,$row,1000,true),'exact active read lease');
$check(false,$p->matchesLease($b,$row,1000,false),'closed generation');
$check(false,$p->matchesLease($b,$row,1120,true),'expired at boundary');
$check(false,$p->matchesLease('mcppv_'.str_repeat('E',43),$row,1000,true),'catalog token never becomes smoke token');
foreach (['resource'=>'https://dev-pm.shd.guru/mcp','actor_id'=>31,'organization_id'=>21,'expires_at'=>1121,'revoked_at'=>1090,
    'scope'=>'mcp shd_mcp_read shd_mcp_write','client_id'=>'shd-dev-preview-catalog:'.$gen,'refresh_token_hash'=>str_repeat('a',64),
    'access_token_hash'=>str_repeat('a',64)] as $k=>$v) {
    $check(false,$p->matchesLease($b,array_replace($row,[$k=>$v]),1000,true),'lease '.$k);
}
$call=static fn(string $name,array $args): string=>json_encode(
    ['jsonrpc'=>'2.0','id'=>4,'method'=>'tools/call','params'=>['name'=>$name,'arguments'=>$args]],
    JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR
);
$ctx=['origin'=>'https://mcp904-synthetic.preview.shd.guru','path'=>'/mcp','method'=>'POST','route'=>'mcp.endpoint',
    'query'=>'','organizationHeader'=>null,'environment'=>'preview','generation'=>$gen,'isolated'=>true];
$admit=static fn(string $body,array $override=[]):bool=>$p->permits($body,...array_replace($ctx,$override));
$proj=$call('shd_get_project',['project_code'=>$f['project_code']]);
$note=$call('shd_list_note_quick_notes',['project_code'=>$f['project_code'],'module'=>'notes']);
$check(true,$admit($proj),'exact project read');
$check(false,$admit($note),'Notes belongs to a different canonical audience and is out of scope');
$check(true,$admit('{"jsonrpc":"2.0","method":"notifications/initialized"}'),'protocol acknowledgement');
$check(true,$admit('{"jsonrpc":"2.0","method":"initialize","id":1,"params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"shd-preview-fixture-smoke","version":"1"}}}'),'protocol handshake');
foreach (['origin'=>'https://dev-pm.shd.guru','path'=>'/notes/mcp','method'=>'GET','route'=>'mcp.module',
    'query'=>'organization_id=20','organizationHeader'=>'20','environment'=>'production','generation'=>str_repeat('a',32),'isolated'=>false] as $k=>$v) {
    $check(false,$admit($proj,[$k=>$v]),'request '.$k);
}
foreach ([
    $call('shd_get_project',['project_code'=>'some-other-project']),$call('shd_get_project',['project_code'=>['invalid type']]),
    $call('shd_get_project',['project_code'=>$f['project_code'],'include_secret'=>false]),
    $call('shd_list_note_quick_notes',['project_code'=>$f['project_code']]),
    $call('shd_list_note_quick_notes',['project_code'=>$f['project_code'],'module'=>'airbase']),
    $call('shd_list_note_quick_notes',['project_code'=>$f['project_code'],'module'=>'notes','base_public_id'=>'dummy']),
    $call('shd_list_note_quick_notes',['project_code'=>$f['project_code'],'module'=>[]]),
    $call('shd_list_projects',['q'=>$f['project_code']]),
    $call('shd_delete_note_quick_note',['project_code'=>$f['project_code'],'module'=>'notes']),
    '{"jsonrpc":"2.0","id":1,"method":"resources/read","params":{}}',
    '['.$proj.','.$note.']', str_replace('"id":4','"id":3,"id":4',$proj),
    str_replace('"project_code":','"project_code":"wrong","project_code":',$proj),
    " ".$proj, str_repeat(' ',2049).$proj,
] as $i=>$request) {
    $check(false,$admit($request),'ordinary rejection '.$i);
}
require __DIR__.'/../../backend/host/Services/Mcp/PreviewFixtureSmokeRuntime.php';
$runtime = \App\Services\Mcp\PreviewFixtureSmokeRuntime::class;
$run=['uid'=>0,'mode'=>0040755]; $ingress=['uid'=>0,'mode'=>0043775]; $file=['uid'=>0,'mode'=>0100644];
$check(true,$runtime::manifestPathTrusted($run,$ingress,$file),'root sticky manifest');
foreach ([false,['uid'=>1000,'mode'=>0100644],['uid'=>0,'mode'=>0100664],['uid'=>0,'mode'=>0120644]] as $bad) {
    $check(false,$runtime::manifestPathTrusted($run,$ingress,$bad),'invalid manifest ownership or type');
}
$check(false,$runtime::manifestPathTrusted($run,['uid'=>0,'mode'=>0042775],$file),'sticky flag required');
$private='mcp904-synthetic-'.$gen;
$mysql=['driver'=>'mysql','host'=>'localhost','database'=>'preview','username'=>'preview_owner','unix_socket'=>'/var/lib/mysql/'.$private.'/mysql.sock'];
$check(true,$runtime::safeDatabaseConfig($f,$mysql),'exact private Projects database connection');
foreach (['url'=>'mysql://shared-db','database'=>'laravel','unix_socket'=>'/run/mysqld/mysqld.sock','host'=>'shared','read'=>[],'write'=>[]] as $key=>$bad) {
    $check(false,$runtime::safeDatabaseConfig($f,array_replace($mysql,[$key=>$bad])),'deny shared MySQL '.$key);
}
echo 'PASS '.$count." fixture-bound smoke policy cases (offline; no HTTP, DB or transport wiring)\n";
