<?php
namespace App\Http\Controllers { class Controller {} }
namespace App\Http\Controllers\Api {
    trait McpHttpAccessAuthorization {}
    trait McpProjectScopeAuthorization {}
    trait McpResourcesPromptsActions {}
    trait McpToolsExecutionActions {}
}
namespace Illuminate\Http {
    class Request {
        public string $host='https://mcp904-synthetic.preview.shd.guru';
        public string $path='/mcp';
        public string $routeName='mcp.endpoint';
        public string $method='POST';
        public bool $json=true;
        public ?string $query=null;
        public string $body='{"jsonrpc":"2.0","method":"tools/list","id":1}';
        function getSchemeAndHttpHost() { return $this->host; }
        function getPathInfo() { return $this->path; }
        function routeIs($n) { return $n === $this->routeName; }
        function isMethod($m) { return $m === $this->method; }
        function isJson() { return $this->json; }
        function getQueryString() { return $this->query; }
        function getContent() { return $this->body; }
    }
}
namespace {
    $cfg=['app.env'=>'preview','app.url'=>'https://mcp904-synthetic.preview.shd.guru'];
    function config($key,$default=null) { global $cfg; return $cfg[$key]??$default; }
    require __DIR__.'/../../backend/host/Http/Controllers/Api/McpHttpController.php';
    $controller = new \App\Http\Controllers\Api\McpHttpController();
    $method = (new \ReflectionClass($controller))->getMethod('previewCatalogRequestAllowed');
    $base=new \Illuminate\Http\Request();
    $token='mcppv_'.str_repeat('x',43);
    $generation=str_repeat('a',32);
    putenv('SHD_PREVIEW_ISOLATED=1');
    putenv('SHD_PREVIEW_HEADLESS_GENERATION='.$generation);
    $count=0;
    $test=function(string $label,bool $expected,$request=null,$bearer=null,$module='',bool $identity=false) use ($method,$controller,$base,$token,&$count) {
        $actual=$method->invoke($controller,$request??clone $base,$bearer??$token,$module,$identity);
        if ($actual!==$expected) { fwrite(STDERR,"FAIL $label\n"); exit(1); }
        $count++;
    };
    foreach(['initialize','notifications/initialized','tools/list'] as $action) {
        $req=clone $base;$req->body=json_encode(['jsonrpc'=>'2.0','id'=>1,'method'=>$action]);$test($action,true,$req);
    }
    foreach(['tools/call','resources/list','resources/read','prompts/list','ping'] as $action) {
        $req=clone $base;$req->body=json_encode(['jsonrpc'=>'2.0','id'=>1,'method'=>$action]);$test($action,false,$req);
    }
    foreach ([
      ['host','https://other.preview.shd.guru'],['host','http://mcp904-synthetic.preview.shd.guru'],
      ['host','https://mcp904-synthetic.preview.shd.guru:444'],['path','/mcp/notes'],
      ['routeName','mcp.module'],['method','GET'],['json',false],['query','token=secret']
    ] as [$property,$value]) {
      $req=clone $base;$req->$property=$value;$test("wrong $property",false,$req);
    }
    foreach(['[{"jsonrpc":"2.0","method":"tools/list"}]', '{}','{"jsonrpc":"1.0","method":"tools/list"}','null'] as $body) {
      $req=clone $base;$req->body=$body;$test('bad payload',false,$req);
    }
    $test('truncated token',false,null,'mcppv_x');
    $test('invalid char',false,null,'mcppv_'.str_repeat('x',42).'.');
    $test('module',false,null,null,'notes');
    $test('maintenance',false,null,null,'',true);
    putenv('SHD_PREVIEW_ISOLATED=0');$test('not isolated',false);putenv('SHD_PREVIEW_ISOLATED=1');
    putenv('SHD_PREVIEW_HEADLESS_GENERATION=invalid');$test('bad generation',false);putenv('SHD_PREVIEW_HEADLESS_GENERATION='.$generation);
    $cfg['app.env']='production';$test('production',false);$cfg['app.env']='preview';
    $cfg['app.url']='https://dev-pm.shd.guru';$test('ordinary DEV host',false);
    $cfg['app.url']='https://mcp904-synthetic.preview.shd.guru/';
    $test('trailing slash fails closed',false);
    $klass = new \ReflectionClass($controller);
    $trust = $klass->getMethod('previewCatalogStatePathTrusted');
    $reply = $klass->getMethod('previewCatalogStateReplyActive');
    $live = $klass->getMethod('previewCatalogStateActive');
    $check = static function (string $label, bool $actual, bool $expected) use (&$count): void {
        if ($actual !== $expected) { fwrite(STDERR, "FAIL $label\n"); exit(1); }
        $count++;
    };
    $run = ['uid'=>0,'mode'=>0040755];
    $ingress = ['uid'=>0,'mode'=>0043775];
    $socket = ['uid'=>0,'mode'=>0140660];
    foreach ([
        ['root socket and sticky ingress', $run, $ingress, $socket, true],
        ['missing socket', $run, $ingress, false, false],
        ['missing ingress', $run, false, $socket, false],
        ['untrusted run', ['uid'=>1000,'mode'=>0040755], $ingress, $socket, false],
        ['group writable run', ['uid'=>0,'mode'=>0040775], $ingress, $socket, false],
        ['current ingress without sticky bit', $run, ['uid'=>0,'mode'=>0042775], $socket, false],
        ['world writable ingress', $run, ['uid'=>0,'mode'=>0043777], $socket, false],
        ['non-root ingress', $run, ['uid'=>1000,'mode'=>0043775], $socket, false],
        ['non-root socket', $run, $ingress, ['uid'=>1000,'mode'=>0140660], false],
        ['world writable socket', $run, $ingress, ['uid'=>0,'mode'=>0140662], false],
        ['socket symlink', $run, $ingress, ['uid'=>0,'mode'=>0120777], false],
        ['regular file', $run, $ingress, ['uid'=>0,'mode'=>0100644], false],
    ] as [$label, $runInfo, $ingressInfo, $socketInfo, $expected]) {
        $check($label, $trust->invoke($controller, $runInfo, $ingressInfo, $socketInfo), $expected);
    }
    foreach ([
        ["{\"active\":true}\n", true], ["{\"active\":false}\n", false],
        ['{"active":true}', false], ["not-json\n", false], ["{\"active\":1}\n", false],
        ["{\"active\":true}\n{\"active\":false}\n", false], ['', false],
    ] as [$frame,$expected]) {
        $check('reply framing', $reply->invoke($controller, $frame), $expected);
    }
    if (getenv('SHD_PREVIEW_CONTRACT_MISSING_RUN') === '1') {
        $check('live probe with absent private socket', $live->invoke($controller, $generation), false);
    }
    require __DIR__.'/../../backend/host/Services/Mcp/PreviewFixtureSmokePolicy.php';
    require __DIR__.'/../../backend/host/Services/Mcp/PreviewFixtureSmokeRuntime.php';
    $reserved = $klass->getMethod('isValidPreviewFixtureSmokeToken');
    $check('reserved fixture bearer no manifest', $reserved->invoke($controller,'mcpps_'.str_repeat('S',43),'',false), false);
    $check('reserved fixture bearer not a channel', $reserved->invoke($controller,'mcpps_'.str_repeat('S',43),'notes',false), false);
    $check('reserved fixture bearer not maintenance identity', $reserved->invoke($controller,'mcpps_'.str_repeat('S',43),'',true), false);
    $fixture = getenv('SHD_PREVIEW_CONTRACT_SOCKET_EXPECT');
    if (in_array($fixture, ['0', '1'], true)) {
        $mode = getenv('SHD_PREVIEW_CONTRACT_SOCKET_KIND');
        $status = $mode === 'fixture'
            ? $klass->getMethod('previewLeaseStateActive')->invoke($controller, $generation, true)
            : $live->invoke($controller, $generation);
        $check('live isolated fixture IPC', $status, $fixture === '1');
    }
    echo "PASS $count isolated transport guard cases\n";
}
