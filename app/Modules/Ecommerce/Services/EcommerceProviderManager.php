<?php

namespace App\Modules\Ecommerce\Services;

use App\Modules\Ecommerce\Contracts\EcommerceProviderInterface;
use App\Modules\Ecommerce\Providers\SallaProvider;
use App\Modules\Ecommerce\Providers\ShopifyProvider;
use App\Modules\Ecommerce\Providers\ZidProvider;
use InvalidArgumentException;

class EcommerceProviderManager
{
    /** @var array<string, EcommerceProviderInterface> */
    protected array $providers = [];

    public function __construct(
        SallaProvider $salla,
        ZidProvider $zid,
        ShopifyProvider $shopify
    ) {
        $this->providers[$salla->getProviderKey()] = $salla;
        $this->providers[$zid->getProviderKey()] = $zid;
        $this->providers[$shopify->getProviderKey()] = $shopify;
    }

    public function driver(string $provider): EcommerceProviderInterface
    {
        $key = strtolower(trim($provider));
        if (!isset($this->providers[$key])) {
            throw new InvalidArgumentException("Unsupported e-commerce provider [{$provider}].");
        }

        return $this->providers[$key];
    }

    public function marketplace(): array
    {
        return [
            [
                'key' => 'salla',
                'name' => 'Salla',
                'description' => 'Connect your Salla store to sync customers, orders, payments, and abandoned carts with WhatsApp automation.',
                'capabilities' => $this->driver('salla')->getCapabilities(),
            ],
            [
                'key' => 'zid',
                'name' => 'Zid',
                'description' => 'Connect your Zid store to synchronize customers, orders, payment statuses, and abandoned carts with WhatsApp automation.',
                'capabilities' => $this->driver('zid')->getCapabilities(),
            ],
            [
                'key' => 'shopify',
                'name' => 'Shopify',
                'description' => 'Connect your Shopify store via GraphQL Admin API to sync customers, orders, products, fulfillments, and abandoned checkouts with WhatsApp automation.',
                'capabilities' => $this->driver('shopify')->getCapabilities(),
            ],
        ];
    }
}
