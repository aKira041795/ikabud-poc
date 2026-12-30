<?php

declare(strict_types=1);

/** Zero-dependency scaffold generator used by `ikabud make:polyglot`. */
final class PolyglotScaffold
{
    /** @return array{path:string,id:string,port:int,files:list<string>,start:string,smoke:string} */
    public static function create(string $name, string $language, ?string $portValue = null): array
    {
        $id = strtolower((string) preg_replace('/[^a-zA-Z0-9]+/', '-', trim($name)));
        $id = trim((string) preg_replace('/-+/', '-', $id), '-');
        if ($id === '') {
            throw new InvalidArgumentException('Module name must contain at least one letter or number.');
        }
        if (!in_array($language, ['go', 'node', 'python'], true)) {
            throw new InvalidArgumentException('Language must be one of: go, node, python.');
        }
        if ($portValue !== null && (!ctype_digit($portValue) || (int) $portValue < 1 || (int) $portValue > 65535)) {
            throw new InvalidArgumentException('Port must be an integer from 1 to 65535.');
        }
        $port = $portValue === null ? self::freePort() : (int) $portValue;
        $path = function_exists('moduleInstallTargetDirForId')
            ? moduleInstallTargetDirForId($id)
            : modulesPath() . '/' . $id;
        if (file_exists($path)) {
            throw new RuntimeException("Module '{$id}' already exists.");
        }

        $ns = str_replace('-', '_', $id);
        $tokenEnv = strtoupper($ns) . '_SERVICE_TOKEN';
        $vars = [
            '{{ID}}' => $id, '{{NS}}' => $ns, '{{TOKEN_ENV}}' => $tokenEnv,
            '{{PORT}}' => (string) $port, '{{LABEL}}' => ucwords(str_replace('-', ' ', $id)),
        ];
        $languageFiles = match ($language) {
            'python' => ['service.py' => self::pythonService(), 'smoke_test.py' => self::pythonSmoke()],
            'node' => ['service.js' => self::nodeService(), 'smoke_test.js' => self::nodeSmoke()],
            'go' => ['main.go' => self::goService(), 'go.mod' => "module {$id}\n\ngo 1.20\n", 'service_test.go' => self::goSmoke()],
        };
        $files = array_merge([
            'module.json' => json_encode(self::manifest($id, $language, $port, $ns, $tokenEnv), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n",
            'README.md' => self::readme($language),
        ], $languageFiles);

        if (!mkdir($path, 0775, true)) {
            throw new RuntimeException("Could not create {$path}.");
        }
        try {
            foreach ($files as $relative => $content) {
                $rendered = strtr($content, $vars);
                if (file_put_contents($path . '/' . $relative, $rendered) === false) {
                    throw new RuntimeException("Could not write {$relative}.");
                }
            }
            if ($language === 'python') {
                chmod($path . '/service.py', 0755);
                chmod($path . '/smoke_test.py', 0755);
            }
        } catch (Throwable $e) {
            self::removeTree($path);
            throw $e;
        }

        return [
            'path' => $path, 'id' => $id, 'port' => $port, 'files' => array_keys($files),
            'start' => match ($language) {
                'python' => 'python3 service.py', 'node' => 'node service.js', 'go' => 'go run .',
            },
            'smoke' => match ($language) {
                'python' => 'python3 smoke_test.py', 'node' => 'node smoke_test.js', 'go' => 'go test ./...',
            },
        ];
    }

    private static function freePort(): int
    {
        for ($port = 9100; $port <= 9199; $port++) {
            $socket = @stream_socket_server("tcp://127.0.0.1:{$port}", $errno, $error);
            if (is_resource($socket)) {
                fclose($socket);
                return $port;
            }
        }
        throw new RuntimeException('No free loopback port found in 9100-9199. Use --port=<port>.');
    }

    private static function removeTree(string $path): void
    {
        if (!is_dir($path)) return;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $entry) $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        rmdir($path);
    }

