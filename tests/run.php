<?php
// tests/run.php: runs in a Paymenter with this extension in place. Datalix is played by this file, everything is rolled back at the end.
// Started by tests/run.sh.
chdir('/app');
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Helpers\ExtensionHelper;
use App\Models\{Extension, Order, Product, Service, User};
use Illuminate\Support\Facades\{Cache, DB, Http, Queue};
use Illuminate\Support\{Carbon, Sleep};
use Paymenter\Extensions\Servers\Datalix\{Keeper, Refused, Unsure};
use Paymenter\Extensions\Servers\Datalix\Models\Machine;

$good = $bad = 0;
function is(string $what, mixed $want, mixed $got): void
{
    global $good, $bad;
    if ($want === $got) { $good++; return; }
    $bad++; echo "WRONG  $what: wanted ".json_encode($want).', got '.json_encode($got)."\n";
}
function throws(string $what, string $class, callable $do): void
{
    try { $do(); is($what, $class, 'nothing'); } catch (Throwable $e) { is($what, $class, $e::class); if ($e::class !== $class) echo '       '.$e->getMessage()."\n"; }
}

/** Datalix as its description says it is. */
final class Fake
{
    public array $services = []; public array $orders = []; public array $asked = []; public float $spent = 0; public ?string $trouble = null;

    public function __invoke($request)
    {
        $path = substr(parse_url($request->url(), PHP_URL_PATH), 4); $method = $request->method();
        $data = collect($request->isMultipart() ? $request->data() : [])->mapWithKeys(fn ($p) => [$p['name'] => $p['contents']])->all();
        $this->asked[] = "$method $path";
        if ($request->header('Authorization')[0] !== 'Bearer test-key') return Http::response(['error' => 'Invalid session'], 401);
        if (str_contains($request->url(), 'token=')) return Http::response([], 500);
        $trouble = $this->trouble; $pays = $method === 'POST' && str_contains($path, 'reseller/');
        if ($trouble === 'lost before' && $pays) throw new Illuminate\Http\Client\ConnectionException('gone');
        if ($trouble && str_starts_with($trouble, 'no ') && $pays) return Http::response(['error' => 'Nein', 'error_code' => substr($trouble, 3)], 406);
        $answer = $this->answer($method, $path, $data);
        if ($trouble === 'lost after' && $pays) throw new Illuminate\Http\Client\ConnectionException('gone');
        if ($trouble === 'broken after' && $pays) return Http::response('<html>', 502);
        return $answer;
    }

