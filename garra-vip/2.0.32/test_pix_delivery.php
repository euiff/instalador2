<?php
namespace Illuminate\Http {
    class Request {
        public function __construct(private array $values = []) {}
        public function validate(array $rules) {}
        public function input($key, $default = null) { return $this->values[$key] ?? $default; }
    }
}
namespace Illuminate\Support\Facades {
    class Log { public static function info(...$args) {} public static function warning(...$args) {} }
    class Http {
        public static array $calls = [];
        public static $next;
        public static function withHeaders($headers) { return new self; }
        public function withOptions($options) { return $this; }
        public function post($url, $payload) {
            self::$calls[] = [$url, $payload];
            if (self::$next instanceof \Throwable) throw self::$next;
            return self::$next;
        }
    }
}
namespace App\Models {
    class Query { public function __construct(private $row) {} public function first() { return $this->row; } }
    class Conexao { public static function where(...$args) { return new Query((object) ['tokenid' => 'TEST_INSTANCE']); } }
    class CompanyDetail {
        public static $row;
        public static function where(...$args) { return new Query(self::$row); }
    }
    class User {}
}
namespace App\Http\Controllers {
    class Controller {}
    require ($GLOBALS['argv'][1] ?? __DIR__ . '/source/SendMessageController.php');
    class TestPixController extends SendMessageController {
        public array $texts = [];
        public bool $textFails = false;
        public function __construct() {}
        public function sendMessageWithoutAuth(\Illuminate\Http\Request $request) {
            $this->texts[] = ['phone' => $request->input('phone'), 'user_id' => $request->input('user_id'), 'message' => $request->input('message')];
            return \response()->json($this->textFails ? ['error' => true] : ['success' => true], $this->textFails ? 500 : 200);
        }
    }
}
namespace {
    class FakeResponse {
        public function __construct(public array $data = [], private int $code = 200) {}
        public function json() { return $this->data; }
        public function successful() { return $this->code >= 200 && $this->code < 300; }
        public function status() { return $this->code; }
        public function body() { return json_encode($this->data); }
        public function getContent() { return $this->body(); }
        public function getStatusCode() { return $this->code; }
    }
    class ResponseFactory { public function json($data, $code = 200) { return new FakeResponse($data, $code); } }
    function response() { return new ResponseFactory; }
    class AuthState {
        public bool $allowed = true;
        public function check() { return true; }
        public function user() { return (object) ['id' => $this->allowed ? 7 : 8, 'role_id' => 2]; }
    }
    $authState = new AuthState;
    function auth() { return $GLOBALS['authState']; }
    if (!function_exists('mb_substr')) { function mb_substr($text, $offset, $length) { return substr($text, $offset, $length); } }
    function check($condition, $name) { if (!$condition) throw new \RuntimeException('FAIL: ' . $name); }
    $key = '00000000-0000-4000-8000-000000000000';
    \App\Models\CompanyDetail::$row = (object) ['pix_manual' => $key, 'api_version' => 'v2'];
    function requestPix() { return new \Illuminate\Http\Request(['phone' => '64900000000', 'user_id' => 7]); }
    function controller($apiResponse) {
        \Illuminate\Support\Facades\Http::$calls = [];
        \Illuminate\Support\Facades\Http::$next = $apiResponse;
        return new \App\Http\Controllers\TestPixController;
    }
    $cases = 0;
    foreach (['PENDING', 'SERVER_ACK', 'QUEUED', 'SENT', '200', 2, null, []] as $status) {
        $c = controller(new FakeResponse(['status' => $status, 'key' => ['id' => 'TEST_ID']], 201));
        $r = $c->sendPixWithoutAuth(requestPix());
        check(count($c->texts) === 1, 'accepted but unconfirmed sends exactly one text');
        check($c->texts[0] === ['phone' => '64900000000', 'user_id' => 7, 'message' => "Chave PIX:\n" . $key], 'same key, sender and recipient retained');
        check($r->data['fallback'] === true && $r->data['delivery_confirmed'] === false, 'does not claim recipient delivery');
        check(count(\Illuminate\Support\Facades\Http::$calls) === 1, 'copy button preserved once');
        $cases++;
    }
    foreach (['DELIVERY_ACK', 'delivery_ack', 'READ', 'PLAYED', 3, '4', 5] as $status) {
        $c = controller(new FakeResponse(['status' => $status], 201));
        $r = $c->sendPixWithoutAuth(requestPix());
        check(!$c->texts, 'confirmed delivery does not duplicate key in text');
        check($r->data['delivery_confirmed'] === true, 'confirmed response retained');
        $cases++;
    }
    foreach ([new FakeResponse(['error' => 'unsupported'], 400), new \RuntimeException('transport failed')] as $failure) {
        $c = controller($failure);
        $r = $c->sendPixWithoutAuth(requestPix());
        check(count($c->texts) === 1 && $r->data['fallback'] === true, 'HTTP and transport failure preserve text alternative');
        $cases++;
    }
    $c = controller(new FakeResponse(['status' => 'PENDING'], 201)); $c->textFails = true;
    $r = $c->sendPixWithoutAuth(requestPix());
    check($r->getStatusCode() === 502 && !isset($r->data['success']), 'failed text is not reported as success'); $cases++;
    $authState->allowed = false;
    $c = controller(new FakeResponse(['status' => 'PENDING']));
    $r = $c->sendPixWithoutAuth(requestPix());
    check($r->getStatusCode() === 403 && !$c->texts && !\Illuminate\Support\Facades\Http::$calls, 'cross-user access remains blocked'); $cases++;
    $authState->allowed = true;
    \App\Models\CompanyDetail::$row->pix_manual = '';
    $c = controller(new FakeResponse(['status' => 'PENDING'])); $r = $c->sendPixWithoutAuth(requestPix());
    check($r->getStatusCode() === 422 && !$c->texts, 'missing key cannot send'); $cases++;
    echo "PASS: $cases Pix delivery/fallback scenarios; no network requests or real messages.\n";
}
