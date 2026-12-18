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
    echo "PASS $count isolated transport guard cases\n";
}
