<?php

declare(strict_types=1);

use App\BeforeAck\BuyLabel;
use App\BeforeAck\HttpCarrier;
use App\BeforeAck\Variant;
use App\BeforeAck\WorkerProbe;
use App\Kafka\Consumer;
use App\Kafka\Record;
use App\Kafka\Subscription;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Worker;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

[, $topic, $group, $variant, $phase, $port] = $argv;
$client = HttpClient::createForBaseUri('http://127.0.0.1:' . (int) $port, [
    'headers' => ['X-BA-Token' => getenv('BA_TOKEN')],
    'timeout' => 3,
    'max_redirects' => 0,
    'no_proxy' => '127.0.0.1',
]);
$handler = new BuyLabel(new HttpCarrier($client), Variant::from($variant));
// Use a private bus and dispatcher so the first worker can pause without blocking catalog imports.
$bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([Record::class => [$handler]]))]);
$dispatcher = new EventDispatcher();
$dispatcher->addSubscriber(new WorkerProbe($phase === 'first', STDOUT));

$worker = new Worker(['beforeack' => new Consumer(new Subscription($topic, $group))], $bus, $dispatcher);
$worker->run(['time_limit' => 55]);