    /** @return array<string,mixed> */
    private static function manifest(string $id, string $language, int $port, string $ns, string $tokenEnv): array
    {
        $object = ['type' => 'object'];
        $row = ['type' => 'object', 'required' => ['id', 'name', 'status'], 'properties' => [
            'id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'status' => ['type' => 'string'],
        ]];
        $expose = static fn(string $suffix, string $description, array $input, array $output): array => [
            'id' => "{$ns}.{$suffix}@1", 'priority' => 100, 'modes' => ['first'],
            'description' => $description, 'schema' => ['input' => $input, 'output' => $output],
        ];
        $view = static fn(array $fields, int $limit, string $empty): array => [
            'fields' => $fields, 'actions' => [], 'limit' => $limit,
            'empty_state' => $empty, 'error_state' => 'Service unavailable.',
        ];
        $card = $view(['id', 'name', 'status'], 12, 'No items found.');
        $card['renderers'] = ['status' => 'badge:{"ok":"OK|green","error":"Error|red"}'];
        return [
            'license' => 'MIT', 'id' => $id, 'type' => 'service-module',
            'name' => ucwords(str_replace('-', ' ', $id)), 'version' => '1.0.0',
            'description' => ucwords(str_replace('-', ' ', $id)) . ' polyglot service module.',
            'author' => 'Ikabud', 'routes' => [], 'events' => [],
            'service' => [
                'runtime' => $language, 'endpoint' => "http://127.0.0.1:{$port}", 'health_check' => '/health',
                'protocol' => 'http+json', 'timeout_ms' => 10000,
                'retry' => ['max_attempts' => 2, 'backoff_ms' => 500, 'backoff_multiplier' => 1.5],
                'circuit_breaker' => ['failure_threshold' => 3, 'cooldown_seconds' => 30, 'half_open_max_requests' => 1],
                'auth' => ['type' => 'signed_token', 'token_env' => $tokenEnv],
            ],
            'capabilities' => ['exposes' => [
                $expose('ping', 'Health and ping capability.', ['type' => 'object', 'properties' => ['message' => ['type' => 'string']]], ['type' => 'object', 'required' => ['ok', 'echo'], 'properties' => ['ok' => ['type' => 'boolean'], 'echo' => ['type' => 'string']]]),
                $expose('items', 'List deterministic sample items.', $object, ['type' => 'object', 'required' => ['rows', 'total'], 'properties' => ['rows' => ['type' => 'array', 'items' => $row], 'total' => ['type' => 'integer']]]),
                $expose('item', 'Get one deterministic sample item by id.', ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'integer']]], $row),
            ]],
            'entity_sources' => [$ns => [
                'qualifiers' => [
                    '' => ['capability' => "{$ns}.items@1", 'result_path' => 'rows'],
                    'all' => ['capability' => "{$ns}.items@1", 'result_path' => 'rows'],
                ],
                'get_capability' => "{$ns}.item@1", 'default_view' => 'card_grid',
                'views' => [
                    'card_grid' => $card,
                    'compact' => $view(['id', 'name'], 10, 'No items found.'),
                    'detailed' => $view(['id', 'name', 'status'], 1, 'No item found.'),
                ],
            ]],
        ];
    }

    private static function pythonService(): string
    {
        return <<<'PY'
#!/usr/bin/env python3
"""{{LABEL}}: stdlib-only Kernel capability service."""
import json, os
from http.server import BaseHTTPRequestHandler, HTTPServer

ROWS = [{"id": 1, "name": "Alpha", "status": "ok"}, {"id": 2, "name": "Beta", "status": "error"}]
CAPS = {"{{NS}}.ping@1", "{{NS}}.items@1", "{{NS}}.item@1"}

def capability(cap_id, payload):
    if cap_id == "{{NS}}.ping@1": return {"ok": True, "echo": str(payload.get("message", ""))}
    if cap_id == "{{NS}}.items@1": return {"rows": ROWS, "total": len(ROWS)}
    item_id = int(payload.get("id", 0))
    return next((row for row in ROWS if row["id"] == item_id), {"id": item_id, "name": "Item %s" % item_id, "status": "ok"})

class Handler(BaseHTTPRequestHandler):
    def log_message(self, *args): pass
    def send_json(self, status, value):
        body = json.dumps(value, separators=(",", ":")).encode()
        self.send_response(status); self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body))); self.end_headers(); self.wfile.write(body)
    def do_GET(self):
        self.send_json(200, {"ok": True, "service": "{{ID}}"}) if self.path == "/health" else self.send_json(404, {"ok": False, "error": "not_found"})
    def do_POST(self):
        if self.path != "/capability/call": return self.send_json(404, {"ok": False, "error": "not_found"})
        token = os.environ.get("{{TOKEN_ENV}}", "")
        if token and self.headers.get("Authorization", "") != "Bearer " + token:
            return self.send_json(401, {"ok": False, "error": "unauthorized"})
        try: request = json.loads(self.rfile.read(int(self.headers.get("Content-Length", "0"))) or b"{}")
        except (ValueError, TypeError): return self.send_json(400, {"ok": False, "error": "invalid_json"})
        cap_id = request.get("capability_id", "")
        if cap_id not in CAPS: return self.send_json(404, {"ok": False, "error": "unknown_capability"})
        print(json.dumps({"capability_id": cap_id, "request_id": request.get("caller", {}).get("request_id", "")}), flush=True)
        self.send_json(200, {"ok": True, "data": capability(cap_id, request.get("payload") or {})})

