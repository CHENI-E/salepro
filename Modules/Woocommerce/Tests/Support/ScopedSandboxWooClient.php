<?php
namespace Modules\Woocommerce\Tests\Support;

use Modules\Woocommerce\Contracts\WooCommerceClient;

/** Real REST calls, scoped to one disposable test order so sandbox fixtures do not cross-contaminate scans. */
final class ScopedSandboxWooClient implements WooCommerceClient
{
    public function __construct(private WooCommerceClient $client,private int $orderId) {}
    public function get(string $resource,array $parameters=[]): mixed
    {
        if ($resource==='orders') $parameters['include']=[$this->orderId];
        return $this->client->get($resource,$parameters);
    }
    public function post(string $resource,array $payload): mixed { return $this->client->post($resource,$payload); }
    public function put(string $resource,array $payload): mixed { return $this->client->put($resource,$payload); }
}