    private function answer(string $method, string $path, array $data)
    {
        if (preg_match('~^/?reseller/order/(kvm|gameserver|s3|nextcloud)/~', $path)) {
            if ((int) ($data['days'] ?? 0) < 30 || $data['days'] > 360) return Http::response(['error_code' => 'orderInvalidRuntime'], 406);
            $name = $data['externalid'] ?? null;
            if ($name && isset($this->orders[$name])) return Http::response(['id' => $this->orders[$name]]);
            $id = (string) Str::uuid(); $this->spent += $data['days'];
            $this->services[$id] = ['end' => now()->timestamp + 86400 * $data['days'], 'state' => 'running', 'data' => $data]; if ($name) $this->orders[$name] = $id;
            return Http::response(['id' => $id]);
        }
        if (preg_match('~^/?reseller/extend/service/(.+)$~', $path, $m)) {
            if ((int) $data['days'] < 15) return Http::response(['error' => 'x'], 406);
            $s = &$this->services[$m[1]]; $s['end'] = max($s['end'], now()->timestamp) + 86400 * $data['days']; $this->spent += $data['days'];
            return Http::response(['id' => $m[1]]);
        }
        if (preg_match('~^/?service/([0-9a-f-]+)(?:/(.*))?$~', $path, $m)) {
            if (! isset($this->services[$m[1]])) return Http::response(['error' => ''], 404);
            $s = &$this->services[$m[1]]; $do = $m[2] ?? '';
            if ($do === '') return Http::response(['service' => ['expire_at' => $s['end'], 'minterm' => 0, 'deletedone' => 0], 'product' => ['user' => 'root', 'password' => 'geheim-123', 'cores' => 4, 'memory' => 8192, 'disk' => 51200]]);
            if ($do === 'status') return Http::response(['status' => $s['state']]);
            if ($do === 'ip') return Http::response(['ipv4' => [['ip' => '203.0.113.7', 'rdns' => 'old.example.com']], 'ipv6' => []]);
            if ($do === 'os') return Http::response(['os' => [['id' => '0ebd6527-57c9-48b5-b5b5-ce4b97fba670', 'displayname' => 'Debian 13']]]);
            if (in_array($do, ['start', 'restart'])) $s['state'] = 'running';
            if (in_array($do, ['stop', 'shutdown'])) $s['state'] = 'stopped';
            $s['did'][] = "$method $do".($data ? ' '.json_encode($data) : '');
            return Http::response([]);
        }
        if (str_ends_with($path, 'packet/list')) return Http::response([['type' => 'kvmpackage', 'id' => 'aaaaaaaa-1111', 'displayname' => 'VPS S', 'price' => '5.99', 'cores' => 4, 'memory' => 8192, 'city' => 'Frankfurt', 'active' => 1], ['type' => 'objectstoragepackage', 'id' => 'bbbbbbbb-1111', 'displayname' => 'S3', 'price' => 3, 'soldout' => 1]]);
        if (str_ends_with($path, '/os')) return Http::response([['id' => 'cccccccc-1111', 'displayname' => 'Debian 13']]);
        if (str_ends_with($path, 'gameserver/all')) return Http::response([['id' => 'dddddddd-1111', 'displayname' => 'Minecraft', 'versions' => [['id' => 'eeeeeeee-1111', 'version' => '26.4.1']]], ['id' => 'dddddddd-2222', 'displayname' => 'Not sold', 'versions' => []]]);
        if (str_ends_with($path, 'reseller/gameserver')) return Http::response([['id' => 'dddddddd-1111']]);
        if (str_contains($path, 'gameserver/packages/')) return Http::response([['id' => 'ffffffff-1111', 'memory' => 4096, 'slots' => 0, 'priceperunit' => '4.00']]);
        return Http::response(['error' => 'unknown'], 404);
    }

    public function count(string $part): int { return count(array_filter($this->asked, fn ($a) => str_contains($a, $part))); }
}

