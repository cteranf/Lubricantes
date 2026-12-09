<?php

use App\Models\Order;
use App\Models\User;
use App\Services\InventoryReservationExpirationService;
use App\Services\OrderFulfillmentService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = DB::selectOne('SELECT DATABASE() AS db, CONNECTION_ID() AS id');
if ($db->db !== getenv('WEB_PICKUP_MYSQL_DATABASE') || ! preg_match('/^lubristore_pickup_[a-z0-9_]+_test$/', $db->db)) {
    throw new RuntimeException('Unsafe worker database');
}
Http::preventStrayRequests();
$order = Order::findOrFail($argv[1]);
$actor = User::findOrFail($argv[2]);
echo json_encode(['connection_id' => $db->id]).PHP_EOL;
flush();
try {
    $result = match ($argv[3]) {
        'pickup' => app(OrderFulfillmentService::class)->markAsPickedUp($order, $actor, null, true, 'cash'),
        'cancel' => app(OrderFulfillmentService::class)->cancelFulfillment($order, $actor, 'QA concurrent cancellation'),
        'expire' => app(InventoryReservationExpirationService::class)->expireOrder($order->id),
    };
    echo json_encode(['status' => 200, 'processed' => $result['processed'] ?? null]);
} catch (ValidationException $e) {
    echo json_encode(['status' => 422]);
} catch (HttpResponseException $e) {
    echo json_encode(['status' => $e->getResponse()->getStatusCode()]);
}
