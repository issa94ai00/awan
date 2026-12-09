<?php
/*
 * Static code-logic diagnostics (read-only: parses source, runs nothing).
 *   php scripts/erd/code.php <routes.json> <out.json>
 * routes.json = `php artisan route:list --json -vv` (full middleware chains).
 *
 * Produces: route inventory with authorization layer and test coverage,
 * function catalogue (services, commands, controllers, models) with docblock
 * summary, size and complexity, and findings for risky patterns.
 */

require __DIR__.'/../../vendor/autoload.php';

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter;

[$_, $routesFile, $outFile] = $argv + [null, null, null];
$root = realpath(__DIR__.'/../..');
$parser = (new ParserFactory)->createForNewestSupportedVersion();
$finder = new NodeFinder;
$printer = new PrettyPrinter\Standard;
$rel = fn (string $p) => ltrim(str_replace($root, '', $p), '/');

$files = function (string $dir) use ($root) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) if ($f->getExtension() === 'php') yield $f->getPathname();
};

/* ---------------- parse app/ ---------------- */
$classes = [];   // FQCN => info
$methods = [];   // "FQCN::method" => info
$findings = [];
$add = function (string $id, array $item) use (&$findings) { $findings[$id][] = $item; };
$src = [];

foreach ($files('app') as $path) {
    $code = file_get_contents($path);
    $src[$path] = $code;
    try { $ast = $parser->parse($code); } catch (Throwable $e) { $add('parse_error', ['file' => $rel($path), 'line' => 0, 'detail' => $e->getMessage()]); continue; }
    $ns = '';
    foreach ($finder->findInstanceOf($ast, Node\Stmt\Namespace_::class) as $n) $ns = $n->name?->toString() ?? '';
    foreach ($finder->findInstanceOf($ast, Node\Stmt\Class_::class) as $class) {
        if (! $class->name) continue;
        $fq = ($ns ? "$ns\\" : '').$class->name->toString();
        $kind = match (true) {
            str_contains($fq, '\\Http\\Controllers\\') => 'controller',
            str_contains($fq, '\\Services\\') => 'service',
            str_contains($fq, '\\Console\\Commands\\') => 'command',
            str_contains($fq, '\\Models\\') => 'model',
            str_contains($fq, '\\Http\\Middleware\\') => 'middleware',
            default => 'other',
        };
        $classes[$fq] = ['kind' => $kind, 'file' => $rel($path), 'doc' => docSummary($class->getDocComment()?->getText()), 'methods' => 0];
        foreach ($class->getMethods() as $m) {
            $name = $m->name->toString();
            $start = $m->getStartLine(); $end = $m->getEndLine();
            $body = implode("\n", array_slice(explode("\n", $code), $start - 1, $end - $start + 1));
            $cc = 1 + count($finder->find($m->stmts ?? [], fn ($n) => $n instanceof Node\Stmt\If_ || $n instanceof Node\Stmt\ElseIf_
                || $n instanceof Node\Stmt\For_ || $n instanceof Node\Stmt\Foreach_ || $n instanceof Node\Stmt\While_ || $n instanceof Node\Stmt\Do_
                || $n instanceof Node\Stmt\Case_ || $n instanceof Node\Stmt\Catch_ || $n instanceof Node\Expr\Ternary
                || $n instanceof Node\Expr\BinaryOp\BooleanAnd || $n instanceof Node\Expr\BinaryOp\BooleanOr
                || $n instanceof Node\Expr\BinaryOp\Coalesce || $n instanceof Node\MatchArm));
            // Input the method accepts: keys of the rule arrays given to $request->validate() / Validator::make().
            $ruleKeys = [];
            foreach ($finder->find($m->stmts ?? [], fn ($n) => ($n instanceof Node\Expr\MethodCall && $n->name instanceof Node\Identifier && $n->name->toString() === 'validate')
                || ($n instanceof Node\Expr\StaticCall && $n->name instanceof Node\Identifier && $n->name->toString() === 'make' && $n->class instanceof Node\Name && $n->class->getLast() === 'Validator')) as $vc) {
                $arg = $vc instanceof Node\Expr\StaticCall ? ($vc->args[1] ?? null) : ($vc->args[0] ?? null);
                if ($arg instanceof Node\Arg && $arg->value instanceof Node\Expr\Array_)
                    foreach ($arg->value->items as $it) if ($it && $it->key instanceof Node\Scalar\String_) $ruleKeys[] = $it->key->value;
            }
            $writes = preg_match_all('/->(create|update|save|delete|forceDelete|insert|insertGetId|increment|decrement|forceFill\([^)]*\)->save|updateOrCreate|firstOrCreate|sync|attach|detach)\s*\(/', $body);
            $methods["$fq::$name"] = [
                'class' => $fq, 'name' => $name, 'kind' => $kind, 'file' => $rel($path), 'line' => $start, 'lines' => $end - $start + 1,
                'visibility' => $m->isPublic() ? 'public' : ($m->isProtected() ? 'protected' : 'private'), 'static' => $m->isStatic(),
                'cc' => $cc, 'doc' => docSummary($m->getDocComment()?->getText()),
                'params' => array_map(fn ($p) => '$'.($p->var->name ?? '?'), $m->params),
                'rules' => $ruleKeys, 'writes' => $writes,
                // employee_id taken from the body but only honoured for the rep's own login.
                'trusted_emp' => str_contains($body, 'TrustedEmployee::resolve'),
                // Sensitive input taken only when the request is a staff login.
                'trusted_staff' => str_contains($body, 'TrustedEmployee::staff'),
                'tx' => (bool) preg_match('/DB::transaction|beginTransaction|->transaction\(/', $body),
                'authz' => (bool) preg_match('/abort\(\s*40[13]|->authorize\(|Gate::|->can\(|isAdmin\(\)|isSuperAdmin\(\)|isSalesRep\(\)|isSalesScoped\(\)|hasRole\(|holdsRoleNamed|ensureVisible|authorize[A-Z]\w*\(|refuse\(|403\)|customersOf\(|ownsOrder\(|where\(\s*\x27user_id\x27,\s*\$(user|request)|->user\(\)->(id|employee)|auth\(\)->id\(\)\s*\)/', $body),
            ];
            $classes[$fq]['methods']++;
        }
    }

    // ---- risky patterns, per file ----
    foreach ($finder->findInstanceOf($ast, Node\Stmt\Catch_::class) as $c) {
        $stmts = array_filter($c->stmts, fn ($s) => ! $s instanceof Node\Stmt\Nop);
        $text = $printer->prettyPrint($c->stmts);
        // An empty catch whose comment explains the fallback (three words or
        // more, so a bare "// ignore" still counts as silent) is a decision,
        // not a swallowed error.
        $why = trim(preg_replace('#^\s*(//|/\*+|\*/?|\#)\s*#m', '', implode(' ', array_map(fn ($cm) => $cm->getText(), array_merge(...array_map(fn ($s) => $s->getComments(), $c->stmts ?: [new Node\Stmt\Nop]))))));
        $documented = str_word_count(preg_replace('/[^\p{L}\s]/u', ' ', $why)) >= 3 || count(preg_split('/\s+/u', $why, -1, PREG_SPLIT_NO_EMPTY)) >= 3;
        $silent = ($stmts === [] && ! $documented) || (count($stmts) === 1 && ($stmts[array_key_first($stmts)] instanceof Node\Stmt\Continue_));
        if ($silent) $add('silent_catch', ['file' => $rel($path), 'line' => $c->getStartLine(), 'detail' => 'catch ('.implode('|', array_map(fn ($t) => $t->toString(), $c->types)).') فارغ — يُبتلع الخطأ دون تسجيل']);
        elseif ($stmts !== [] && ! preg_match('/report\(|Log::|logger\(|throw |return |->json\(|abort\(|\$\w+(\[\])?\s*=|->error\(|->warn\(|->line\(|->info\(|errors|warning|DB::rollBack/i', $text))
            $add('unlogged_catch', ['file' => $rel($path), 'line' => $c->getStartLine(), 'detail' => 'catch يتابع التنفيذ دون تسجيل أو إرجاع خطأ']);
    }
    foreach ($finder->find($ast, fn ($n) => ($n instanceof Node\Expr\StaticCall || $n instanceof Node\Expr\MethodCall)
        && $n->name instanceof Node\Identifier
        && in_array(strtolower($n->name->toString()), ['select', 'statement', 'raw', 'unprepared', 'whereraw', 'selectraw', 'orderbyraw', 'havingraw', 'groupbyraw', 'orwhereraw', 'fromraw'], true)) as $call) {
        if (! $call->args || ! $call->args[0] instanceof Node\Arg) continue;
        $sql = $call->args[0]->value;
        $static = $call instanceof Node\Expr\StaticCall ? ($call->class instanceof Node\Name ? $call->class->getLast() : '') : '';
        if ($call instanceof Node\Expr\StaticCall && $static !== 'DB') continue;
        if ($call instanceof Node\Expr\MethodCall && in_array(strtolower($call->name->toString()), ['select', 'statement', 'raw', 'unprepared'], true)) continue; // query-builder select(), not raw SQL
        $interp = $sql instanceof Node\Scalar\InterpolatedString || $sql instanceof Node\Expr\BinaryOp\Concat || $sql instanceof Node\Expr\Variable;
        if (! $interp) continue;
        // User input that reaches the SQL text unguarded: request accessors not wrapped in a
        // ternary/match/comparison/in_array/cast (those reduce the value to a fixed choice).
        $userInput = [];
        $walk = function ($n) use (&$walk, &$userInput, $printer) {
            if (! $n instanceof Node) return;
            if ($n instanceof Node\Expr\Ternary || $n instanceof Node\Expr\Match_ || $n instanceof Node\Expr\BinaryOp\Identical
                || $n instanceof Node\Expr\BinaryOp\Equal || $n instanceof Node\Expr\Cast\Int_ || $n instanceof Node\Expr\Cast\Double
                || ($n instanceof Node\Expr\FuncCall && $n->name instanceof Node\Name && in_array($n->name->toString(), ['in_array', 'intval', 'floatval', 'abs', 'min', 'max', 'count'], true))) return;
            $isReq = ($n instanceof Node\Expr\MethodCall && $n->var instanceof Node\Expr\Variable && $n->var->name === 'request')
                || ($n instanceof Node\Expr\PropertyFetch && $n->var instanceof Node\Expr\Variable && $n->var->name === 'request')
                || ($n instanceof Node\Expr\FuncCall && $n->name instanceof Node\Name && in_array($n->name->toString(), ['request', 'input'], true))
                || ($n instanceof Node\Expr\ArrayDimFetch && $n->var instanceof Node\Expr\Variable && in_array($n->var->name, ['_GET', '_POST', '_REQUEST', 'validated', 'filters', 'data', 'params'], true));
            if ($isReq) { $userInput[] = $printer->prettyPrintExpr($n); return; }
            foreach ($n->getSubNodeNames() as $sub) { $v = $n->$sub; foreach (is_array($v) ? $v : [$v] as $c) $walk($c); }
        };
        $walk($sql);
        // What the code itself fixes is not a finding: a variable that is only ever assigned from
        // literals (or a ternary/match of literals), an int/float/bool parameter or cast, and a call to an
        // internal SQL-fragment builder (name ending Sql/Expression), or a grammar `wrap`/`getValue`.
        $enclosingFns = [];
        foreach ($finder->findInstanceOf($ast, Node\FunctionLike::class) as $fn) {
            if ($fn->getStartLine() <= $call->getStartLine() && $fn->getEndLine() >= $call->getEndLine()) $enclosingFns[] = $fn;
        }
        $knownSafe = ['this' => true];
        $literalOnly = null;
        $literalOnly = function ($e) use (&$literalOnly, &$knownSafe) {
            if ($e instanceof Node\Expr\Variable) return is_string($e->name) && isset($knownSafe[$e->name]);
            if ($e instanceof Node\Expr\ArrowFunction) return $literalOnly($e->expr);
            if ($e instanceof Node\Expr\MethodCall && $e->name instanceof Node\Identifier && in_array($e->name->toString(), ['toDateTimeString', 'toDateString'], true)) return true;
            if ($e instanceof Node\Expr\FuncCall && $e->name instanceof Node\Name && in_array(strtolower($e->name->toString()), ['sprintf', 'implode', 'str_repeat'], true)) {
                foreach ($e->args as $ar) if ($ar instanceof Node\Arg && ! $literalOnly($ar->value)) return false;
                return true;
            }
            if ($e instanceof Node\Expr\Array_) { foreach ($e->items as $it) if ($it && ! $literalOnly($it->value)) return false; return true; }
            if ($e instanceof Node\Scalar\String_ || $e instanceof Node\Scalar\LNumber || $e instanceof Node\Scalar\DNumber
                || $e instanceof Node\Expr\ConstFetch || $e instanceof Node\Expr\ClassConstFetch) return true;
            if ($e instanceof Node\Expr\BinaryOp\Concat) return $literalOnly($e->left) && $literalOnly($e->right);
            if ($e instanceof Node\Expr\Ternary) return $literalOnly($e->if ?? $e->cond) && $literalOnly($e->else);
            if ($e instanceof Node\Expr\BinaryOp\Coalesce) return $literalOnly($e->left) && $literalOnly($e->right);
            if ($e instanceof Node\Scalar\InterpolatedString) { foreach ($e->parts as $pt) if (! $pt instanceof Node\InterpolatedStringPart && ! $literalOnly($pt)) return false; return true; }
            if ($e instanceof Node\Expr\Cast) return true;
            if ($e instanceof Node\Expr\Match_) { foreach ($e->arms as $arm) if (! $literalOnly($arm->body)) return false; return true; }
            if (($e instanceof Node\Expr\MethodCall || $e instanceof Node\Expr\StaticCall) && $e->name instanceof Node\Identifier
                && preg_match('/(Sql|Expression)$/', $e->name->toString())) return true;
            return false;
        };
        $safeNames = ['this' => true];
        foreach ($enclosingFns as $enclosing) {
            foreach ($enclosing->getParams() as $pa) {
                $ty = $pa->type instanceof Node\NullableType ? $pa->type->type : $pa->type;
                $ty = $ty instanceof Node\Identifier ? strtolower($ty->toString()) : null;
                if ($pa->var instanceof Node\Expr\Variable && is_string($pa->var->name) && in_array($ty, ['int', 'float', 'bool'], true)) $safeNames[$pa->var->name] = true;
            }
            $stmts = $enclosing->getStmts() ?? [];
            // A value checked against a fixed list of literals (in_array / match) before it is used.
            foreach ($finder->find($stmts, fn ($n) => $n instanceof Node\Expr\FuncCall && $n->name instanceof Node\Name && $n->name->toString() === 'in_array'
                && ($n->args[0]->value ?? null) instanceof Node\Expr\Variable && ($n->args[1]->value ?? null) instanceof Node\Expr\Array_) as $ia) {
                $arr = $ia->args[1]->value; $okArr = true;
                foreach ($arr->items as $it) if (! $it || ! $it->value instanceof Node\Scalar\String_) $okArr = false;
                if ($okArr && is_string($ia->args[0]->value->name)) $safeNames[$ia->args[0]->value->name] = true;
            }
            foreach ($finder->find($stmts, fn ($n) => $n instanceof Node\Expr\StaticCall && $n->class instanceof Node\Name
                && $n->class->getLast() === 'SqlIdentifier' && $n->name instanceof Node\Identifier && $n->name->toString() === 'assert') as $sc) {
                $a0 = $sc->args[0]->value ?? null;
                if ($a0 instanceof Node\Expr\Variable && is_string($a0->name)) $safeNames[$a0->name] = true;
            }
            $assignedExprs = [];
            foreach ($finder->find($stmts, fn ($n) => $n instanceof Node\Expr\Assign || $n instanceof Node\Expr\AssignOp\Concat) as $as)
                if ($as->var instanceof Node\Expr\Variable && is_string($as->var->name)) $assignedExprs[$as->var->name][] = $as->expr;
            // Closures inherit what the enclosing code already established; iterate until nothing more resolves.
            for ($pass = 0; $pass < 6; $pass++) {
                $knownSafe = $safeNames; $changed = false;
                foreach ($assignedExprs as $nm => $exprs) {
                    if (isset($safeNames[$nm])) continue;
                    $all = true; foreach ($exprs as $ex) if (! $literalOnly($ex)) { $all = false; break; }
                    if ($all) { $safeNames[$nm] = true; $changed = true; }
                }
                if (! $changed) break;
            }
        }
        $knownSafe = $safeNames;
        $isSafe = function ($v) use ($safeNames, $literalOnly) {
            if ($v instanceof Node\Expr\Variable) return is_string($v->name) && isset($safeNames[$v->name]);
            if ($v instanceof Node\Expr\MethodCall || $v instanceof Node\Expr\StaticCall) {
                $nm = $v->name instanceof Node\Identifier ? $v->name->toString() : '';
                return (bool) preg_match('/(Sql|Expression)$|^(wrap|wrapTable|getValue|getGrammar|toDateTimeString|toDateString)$/', $nm);
            }
            return false;
        };
        $inSafeCall = [];
        foreach ($finder->find([$sql], fn ($n) => ($n instanceof Node\Expr\MethodCall || $n instanceof Node\Expr\StaticCall) && $isSafe($n)) as $sc)
            foreach ($finder->find([$sc], fn ($n) => $n instanceof Node\Expr\Variable || $n instanceof Node\Expr\PropertyFetch || $n instanceof Node\Expr\MethodCall) as $d) $inSafeCall[spl_object_id($d)] = true;
        // The condition of a ternary only picks between its branches; it never reaches the SQL text itself.
        foreach ($finder->find([$sql], fn ($n) => $n instanceof Node\Expr\Ternary) as $tn)
            foreach ($finder->find([$tn->cond], fn ($n) => $n instanceof Node\Expr\Variable || $n instanceof Node\Expr\PropertyFetch || $n instanceof Node\Expr\MethodCall) as $d) $inSafeCall[spl_object_id($d)] = true;
        $vars = array_map(fn ($v) => $printer->prettyPrintExpr($v), array_filter($finder->find([$sql], fn ($n) => $n instanceof Node\Expr\Variable || $n instanceof Node\Expr\PropertyFetch || $n instanceof Node\Expr\MethodCall), fn ($v) => ! $isSafe($v) && ! isset($inSafeCall[spl_object_id($v)])));
        if ($userInput) {
            $add('raw_sql_user_input', ['file' => $rel($path), 'line' => $call->getStartLine(), 'detail' => $call->name->toString().'() يُدرج مدخلات المستخدم مباشرة: '.mb_substr(implode('، ', array_unique($userInput)), 0, 140)]);
        } elseif ($vars) {
            $add('raw_sql_interpolation', ['file' => $rel($path), 'line' => $call->getStartLine(), 'detail' => $call->name->toString().'() يبني SQL من متغيرات داخلية: '.mb_substr(implode('، ', array_unique($vars)), 0, 120)]);
        }
    }
    foreach ($finder->find($ast, fn ($n) => $n instanceof Node\Expr\FuncCall && $n->name instanceof Node\Name && in_array($n->name->toString(), ['dd', 'dump', 'var_dump', 'print_r', 'ray'], true)) as $c) {
        if ($c->name->toString() === 'print_r' && isset($c->args[1])) continue; // print_r($x, true) returns a string
        $add('debug_leftover', ['file' => $rel($path), 'line' => $c->getStartLine(), 'detail' => $c->name->toString().'() متروك في الكود']);
    }
    if (! str_starts_with($rel($path), 'config/')) foreach ($finder->find($ast, fn ($n) => $n instanceof Node\Expr\FuncCall && $n->name instanceof Node\Name && $n->name->toString() === 'env') as $c)
        $add('env_outside_config', ['file' => $rel($path), 'line' => $c->getStartLine(), 'detail' => 'env() خارج ملفات config — يعيد null بعد config:cache']);
    foreach (preg_split('/\n/', $code) as $i => $l) if (preg_match('/\b(TODO|FIXME|HACK|XXX)\b/', $l)) $add('todo', ['file' => $rel($path), 'line' => $i + 1, 'detail' => trim(mb_substr($l, 0, 140))]);
}