def create_server(host=None, port=None):
    return HTTPServer((host or os.environ.get("HOST", "127.0.0.1"), int(port if port is not None else os.environ.get("PORT", "{{PORT}}"))), Handler)

if __name__ == "__main__":
    server = create_server(); print("{{ID}} listening on %s:%s" % server.server_address, flush=True); server.serve_forever()
PY;
    }

    private static function pythonSmoke(): string
    {
        return <<<'PY'
#!/usr/bin/env python3
import json, os, threading, urllib.request
os.environ["{{TOKEN_ENV}}"] = "smoke-token"
from service import create_server
server = create_server("127.0.0.1", 0); threading.Thread(target=server.serve_forever, daemon=True).start()
base = "http://127.0.0.1:%d" % server.server_address[1]
def request(path, data=None):
    headers = {"Authorization": "Bearer smoke-token", "Content-Type": "application/json"}
    req = urllib.request.Request(base + path, data=None if data is None else json.dumps(data).encode(), headers=headers)
    return json.loads(urllib.request.urlopen(req, timeout=3).read())
try:
    assert request("/health")["ok"]
    ping = request("/capability/call", {"capability_id":"{{NS}}.ping@1","payload":{"message":"hello"},"caller":{"request_id":"smoke-ping"}})
    items = request("/capability/call", {"capability_id":"{{NS}}.items@1","payload":{},"caller":{"request_id":"smoke-items"}})
    assert ping["ok"] and ping["data"]["echo"] == "hello" and items["ok"] and items["data"]["rows"]
    print("SMOKE PASS python")
finally: server.shutdown(); server.server_close()
PY;
    }

    private static function nodeService(): string
    {
        return <<<'JS'
'use strict';
const http = require('http');
const rows = [{id:1,name:'Alpha',status:'ok'},{id:2,name:'Beta',status:'error'}];
const caps = new Set(['{{NS}}.ping@1','{{NS}}.items@1','{{NS}}.item@1']);
function dataFor(id, payload) {
  if (id === '{{NS}}.ping@1') return {ok:true,echo:String(payload.message || '')};
  if (id === '{{NS}}.items@1') return {rows,total:rows.length};
  const itemId = Number(payload.id || 0); return rows.find(row => row.id === itemId) || {id:itemId,name:`Item ${itemId}`,status:'ok'};
}
function createServer() { return http.createServer((req,res) => {
  const send=(status,value)=>{const body=JSON.stringify(value);res.writeHead(status,{'Content-Type':'application/json','Content-Length':Buffer.byteLength(body)});res.end(body);};
  if(req.method==='GET' && req.url==='/health') return send(200,{ok:true,service:'{{ID}}'});
  if(req.method!=='POST' || req.url!=='/capability/call') return send(404,{ok:false,error:'not_found'});
  const token=process.env['{{TOKEN_ENV}}'] || '';
  if(token && req.headers.authorization !== `Bearer ${token}`) return send(401,{ok:false,error:'unauthorized'});
  let body=''; req.on('data', chunk => body += chunk); req.on('end', () => {
    let call; try { call=JSON.parse(body || '{}'); } catch (_) { return send(400,{ok:false,error:'invalid_json'}); }
    if(!caps.has(call.capability_id)) return send(404,{ok:false,error:'unknown_capability'});
    console.log(JSON.stringify({capability_id:call.capability_id,request_id:(call.caller||{}).request_id||''}));
    send(200,{ok:true,data:dataFor(call.capability_id,call.payload||{})});
  });
}); }
module.exports={createServer};
if(require.main===module) createServer().listen(Number(process.env.PORT || '{{PORT}}'),process.env.HOST || '127.0.0.1',()=>console.log('{{ID}} listening'));
JS;
    }

    private static function nodeSmoke(): string
    {
        return <<<'JS'
'use strict';
process.env['{{TOKEN_ENV}}']='smoke-token';
const http=require('http'), {createServer}=require('./service');
const server=createServer();
server.listen(0,'127.0.0.1',async()=>{
  const port=server.address().port;
  const call=(path,value)=>new Promise((resolve,reject)=>{const body=value===undefined?null:JSON.stringify(value);const req=http.request({host:'127.0.0.1',port,path,method:body?'POST':'GET',headers:{Authorization:'Bearer smoke-token','Content-Type':'application/json'}},res=>{let out='';res.on('data',c=>out+=c);res.on('end',()=>resolve(JSON.parse(out)));});req.on('error',reject);if(body)req.write(body);req.end();});
  try { const health=await call('/health'); const ping=await call('/capability/call',{capability_id:'{{NS}}.ping@1',payload:{message:'hello'},caller:{request_id:'smoke-ping'}}); const items=await call('/capability/call',{capability_id:'{{NS}}.items@1',payload:{},caller:{request_id:'smoke-items'}}); if(!health.ok||!ping.ok||ping.data.echo!=='hello'||!items.ok||!items.data.rows.length)throw Error('assertion failed'); console.log('SMOKE PASS node'); server.close(()=>process.exit(0)); } catch(e) { console.error(e); server.close(()=>process.exit(1)); }
});
JS;
    }

    private static function goService(): string
    {
        return <<<'GO'
package main
import("encoding/json";"fmt";"log";"net/http";"os")
type row struct{ ID int `json:"id"`; Name string `json:"name"`; Status string `json:"status"` }
type call struct{ CapabilityID string `json:"capability_id"`; Payload map[string]interface{} `json:"payload"`; Caller map[string]interface{} `json:"caller"` }
var rows=[]row{{1,"Alpha","ok"},{2,"Beta","error"}}
func send(w http.ResponseWriter,status int,value interface{}){w.Header().Set("Content-Type","application/json");w.WriteHeader(status);json.NewEncoder(w).Encode(value)}
func NewHandler(token string) http.Handler { mux:=http.NewServeMux(); mux.HandleFunc("/health",func(w http.ResponseWriter,r *http.Request){if r.Method!="GET"{send(w,404,map[string]interface{}{"ok":false});return};send(w,200,map[string]interface{}{"ok":true,"service":"{{ID}}"})}); mux.HandleFunc("/capability/call",func(w http.ResponseWriter,r *http.Request){
 if r.Method!="POST"{send(w,404,map[string]interface{}{"ok":false,"error":"not_found"});return};if token!=""&&r.Header.Get("Authorization")!="Bearer "+token{send(w,401,map[string]interface{}{"ok":false,"error":"unauthorized"});return};var c call;if json.NewDecoder(r.Body).Decode(&c)!=nil{send(w,400,map[string]interface{}{"ok":false,"error":"invalid_json"});return};
 var data interface{};switch c.CapabilityID{case "{{NS}}.ping@1":data=map[string]interface{}{"ok":true,"echo":fmt.Sprint(c.Payload["message"])};case "{{NS}}.items@1":data=map[string]interface{}{"rows":rows,"total":len(rows)};case "{{NS}}.item@1":id:=int(c.Payload["id"].(float64));data=row{id,fmt.Sprintf("Item %d",id),"ok"};default:send(w,404,map[string]interface{}{"ok":false,"error":"unknown_capability"});return};requestID,_:=c.Caller["request_id"].(string);line,_:=json.Marshal(map[string]string{"capability_id":c.CapabilityID,"request_id":requestID});fmt.Println(string(line));send(w,200,map[string]interface{}{"ok":true,"data":data}) });return mux }
func main(){host:=os.Getenv("HOST");if host==""{host="127.0.0.1"};port:=os.Getenv("PORT");if port==""{port="{{PORT}}"};log.Printf("{{ID}} listening on %s:%s",host,port);log.Fatal(http.ListenAndServe(host+":"+port,NewHandler(os.Getenv("{{TOKEN_ENV}}"))))}
GO;
    }

    private static function goSmoke(): string
    {
        return <<<'GO'
package main
import("bytes";"encoding/json";"net/http";"net/http/httptest";"testing")
func request(t *testing.T,client *http.Client,url,method string,body interface{}) map[string]interface{}{var data []byte;if body!=nil{data,_=json.Marshal(body)};req,_:=http.NewRequest(method,url,bytes.NewReader(data));req.Header.Set("Authorization","Bearer smoke-token");res,err:=client.Do(req);if err!=nil{t.Fatal(err)};defer res.Body.Close();var out map[string]interface{};if json.NewDecoder(res.Body).Decode(&out)!=nil{t.Fatal("invalid json")};return out}
func TestSmoke(t *testing.T){server:=httptest.NewServer(NewHandler("smoke-token"));defer server.Close();health:=request(t,server.Client(),server.URL+"/health","GET",nil);ping:=request(t,server.Client(),server.URL+"/capability/call","POST",map[string]interface{}{"capability_id":"{{NS}}.ping@1","payload":map[string]interface{}{"message":"hello"},"caller":map[string]interface{}{"request_id":"smoke-ping"}});items:=request(t,server.Client(),server.URL+"/capability/call","POST",map[string]interface{}{"capability_id":"{{NS}}.items@1","payload":map[string]interface{}{},"caller":map[string]interface{}{"request_id":"smoke-items"}});if health["ok"]!=true||ping["ok"]!=true||items["ok"]!=true{t.Fatal("smoke assertion failed")};t.Log("SMOKE PASS go")}
GO;
    }

    private static function readme(string $language): string
    {
        $run = match ($language) {'python' => 'python3 service.py', 'node' => 'node service.js', 'go' => 'go run .'};
        $smoke = match ($language) {'python' => 'python3 smoke_test.py', 'node' => 'node smoke_test.js', 'go' => 'go test ./...'};
        return strtr(<<<'MD'
# {{LABEL}}

A certified, stdlib-only **{{LANGUAGE}}** service module. It exposes deterministic ping and item capabilities over the Kernel HTTP+JSON service protocol.

## Capabilities

| Capability | Purpose |
|---|---|
| `{{NS}}.ping@1` | Health/ping with an optional message |
| `{{NS}}.items@1` | List sample items |
| `{{NS}}.item@1` | Get one item by `id` |

The `{{NS}}` entity source maps the default and `all` qualifiers to the list capability and provides `card_grid`, `compact`, and `detailed` views. It can therefore be used by capability-bus-backed automated entity views without PHP glue.

## Files and quickstart

`module.json` defines the transport, capabilities, and entity views. The service implementation and smoke test use only the language standard library.

```sh
cd modules/{{ID}}
export {{TOKEN_ENV}}=change-me
{{RUN}}
```

| Variable | Default | Purpose |
|---|---|---|
| `PORT` | `{{PORT}}` | Listening port |
| `HOST` | `127.0.0.1` | Listening interface |
| `{{TOKEN_ENV}}` | unset | Bearer token; when set, the service rejects missing/wrong tokens |

Set the same `{{TOKEN_ENV}}` in the Kernel `.env`; A2 refuses calls with `auth_token_missing` when the manifest token environment variable is absent or empty.

```sh
curl http://127.0.0.1:{{PORT}}/health
curl -H 'Content-Type: application/json' -H "Authorization: Bearer ${{TOKEN_ENV}}" \
  -d '{"capability_id":"{{NS}}.ping@1","payload":{"message":"hello"},"caller":{"request_id":"curl-1"}}' \
  http://127.0.0.1:{{PORT}}/capability/call
```

Call `{{NS}}.ping@1` through the Kernel capability bus, or render the `{{NS}}` entity source with its `card_grid`, `compact`, or `detailed` view. Verify locally with:

```sh
{{SMOKE}}
php ikabud module:certify {{ID}}
```

> **P0 hosting profile:** this loopback daemon is for local development and CI only. Bluehost shared hosting cannot host persistent service daemons. Production requires an operator-provided reachable service host and a corresponding update to `service.endpoint`.
MD, ['{{LANGUAGE}}' => ucfirst($language), '{{RUN}}' => $run, '{{SMOKE}}' => $smoke]);
    }
}
