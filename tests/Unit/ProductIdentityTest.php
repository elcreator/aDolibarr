<?php

use Elcreator\aDolibarr\Sync\ProductIdentity;
use Elcreator\aDolibarr\Sync\SyncFailure;
use Elcreator\aDolibarr\Sync\SyncScope;
use Elcreator\aFina\Commerce\IdentityConflictException;
use Elcreator\aFina\Commerce\ProductMatch;
use Elcreator\aFina\Commerce\ProductProviderInterface;
use Elcreator\aFina\Commerce\SkuQuery;
use Elcreator\aFina\Mappings\MappingChange;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Mappings\MappingSaved;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;

const ADOLIBARR_P = 'https://erp.example.test/api/index.php/products/ref/';

/** Commerce side: SKU to local product id; `DUP` is not unique. */
function adolibarrProvider(): ProductProviderInterface
{
    return new class implements ProductProviderInterface {
        public function resolveSku(SkuQuery $query): ProductMatch
        {
            return match ($query->sku) {
                'DUP' => throw new IdentityConflictException('two products'),
                'DEMO-SKU-1' => new ProductMatch('DEMO-SKU-1', '501', ProductMatch::PRODUCT, 'DEMO-SKU-1'),
                'NEW-SKU' => new ProductMatch('NEW-SKU', '502', ProductMatch::PRODUCT, 'NEW-SKU'),
                default => new ProductMatch($query->sku),
            };
        }
    };
}

function adolibarrProductIdentity(Factory $http, ?MappingRepository $mappings = null, bool $autoLink = true): ProductIdentity
{
    return new ProductIdentity(
        adolibarrClient($http),
        new ExternalReferenceRepository(),
        $mappings ?? new MappingRepository(),
        adolibarrProvider(),
        new SyncScope(ADOLIBARR_CONN),
        $autoLink,
    );
}

function adolibarrProductHttp(): Factory
{
    return adolibarrHttp([
        ADOLIBARR_P . 'DEMO-SKU-1' => adolibarrReplay('product-by-ref'),
        ADOLIBARR_P . '*' => adolibarrReplay('product-by-ref-not-found'),
    ]);
}

beforeEach(function () {
    adolibarrBoot();
});

it('links a SKU to the Dolibarr product with the same ref and remembers it', function () {
    $http = adolibarrProductHttp();
    $identity = adolibarrProductIdentity($http);

    expect($identity->resolve('DEMO-SKU-1'))->toBe(1)
        ->and($identity->resolve('DEMO-SKU-1'))->toBe(1);
    $http->assertSentCount(1);
    expect(DB::table('afina_external_refs')->where('entity_type', 'product')->where('local_id', '501')->value('external_id'))->toBe('1');
});

it('fails with UNMAPPED_PRODUCT for an unknown SKU and succeeds once the mapping is saved', function () {
    $mappings = new MappingRepository();
    $http = adolibarrProductHttp();
    $identity = adolibarrProductIdentity($http, $mappings);
    $requeued = [];
    $identity->requeueOnMapping(function (string $sku, MappingSaved $event) use (&$requeued) {
        $requeued[] = $sku;
    });

    try {
        $identity->resolve('NEW-SKU');
        $this->fail('expected a failure item');
    } catch (SyncFailure $e) {
        expect($e->errorCode)->toBe('UNMAPPED_PRODUCT')
            ->and($e->retryable)->toBeTrue()
            ->and($e->mappingKey)->toBe('product_sku:NEW-SKU');
    }

    $mappings->put(new MappingChange(ProductIdentity::DOMAIN, 'NEW-SKU', 9, ADOLIBARR_CONN, 'live'));

    expect($requeued)->toBe(['NEW-SKU'])
        ->and($identity->resolve('NEW-SKU'))->toBe(9);
});

it('requeues only for SKU mappings of its own connection', function () {
    $mappings = new MappingRepository();
    $identity = adolibarrProductIdentity(adolibarrProductHttp(), $mappings);
    $requeued = [];
    $identity->requeueOnMapping(function (string $sku) use (&$requeued) {
        $requeued[] = $sku;
    });

    $mappings->put(new MappingChange('warehouse', 'X', 3, ADOLIBARR_CONN, 'live'));
    $mappings->put(new MappingChange(ProductIdentity::DOMAIN, 'A', 3, 'other-connection', 'live'));

    expect($requeued)->toBe([]);
});

it('prefers an operator mapping over the automatic link', function () {
    $mappings = new MappingRepository();
    $mappings->put(new MappingChange(ProductIdentity::DOMAIN, 'DEMO-SKU-1', ['id' => 7], ADOLIBARR_CONN, 'live'));
    $http = adolibarrProductHttp();

    expect(adolibarrProductIdentity($http, $mappings)->resolve('DEMO-SKU-1'))->toBe(7);
    $http->assertNothingSent();
});

it('does not look in Dolibarr when automatic linking is off', function () {
    $http = adolibarrProductHttp();

    $e = adolibarrCaught(fn () => adolibarrProductIdentity($http, null, false)->resolve('DEMO-SKU-1'));
    expect($e)->toBeInstanceOf(SyncFailure::class)->and($e->errorCode)->toBe('UNMAPPED_PRODUCT');
    $http->assertNothingSent();
});

it('rejects a ref that differs only in case', function () {
    $http = adolibarrHttp([ADOLIBARR_P . '*' => adolibarrReplay('product-by-ref')]);

    $e = adolibarrCaught(fn () => adolibarrProductIdentity($http)->resolve('demo-sku-1'));
    expect($e)->toBeInstanceOf(SyncFailure::class)->and($e->errorCode)->toBe('UNMAPPED_PRODUCT');
});

it('fails on a duplicated shop SKU and on a missing SKU', function () {
    $identity = adolibarrProductIdentity(adolibarrProductHttp());

    $e = adolibarrCaught(fn () => $identity->resolve('DUP'));
    expect($e)->toBeInstanceOf(SyncFailure::class)->and($e->errorCode)->toBe('SKU_DUPLICATE_LOCAL')->and($e->retryable)->toBe(false);
    $e = adolibarrCaught(fn () => $identity->resolve('  '));
    expect($e)->toBeInstanceOf(SyncFailure::class)->and($e->errorCode)->toBe('PRODUCT_SKU_MISSING');
});

it('has an operator message for every failure code', function () {
    $lang = require adolibarrPath('lang/en/global.php');

    foreach (['CUSTOMER_AMBIGUOUS', 'CUSTOMER_IDENTITY_MISSING', 'OPERATION_UNKNOWN', 'OPERATION_FAILED', 'UNMAPPED_PRODUCT', 'SKU_DUPLICATE_LOCAL', 'PRODUCT_SKU_MISSING'] as $code) {
        $key = (new SyncFailure($code, 'x'))->messageKey();
        expect($lang)->toHaveKey(str_replace('aDolibarr::global.', '', $key));
    }
});