/* ---------------- routes ---------------- */
$routes = json_decode(file_get_contents($routesFile), true) ?: [];
$tests = '';
foreach ($files('tests') as $p) $tests .= "\n".file_get_contents($p);
$testRefsUri = []; preg_match_all('#[\'"`](/?api/[^\'"`?]+|/admin[^\'"`?]*|/[a-z][a-z0-9\-_/{}$>]*)[\'"`?]#i', $tests, $m); foreach ($m[1] as $u) $testRefsUri[] = '/'.ltrim(preg_replace('/\{\$[^}]+\}|\$\w+(->\w+)?/', '#', $u), '/');
$testRefsUri = array_unique($testRefsUri);
preg_match_all("/route\(\s*'([^']+)'/", $tests, $m); $testRefsName = array_flip($m[1]);
$allSrc = implode("\n", $src);
foreach (['routes', 'resources/js', 'resources/views', 'tests', 'database'] as $d) {
    if (! is_dir("$root/$d")) continue;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$d", FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) if (in_array($f->getExtension(), ['php', 'js', 'vue', 'ts'], true)) $allSrc .= "\n".file_get_contents($f->getPathname());
}

$frameworkRoute = '#^/(livewire-[^/]+|storage/\{path\}|_ignition|sanctum)#';
$selfService = '#/(auth/(logout|profile|change-password|sessions)|logout|profile|password|confirm-password|email/verification|flutter/cart|notifications?(/|$)|cart(/|$)|wishlist)#';
// purchase-requests: the storefront checkout (public/Cart.vue, PurchaseRequest.vue) posts there.
$publicWriteOk = '/login|logout|register|password|forgot|reset|verify|sanctum|csrf|cart|checkout|wishlist|inquir|contact|subscribe|newsletter|webhook|visitor|track|locale|lang|order|review|broadcasting|customer\/(auth|login|register)|^\/api\/v\d+\/purchase-requests$/i';
$R = [];
foreach ($routes as $r) {
    $mw = $r['middleware'] ?? [];
    $mwShort = array_values(array_unique(array_map(fn ($x) => preg_replace('/^.*\\\\/', '', $x), $mw)));
    $methodsHttp = array_values(array_diff(explode('|', $r['method']), ['HEAD']));
    $write = (bool) array_intersect($methodsHttp, ['POST', 'PUT', 'PATCH', 'DELETE']);
    $auth = (bool) preg_grep('/Authenticate(:|$)|EnsureMaster|IsAdmin/', $mw);
    $roles = array_values(preg_grep('/RequireRole|CheckPermission|IsAdmin|EnsureMaster|DenySales|EnsureCan/', $mwShort));
    $feature = (bool) preg_grep('/EnsureFeatureEnabled/', $mw);
    [$ctrl, $act] = array_pad(explode('@', $r['action'] ?? ''), 2, '__invoke');
    $mkey = "$ctrl::$act";
    $inMethodAuthz = $methods[$mkey]['authz'] ?? false;
    $layer = ! $auth ? 'public' : ($roles ? 'role' : ($feature ? 'feature' : ($inMethodAuthz ? 'in_code' : 'auth_only')));
    $uri = '/'.ltrim($r['uri'], '/');
    $rx = '#^'.preg_replace('/\\\\\{[^}]+\\\\\}/', '[^/]+', preg_quote($uri, '#')).'$#';
    $tested = isset($testRefsName[$r['name'] ?? '']) || (bool) array_filter($testRefsUri, fn ($u) => preg_match($rx, str_replace('#', 'x', $u)));
    $module = preg_match('#^/api/v\d+/(?:admin/)?([^/{]+)#', $uri, $mm) ? $mm[1] : (preg_match('#^/([^/{]+)#', $uri, $mm) ? $mm[1] : '/');
    $R[] = ['m' => implode('|', $methodsHttp), 'uri' => $uri, 'name' => $r['name'], 'action' => $r['action'], 'module' => $module, 'write' => $write,
        'layer' => $layer, 'roles' => $roles, 'tested' => $tested, 'exists' => $r['action'] === 'Closure' || isset($methods[$mkey]) || ! class_exists($ctrl) ? true : method_exists($ctrl, $act)];
    if ($r['action'] !== 'Closure' && str_contains($r['action'] ?? '', '@') && ! isset($methods[$mkey]) && class_exists($ctrl) && ! method_exists($ctrl, $act))
        $add('route_missing_action', ['file' => 'routes', 'line' => 0, 'detail' => "{$r['method']} $uri → {$r['action']} غير موجود"]);
    if (preg_match($frameworkRoute, $uri)) continue;
    if ($write && $layer === 'public') {
        $sensitive = array_values(array_filter($methods[$mkey]['rules'] ?? [], fn ($k) => preg_match('/(^|\\.)(employee_id|assigned_employee_id|warehouse_id|unit_price|price|discount|cost_price|status|is_admin|role_id)$/', $k)));
        if (! empty($methods[$mkey]['trusted_emp'])) {
            $sensitive = array_values(array_filter($sensitive, fn ($k) => ! preg_match('/(^|\\.)(employee_id|assigned_employee_id)$/', $k)));
        }
        if (! empty($methods[$mkey]['trusted_staff'])) {
            $sensitive = array_values(array_filter($sensitive, fn ($k) => ! preg_match('/(^|\\.)warehouse_id$/', $k)));
        }
        if ($sensitive) $add('public_sensitive_input', ['file' => $methods[$mkey]['file'], 'line' => $methods[$mkey]['line'], 'detail' => implode('|', $methodsHttp)." $uri يقبل من زائر غير مسجل: ".implode('، ', array_unique($sensitive))]);
    }
    if ($write && $layer === 'public' && ! preg_match($publicWriteOk, $uri)) $add('public_write', ['file' => 'routes', 'line' => 0, 'detail' => implode('|', $methodsHttp)." $uri → ".$r['action']]);
    if ($write && $layer === 'auth_only' && ! preg_match($selfService, $uri)) $add('auth_only_write', ['file' => $methods[$mkey]['file'] ?? 'routes', 'line' => $methods[$mkey]['line'] ?? 0, 'detail' => implode('|', $methodsHttp)." $uri — أي مستخدم مسجل يستطيع تنفيذها (لا دور ولا صلاحية وحدة ولا فحص داخل الدالة)"]);
    if ($write && ! $tested) $add('untested_write', ['file' => $methods[$mkey]['file'] ?? 'routes', 'line' => $methods[$mkey]['line'] ?? 0, 'detail' => implode('|', $methodsHttp)." $uri"]);
}

