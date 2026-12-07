<?php

namespace Elcreator\aDolibarr\Sync;

use Elcreator\aDolibarr\Dolibarr\DolibarrClient;
use Elcreator\aDolibarr\Dolibarr\DolibarrException;
use Elcreator\aFina\Commerce\IdentityConflictException;
use Elcreator\aFina\Commerce\ProductProviderInterface;
use Elcreator\aFina\Commerce\SkuQuery;
use Elcreator\aFina\Mappings\MappingQuery;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Mappings\MappingSaved;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;

/**
 * SKU to Dolibarr product id. Precedence: an operator mapping (`product_sku`
 * domain, SKU to product id), then the stored reference of the commerce
 * product, then, if `autoLink` is on, Dolibarr's product with that exact ref.
 * An unknown SKU is a retryable `UNMAPPED_PRODUCT` failure item.
 */
final class ProductIdentity
{
    public const DOMAIN = 'product_sku';

    public function __construct(
        private DolibarrClient $client,
        private ExternalReferenceRepository $references,
        private MappingRepository $mappings,
        private ProductProviderInterface $products,
        private SyncScope $scope,
        private bool $autoLink = true,
    ) {
    }

    /**
     * @return int the Dolibarr product id
     * @throws SyncFailure
     */
    public function resolve(string $sku): int
    {
        $sku = trim($sku);

        if ($sku === '') {
            throw new SyncFailure('PRODUCT_SKU_MISSING', 'The order line has no SKU.');
        }

        try {
            $match = $this->products->resolveSku(new SkuQuery($sku));
        } catch (IdentityConflictException) {
            throw new SyncFailure('SKU_DUPLICATE_LOCAL', 'Several commerce products share this SKU; none was linked.');
        }

        $local = $match->found() ? $this->scope->reference('product', 'product', (string) $match->productId) : null;

        $mapped = $this->mappings->resolve(new MappingQuery(self::DOMAIN, $sku, $this->scope->connectionId, $this->scope->environment));

        if ($mapped !== null) {
            $id = (string) (is_array($mapped->value) ? ($mapped->value['id'] ?? '') : $mapped->value);

            if (ctype_digit($id) && (int) $id > 0) {
                return (int) $id;
            }
        }

        $existing = $local !== null ? $this->references->find($local) : null;

        if ($existing !== null) {
            return (int) $existing->externalId;
        }

        $id = $this->autoLink ? $this->findByRef($sku) : null;

        if ($id === null) {
            throw new SyncFailure('UNMAPPED_PRODUCT', 'No Dolibarr product is mapped to this SKU.', true, self::DOMAIN . ':' . $sku);
        }

        if ($local !== null) {
            $this->references->attach(new ReferenceBinding($local, (string) $id, ['sku' => $sku, 'matched_on' => 'ref']));
        }

        return $id;
    }

    /**
     * Requeues failure items after a SKU mapping of this connection is saved.
     *
     * @param callable(string $sku, MappingSaved $event): void $requeue only schedules work
     */
    public function requeueOnMapping(callable $requeue): void
    {
        $this->mappings->onSaved(function (MappingSaved $event) use ($requeue): void {
            if ($event->domain === self::DOMAIN && $event->connectionId === $this->scope->connectionId && $event->environment === $this->scope->environment) {
                $requeue($event->sourceKey, $event);
            }
        });
    }

    private function findByRef(string $sku): ?int
    {
        try {
            $product = $this->client->get('products/ref/' . rawurlencode($sku))->data;
        } catch (DolibarrException $e) {
            if ($e->errorCode === 'NOT_FOUND') {
                return null;
            }
            throw $e;
        }

        // Dolibarr compares refs case-insensitively; only an exact ref counts.
        return is_array($product) && ($product['ref'] ?? null) === $sku && (int) ($product['id'] ?? 0) > 0 ? (int) $product['id'] : null;
    }
}