// A new table ends a transaction in some databases, so it comes first.
if (! Schema::hasTable('ext_datalix_machines')) (new Paymenter\Extensions\Servers\Datalix\Datalix([]))->installed();
DB::beginTransaction();
// What waits for the end of an answer runs once, as in a real shop, and not again after each of the next ones.
Illuminate\Support\Facades\Event::listen(Illuminate\Foundation\Events\Terminating::class, fn () => (function () { [$all, $this->terminatingCallbacks] = [$this->terminatingCallbacks, []]; foreach ($all as $one) $this->call($one); })->call(app()));
$code = 1;
try {
    Queue::fake(); Sleep::fake(); Cache::flush(); Illuminate\Support\Facades\Mail::fake(); Illuminate\Support\Facades\Notification::fake();
    $far = new Fake; Http::fake(fn ($r) => $far($r)); Http::preventStrayRequests();
    Carbon::setTestNow(Carbon::parse('2027-01-10 12:00:00'));

    $server = App\Models\Server::create(['name' => 'Datalix test', 'extension' => 'Datalix', 'type' => 'server', 'enabled' => true]);
    $server->settings()->create(['key' => 'apikey', 'type' => 'string', 'encrypted' => true, 'value' => 'test-key']);
    $server->settings()->create(['key' => 'grace', 'value' => '0', 'type' => 'string']);
    $boot = ExtensionHelper::getExtension('server', 'Datalix', $server->settings); $boot->boot();
    $person = fn () => User::create(['first_name' => 'T', 'last_name' => 'T', 'email' => Str::random(12).'@example.com', 'password' => Str::random(30), 'email_verified_at' => now()]); $user = $person(); $other = $person();
    $category = App\Models\Category::first() ?? App\Models\Category::create(['name' => 'T', 'slug' => 't-'.Str::random(6)]);
    $make = function (array $settings, array $said, string $unit = 'month', string $type = 'recurring', int $quantity = 1) use ($server, $user, $category) {
        $product = Product::create(['name' => 'P', 'slug' => 'p-'.Str::lower(Str::random(8)), 'category_id' => $category->id, 'server_id' => $server->id, 'stock' => null]);
        foreach ($settings as $k => $v) $product->settings()->create(['key' => $k, 'value' => $v, 'type' => 'string']);
        $plan = $product->plans()->create(['name' => 'x', 'type' => $type, 'billing_period' => 1, 'billing_unit' => $unit]);
        $currency = App\Models\Currency::first()->code;
        $order = Order::create(['user_id' => $user->id, 'currency_code' => $currency]);
        $service = Service::withoutEvents(fn () => Service::create(['order_id' => $order->id, 'product_id' => $product->id, 'plan_id' => $plan->id, 'user_id' => $user->id, 'currency_code' => $currency, 'price' => 9, 'quantity' => $quantity, 'status' => 'pending']));
        foreach ($said as $k => $v) $service->properties()->create(['key' => $k, 'name' => $k, 'value' => $v]);
        return $service->fresh();
    };
    $pay = function (Service $s) { (new App\Services\Service\RenewServiceService)->handle($s->fresh()); };
    $kvm = ['kind' => 'kvm', 'package' => 'aaaaaaaa-1111', 'ipcount' => '1', 'trafficcount' => '1', 'domain' => 'servers.example.com']; $os = ['os' => 'cccccccc-1111'];

    // Settings and what a customer is asked.
    is('key works', true, $boot->testConfig());
    $fields = collect($boot->getProductConfig(['kind' => 'kvm']))->keyBy('name');
    is('kvm package line', 'VPS S, 4 cores, 8 GB, Frankfurt, 5.99 EUR a month', $fields['package']['options']['aaaaaaaa-1111']);
    is('sold out is said', true, str_contains(collect($boot->getProductConfig(['kind' => 's3']))->keyBy('name')['package']['options']['bbbbbbbb-1111'], 'sold out'));
    $games = collect($boot->getProductConfig(['kind' => 'game', 'game' => 'dddddddd-1111']))->keyBy('name');
    is('only games we may sell', ['dddddddd-1111' => 'Minecraft'], $games['game']['options']);
    is('sizes of a game', '4 GB, 4.00 EUR', $games['package']['options']['ffffffff-1111']);
    $service = $make($kvm, $os);
    is('systems at the checkout', ['cccccccc-1111' => 'Debian 13'], $boot->getCheckoutConfig($service->product, [], $kvm)[0]['options']);
    is('versions at the checkout', ['eeeeeeee-1111' => '26.4.1'], $boot->getCheckoutConfig($service->product, [], ['kind' => 'game', 'game' => 'dddddddd-1111'])[0]['options']);
    $wrong = new Paymenter\Extensions\Servers\Datalix\Datalix(['apikey' => 'nope']);
    is('wrong key is said', true, is_string($wrong->testConfig()));

    // Ordering.
    ExtensionHelper::createServer($service); $m = Machine::of($service); is("the page is known by its name", Paymenter\Extensions\Servers\Datalix\Livewire\Machine::class, app("livewire")->new("datalix.machine")::class);
    is('ordered', Machine::RUNNING, $m->state); is('one server there', 1, count($far->services));
    is('days up to the end of the month that is paid', 32, (int) $far->services[$m->datalix_id]['data']['days']);
    is('own host name', "s{$service->id}.servers.example.com", $far->services[$m->datalix_id]['data']['hostname']);
    ExtensionHelper::createServer($service); is('again makes no second', 1, count($far->services));
    is('no key in the address', 0, $far->count('token='));

    $lost = $make($kvm, $os); $far->trouble = 'lost after'; throws('silence is passed on', Unsure::class, fn () => ExtensionHelper::createServer($lost));
    is('server exists there', 2, count($far->services)); is('still ordering here', Machine::ORDERING, Machine::of($lost)->state);
    $far->trouble = null; Carbon::setTestNow(now()->addMinutes(16)); Keeper::sweep();
    is('found again', Machine::RUNNING, Machine::of($lost)->state); is('and none twice', 2, count($far->services));

    $none = $make($kvm, $os); $far->trouble = 'no creditlimitreached'; throws('no credit', Refused::class, fn () => ExtensionHelper::createServer($none));
    is('waits for credit', [Machine::ORDERING, 'creditlimitreached'], [Machine::of($none)->state, Machine::of($none)->note]);
    $far->trouble = null; Carbon::setTestNow(now()->addMinutes(16)); Keeper::sweep(); is('goes on by itself', Machine::RUNNING, Machine::of($none)->state);
    $stuck = $make($kvm, $os); $far->trouble = 'no orderExternalIdNoService'; throws('unclear order', Refused::class, fn () => ExtensionHelper::createServer($stuck));
    $far->trouble = null; Carbon::setTestNow(now()->addMinutes(16)); $before = count($far->services); Keeper::sweep(); is('needs a person', [Machine::STUCK, $before], [Machine::of($stuck)->state, count($far->services)]);
    throws('more than one piece', Exception::class, fn () => ExtensionHelper::createServer($make($kvm, $os, quantity: 3)));
    throws('a single payment', Exception::class, fn () => ExtensionHelper::createServer($make($kvm, $os, type: 'one-time')));
    throws('no system chosen', Exception::class, fn () => ExtensionHelper::createServer($make($kvm, [])));
    throws('a path as a system', Exception::class, fn () => ExtensionHelper::createServer($make($kvm, ['os' => '../../x'])));
    $weekly = $make($kvm, $os, 'week'); ExtensionHelper::createServer($weekly); is('never under 30 days', 30, (int) $far->services[Machine::of($weekly)->datalix_id]['data']['days']);
    foreach ([['kind' => 'game', 'game' => 'dddddddd-1111', 'package' => 'ffffffff-1111', 'x' => ['version' => 'eeeeeeee-1111']], ['kind' => 'nextcloud', 'package' => 'bbbbbbbb-2222', 'x' => ['domain' => 'Cloud.Example.com']], ['kind' => 's3', 'package' => 'bbbbbbbb-1111', 'tbcount' => '2', 'x' => []]] as $one) {
        $x = $one['x']; unset($one['x']); $s = $make($one, $x); ExtensionHelper::createServer($s); $d = $far->services[Machine::of($s)->datalix_id]['data'];
        is('order of '.$one['kind'], match ($one['kind']) { 'game' => 'eeeeeeee-1111', 'nextcloud' => 'cloud.example.com', 's3' => '2' }, $d[match ($one['kind']) { 'game' => 'version', 'nextcloud' => 'domain', 's3' => 'tbcount' }]);
    }

    // Renewing: the part where money could be lost.
    Carbon::setTestNow(Carbon::parse('2027-02-01 09:00:00'));
    $r = $make($kvm, $os); $pay($r); ExtensionHelper::createServer($r->fresh()); $m = Machine::of($r); $id = $m->datalix_id; $end = fn () => $far->services[$id]['end'];
    is('paid until in the shop', '2027-03-01', $r->fresh()->expires_at->toDateString()); is('lasts there at least as long', true, $end() >= $r->fresh()->expires_at->timestamp);
    $spent = $far->spent; Keeper::keep($m); Keeper::sweep(); is('nothing is paid without need', $spent, $far->spent);
    Queue::fake(); Carbon::setTestNow(Carbon::parse('2027-02-25 09:00:00')); $pay($r);
    is("a renewal is noticed", true, Queue::pushed(Paymenter\Extensions\Servers\Datalix\Jobs\Keep::class)->isNotEmpty());
    Keeper::keep($m->refresh()); $want = $r->fresh()->expires_at; is('renewed', [true, true], [$end() >= $want->timestamp, $end() < $want->timestamp + 5 * 86400]);
    $spent = $far->spent; Keeper::keep($m->refresh()); Keeper::sweep(); is('and only once', $spent, $far->spent);

    Carbon::setTestNow(Carbon::parse('2027-03-28 09:00:00')); $pay($r); $spent = $far->spent; $far->trouble = 'lost after'; Keeper::keep($m->refresh()); $far->trouble = null; $paid = $far->spent - $spent;
    is('paid there, silence here', true, $paid > 0 && $m->refresh()->sent_until !== null);
    Carbon::setTestNow(now()->addMinutes(15)); Keeper::sweep(); is('looked up instead of paid twice', [$spent + $paid, null], [$far->spent, $m->refresh()->sent_until]);

    Carbon::setTestNow(Carbon::parse('2027-04-28 09:00:00')); $pay($r); $spent = $far->spent; $far->trouble = 'lost before'; Keeper::keep($m->refresh()); $far->trouble = null; is('nothing arrived', $spent, $far->spent);
    Carbon::setTestNow(now()->addMinutes(2)); Keeper::keep($m->refresh()); is('no hurry after a silence', $spent, $far->spent);
    Carbon::setTestNow(now()->addMinutes(15)); Keeper::sweep(); is('then once more', true, $far->spent > $spent && $end() >= $r->fresh()->expires_at->timestamp);

    Carbon::setTestNow(Carbon::parse('2027-05-29 09:00:00')); $pay($r); $spent = $far->spent; $far->trouble = 'lost before';
    for ($i = 0; $i < 6; $i++) { Keeper::keep($m->refresh()); Carbon::setTestNow(now()->addMinutes(15)); }
    $far->trouble = null; is('stops and calls a person', [Machine::STUCK, $spent], [$m->refresh()->state, $far->spent]);
    $m->update(['state' => Machine::RUNNING, 'tries' => 0]); Keeper::keep($m->refresh()); is('goes on after "Try again"', true, $end() >= $r->fresh()->expires_at->timestamp);

    // Not paid, paid late, ended.
    $r->fresh()->update(['status' => 'suspended']); ExtensionHelper::suspendServer($r->fresh()); is('stopped and closed', ['stopped', true], [$far->services[$id]['state'], $m->refresh()->held]);
    Carbon::setTestNow(Carbon::parse('2027-07-03 09:00:00')); $spent = $far->spent; Keeper::keep($m->refresh()); Keeper::sweep(); is('nobody pays for who does not pay', $spent, $far->spent);
    ExtensionHelper::unsuspendServer($r->fresh()); $r->fresh()->update(['status' => 'active', 'expires_at' => now()->addMonth()]); Keeper::keep($m->refresh());
    is('paid late: longer and on', ['running', false, true], [$far->services[$id]['state'], $m->refresh()->held, $end() >= $r->fresh()->expires_at->timestamp]);
    ExtensionHelper::terminateServer($r->fresh()); $r->fresh()->update(['status' => 'cancelled']); is('ended', ['stopped', Machine::ENDED], [$far->services[$id]['state'], $m->refresh()->state]);
    is('automatic renewal off', true, in_array('DELETE autorenew/credit', $far->services[$id]['did'], true));
    Carbon::setTestNow(now()->addMonths(2)); $spent = $far->spent; Keeper::sweep(); is('never paid again', $spent, $far->spent);
    $r->fresh()->update(['status' => 'pending', 'expires_at' => null]); ExtensionHelper::createServer($r->fresh()); is('ordered anew has a new name', [2, true], [Machine::of($r)->attempt, Machine::of($r)->datalix_id !== $id]);
    $gone = Machine::of($r); $r->fresh()->update(['status' => 'active', 'expires_at' => now()->addMonths(3)]); unset($far->services[$gone->datalix_id]); Keeper::keep($gone); is('gone is seen', Machine::GONE, $gone->refresh()->state);

    // The page of the customer.
    Cache::flush(); $p = $make($kvm, $os); $pay($p); ExtensionHelper::createServer($p->fresh()); $p = $p->fresh(); $pid = Machine::of($p)->datalix_id;
    $class = Paymenter\Extensions\Servers\Datalix\Livewire\Machine::class; $see = fn ($who) => Livewire\Livewire::actingAs($who)->test($class, ['service' => $p]);
    $status = fn ($t) => (fn () => $this->lastState)->call($t)->getResponse()->getStatusCode(); $page = $see($user); $html = $page->html();
    is('page shows the server', [true, true, false], [str_contains($html, '203.0.113.7'), str_contains($html, 'root'), str_contains($html, 'geheim-123')]);
    is('nothing secret in what the browser holds', [false, false], [str_contains(json_encode($page->snapshot).$html, 'test-key'), str_contains(json_encode($page->snapshot), 'geheim')]);
    is('password on wish', true, str_contains($page->call('reveal')->html(), 'geheim-123')); $page->call('reveal');
    $page->call('press', 'restart'); is('restart arrives', true, in_array('POST restart', $far->services[$pid]['did'], true));
    $did = count($far->services[$pid]['did']); $page->call('press', 'hide'); $page->call('press', '../x'); is('only four switches', $did, count($far->services[$pid]['did']));
    $page->set('names', ['203_0_113_7' => 'mail.example.org'])->call('name', '203.0.113.7'); is('name of the address', true, in_array('POST ip/203.0.113.7/rdns {"rdns":"mail.example.org"}', $far->services[$pid]['did'], true));
    $did = count($far->services[$pid]['did']); $page->call('name', '203.0.113.8'); $page->set('names', ['203_0_113_7' => 'x y'])->call('name', '203.0.113.7'); is('not for others, not wrong ones', $did, count($far->services[$pid]['did']));
    $page->set('os', '0ebd6527-57c9-48b5-b5b5-ce4b97fba670')->call('again'); is('no new system without a yes', $did, count($far->services[$pid]['did']));
    $page->set('os', 'cccccccc-1111')->set('sure', true)->call('again'); is('no system that is not offered', $did, count($far->services[$pid]['did']));
    $page->set('os', '0ebd6527-57c9-48b5-b5b5-ce4b97fba670')->set('sure', true)->call('again'); is('new system', $did + 1, count($far->services[$pid]['did']));
    is('nobody else sees it', true, in_array($status($see($other)), [403, 404], true));
    try { $page->set('id', 1); is('the number cannot be changed', 'refused', 'taken'); } catch (Throwable $e) { is('the number cannot be changed', true, str_contains($e::class, 'Locked')); }
    $p->update(['status' => 'suspended']); is('closed while not paid', 404, $status($see($user)));
    foreach (['ar', 'de', 'fr', 'es', 'ru', 'zh'] as $l) { app()->setLocale($l); is("words $l", true, __('datalix::t.start') !== 'Start' && ! str_contains(__('datalix::t.start'), '::')); }
    $code = $bad ? 1 : 0;
} catch (Throwable $e) {
    echo 'STOPPED '.$e::class.': '.$e->getMessage()."\n".$e->getFile().':'.$e->getLine()."\n".implode("\n", array_slice(explode("\n", $e->getTraceAsString()), 0, 8))."\n";
} finally {
    while (DB::transactionLevel()) DB::rollBack();
    Cache::flush();
}
echo "$good right, $bad wrong\n";
exit($code);