/* ---------------- method-level findings ---------------- */
$routeActions = array_flip(array_map(fn ($r) => str_replace('@', '::', $r['action'] ?? ''), $routes));
foreach ($methods as $k => $m) {
    if ($m['kind'] === 'controller' && $m['writes'] >= 3 && ! $m['tx'] && isset($routeActions[$k]))
        $add('writes_without_tx', ['file' => $m['file'], 'line' => $m['line'], 'detail' => "{$m['name']}() — {$m['writes']} عمليات كتابة دون معاملة (transaction)"]);
    if ($m['lines'] > 150 || $m['cc'] > 30)
        $add('complex_method', ['file' => $m['file'], 'line' => $m['line'], 'detail' => class_basename_($m['class'])."::{$m['name']}() — {$m['lines']} سطراً، تعقيد {$m['cc']}"]);
    if ($m['kind'] === 'service' && $m['visibility'] === 'public' && ! $m['static'] && $m['name'] !== '__construct'
        && ! preg_match('/(->|::)'.preg_quote($m['name'], '/').'\s*\(|[\'"]'.preg_quote($m['name'], '/').'[\'"]/', str_replace(file_get_contents("$root/{$m['file']}"), '', $allSrc))
        && substr_count(file_get_contents("$root/{$m['file']}"), $m['name'].'(') <= 1)
        $add('unused_service_method', ['file' => $m['file'], 'line' => $m['line'], 'detail' => class_basename_($m['class'])."::{$m['name']}() لا يُستدعى من أي مكان"]);
}

