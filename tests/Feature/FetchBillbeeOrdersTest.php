<?php

use App\Facades\Billbee;
use BillbeeDe\BillbeeAPI\Billbee as BillbeeClient;
use BillbeeDe\BillbeeAPI\Config;
use Nyholm\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Swap the Billbee facade for a real v4 SDK client backed by an in-memory
 * PSR-18 transport that always returns the given JSON payload, so the command
 * never touches the network.
 *
 * @param  array<string, mixed>  $payload
 */
function fakeBillbeeOrders(array $payload): void
{
    $json = json_encode($payload, JSON_THROW_ON_ERROR);

    $http = new class($json) implements ClientInterface
    {
        public function __construct(private string $body) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            return new Response(200, ['Content-Type' => 'application/json'], $this->body);
        }
    };

    $client = new BillbeeClient(
        new Config(
            username: 'test',
            apiPassword: 'test',
            apiKey: 'test',
            requestsPerMinute: null,
        ),
        httpClient: $http,
    );

    Billbee::swap($client);
}

describe('billbee:orders', function () {
    beforeEach(function () {
        fakeBillbeeOrders([
            'Paging' => [
                'Page' => 1,
                'TotalPages' => 0,
                'TotalRows' => 0,
                'PageSize' => 100,
            ],
            'Data' => [],
        ]);
    });

    it('exits cleanly when no orders match the window', function () {
        $this->artisan('billbee:orders', ['--since-minutes' => 15])
            ->expectsOutputToContain('No orders to sync.')
            ->assertSuccessful();
    });

    it('does not report a critical error for an empty result set', function () {
        $this->artisan('billbee:orders', ['--since-minutes' => 15])
            ->doesntExpectOutputToContain('Critical error')
            ->assertSuccessful();
    });
});