/* ---------------- assemble ---------------- */
$META = [
    'route_missing_action' => ['logic', 'critical', 'مسارات تشير إلى دالة غير موجودة', 'الطلب على هذا المسار ينتهي بخطأ 500.', 'إضافة الدالة أو حذف المسار.'],
    'public_write' => ['security', 'warning', 'عمليات كتابة متاحة دون تسجيل دخول (غير المتجر)', 'أي زائر يستطيع إنشاء أو تعديل أو حذف بيانات عبر هذه المسارات.', 'إضافة auth:sanctum والصلاحية المناسبة، أو التأكد أنها عامة عن قصد.'],
    'raw_sql_user_input' => ['security', 'critical', 'مدخلات المستخدم داخل SQL خام دون حماية', 'قيمة من الطلب تُلصق في نص SQL دون ربط أو قائمة بيضاء: ثغرة حقن SQL.', 'استخدام الربط (?) أو قائمة بيضاء أو cast.'],
    'raw_sql_interpolation' => ['security', 'info', 'SQL خام مبني من متغيرات داخلية', 'المتغيرات تعابير أو أسماء أعمدة يبنيها الكود نفسه (لا تصلها مدخلات المستخدم مباشرة). آمنة حالياً لكن أي تعديل يمرر مدخلات إليها يفتح ثغرة.', 'الإبقاء عليها ثابتة، وتفضيل الربط (?) عند وجود قيم.'],
    'public_sensitive_input' => ['security', 'warning', 'مسارات عامة تقبل حقولاً حساسة', 'زائر غير مسجل يستطيع تحديد الموظف المنسوب إليه الطلب (والعمولة)، أو المستودع، أو السعر/الخصم/الحالة.', 'تجاهل هذه الحقول للطلبات غير المسجلة أو اشتقاقها من الجلسة.'],
    'auth_only_write' => ['security', 'warning', 'عمليات كتابة تكفي فيها أي جلسة دخول', 'لا يوجد دور ولا صلاحية وحدة ولا فحص صلاحية داخل الدالة؛ أي مستخدم (حتى عميل المتجر إن كان له حساب) يمكنه تنفيذها.', 'إضافة RequireRole أو EnsureFeatureEnabled أو فحص داخل الدالة.'],
    'silent_catch' => ['reliability', 'warning', 'أخطاء تُبتلع بصمت', 'catch فارغ يُخفي الفشل: تبدو العملية ناجحة وهي لم تتم.', 'report($e) على الأقل، أو إرجاع رسالة.'],
    'unlogged_catch' => ['reliability', 'info', 'أخطاء تُعالج دون تسجيل', 'الكود يكمل بعد الخطأ دون report/Log؛ يصعب تتبع المشاكل لاحقاً.', 'إضافة report($e).'],
    'writes_without_tx' => ['reliability', 'warning', 'عدة عمليات كتابة في طلب واحد دون معاملة', 'إن فشلت خطوة في المنتصف بقيت الخطوات السابقة: بيانات نصف محفوظة.', 'تغليف الكتابات بـ DB::transaction (إن لم تكن الخدمات المستدعاة تفعل ذلك).'],
    'untested_write' => ['quality', 'info', 'عمليات كتابة بلا اختبار', 'لا يوجد اختبار يستدعي المسار؛ أي تغيير قد يكسره دون أن يُلاحَظ.', 'إضافة اختبار Feature للمسار.'],
    'complex_method' => ['quality', 'info', 'دوال كبيرة أو شديدة التعقيد', 'أكثر من 150 سطراً أو تعقيد دوري > 30: صعبة الفهم والاختبار ومصدر محتمل للأخطاء.', 'تقسيمها إلى دوال أصغر أو نقل المنطق إلى خدمة.'],
    'unused_service_method' => ['quality', 'info', 'دوال خدمات غير مستخدمة', 'دوال عامة لا يستدعيها أي كود أو اختبار أو واجهة — كود ميت يُربك القارئ.', 'حذفها أو توثيق سبب بقائها.'],
    'debug_leftover' => ['quality', 'warning', 'أوامر تصحيح متروكة', 'dd()/dump() توقف التنفيذ أو تطبع بيانات في الإنتاج.', 'حذفها.'],
    'env_outside_config' => ['reliability', 'warning', 'env() خارج ملفات الإعداد', 'بعد php artisan config:cache يعيد env() قيمة null خارج config/.', 'نقل القيمة إلى ملف config واستخدام config().'],
    'todo' => ['quality', 'info', 'ملاحظات TODO/FIXME', 'أعمال مؤجلة مذكورة في الكود.', 'مراجعتها.'],
    'parse_error' => ['logic', 'critical', 'ملفات لا يمكن تحليلها', 'خطأ نحوي يمنع تحميل الملف.', 'إصلاح الملف.'],
];
$checks = [];
foreach ($META as $id => [$cat, $sev, $title, $why, $fix]) {
    $items = $findings[$id] ?? [];
    usort($items, fn ($a, $b) => [$a['file'], $a['line']] <=> [$b['file'], $b['line']]);
    $checks[] = ['id' => $id, 'cat' => $cat, 'sev' => $items ? $sev : 'ok', 'title' => $title, 'why' => $why, 'fix' => $fix, 'count' => count($items),
        'items' => array_map(fn ($i) => ['table' => null, 'detail' => $i['detail'], 'loc' => $i['file'].($i['line'] ? ':'.$i['line'] : '')], array_slice($items, 0, 300))];
}

$layers = array_count_values(array_map(fn ($r) => $r['layer'], $R));
$writes = array_filter($R, fn ($r) => $r['write']);
$stats = [
    'routes' => count($R), 'write_routes' => count($writes),
    'tested_routes' => count(array_filter($R, fn ($r) => $r['tested'])), 'tested_writes' => count(array_filter($writes, fn ($r) => $r['tested'])),
    'layers' => $layers, 'classes' => count($classes), 'methods' => count($methods),
    'by_kind' => array_count_values(array_map(fn ($c) => $c['kind'], $classes)),
    'tests' => iterator_count($files('tests')),
];
$w = ['critical' => 12, 'warning' => 4, 'info' => 1, 'ok' => 0];
$score = max(0, 100 - array_sum(array_map(fn ($c) => $w[$c['sev']] * min(3, max(1, (int) ceil($c['count'] / 10))), $checks)));

// Function catalogue: services, commands, models, middleware fully; controllers' routed actions.
$catalogue = [];
foreach ($methods as $k => $m) {
    if ($m['name'] === '__construct') continue;
    if ($m['kind'] === 'controller' && ! isset($routeActions[$k])) continue;
    if ($m['kind'] === 'other') continue;
    if ($m['kind'] === 'model' && $m['visibility'] !== 'public') continue;
    $catalogue[] = ['c' => class_basename_($m['class']), 'k' => $m['kind'], 'n' => $m['name'], 'v' => $m['visibility'], 'p' => $m['params'], 'f' => $m['file'], 'l' => $m['line'],
        'loc' => $m['lines'], 'cc' => $m['cc'], 'd' => $m['doc'], 'w' => $m['writes'], 'tx' => $m['tx']];
}
$classDocs = [];
foreach ($classes as $fq => $c) if ($c['kind'] !== 'other') $classDocs[class_basename_($fq)] = ['k' => $c['kind'], 'f' => $c['file'], 'd' => $c['doc'], 'n' => $c['methods']];

file_put_contents($outFile, json_encode(['generated_at' => date('Y-m-d H:i'), 'score' => $score, 'stats' => $stats,
    'cats' => ['security' => 'الأمان والصلاحيات', 'logic' => 'سلامة المنطق', 'reliability' => 'الموثوقية ومعالجة الأخطاء', 'quality' => 'جودة الكود والاختبارات'],
    'checks' => $checks, 'routes' => $R, 'functions' => $catalogue, 'classes' => $classDocs], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
echo "ok\n";

function docSummary(?string $doc): string
{
    if (! $doc) return '';
    $lines = array_map(fn ($l) => trim(preg_replace('#^\s*(/\*\*|\*/|\*)\s?#', '', $l)), explode("\n", $doc));
    $text = trim(implode(' ', array_filter($lines, fn ($l) => $l !== '' && ! str_starts_with($l, '@'))));
    $first = preg_split('/(?<=[.!?؟])\s/u', $text, 2)[0] ?? $text;
    return mb_substr($first, 0, 220);
}
function class_basename_(string $fq): string { return substr(strrchr('\\'.$fq, '\\'), 1); }
