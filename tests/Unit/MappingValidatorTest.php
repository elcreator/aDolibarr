<?php

require_once __DIR__ . '/../mcp.php';

use Carbon\Carbon;
use Elcreator\aDolibarr\Mcp\ADolibarrTool;
use Elcreator\aDolibarr\Mcp\Tools;
use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Admin\Operations as AfinaOperations;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Container\Container;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;

/**
 * D11: aDolibarr's check of a mapping value (aFina K28), the one used by the aFina manager form
 * and afina.mapping.save (both run AfinaOperations::mappingSave) and by adolibarr.mapping.save.
 */

beforeEach(function () {
    $this->app = adolibarrMcpBoot();
    $this->connection = adolibarrMcpConnection();
    $this->dolibarr = new AdolibarrMcpDolibarr();
    adolibarrMcpWire($this->app, $this->dolibarr->http);
});

afterEach(function () {
    Carbon::setTestNow();
    $_SESSION = [];
    AdolibarrTestCore::$loginUserId = 0;
    AdolibarrTestCore::$permissions = [];
});

/** What the aFina manager form and afina.mapping.save run. */
function adolibarrKernelSave(Container $app, string $connection, string $domain, string $value, array $extra = []): array|AdminFailure
{
    try {
        return (new AfinaOperations($app, Access::current(Access::MANAGER)))->mappingSave($extra + ['connection' => $connection, 'domain' => $domain, 'key' => 'K-1',
            'value' => $value, 'reason' => 'owner']);
    } catch (AdminFailure $e) {
        return $e;
    }
}

function adolibarrStoredMapping(string $domain): mixed
{
    $value = DB::table('afina_mappings')->where('domain', $domain)->value('target_value');

    return $value === null ? null : json_decode($value, true);
}

it('stores an existing product, voucher product and warehouse id as a number', function (string $domain, string $value, mixed $stored) {
    $saved = adolibarrKernelSave($this->app, $this->connection->id(), $domain, $value, str_starts_with($value, '{') ? ['json' => true] : []);

    expect($saved)->toBeArray()
        ->and(adolibarrStoredMapping($domain))->toBe($stored);
})->with([
    'product id' => ['product_sku', '17', 17],
    'voucher product with extra keys' => ['voucher_product', '{"id": "12", "vat_src_code": "MPV"}', ['id' => 12, 'vat_src_code' => 'MPV']],
    'warehouse' => ['warehouse', '1', 1],
    'payment type' => ['payment_method', '6', 6],
    'shipping method' => ['shipping_method', '1', 1],
    'tax rate' => ['tax_rate', '20', 20],
    'use of a single-purpose card' => ['voucher_use', '{"id": "12", "rate": 20}', ['id' => 12, 'rate' => 20]],
    'a decision about a card payment' => ['voucher_treatment', 'multi_purpose', 'multi_purpose'],
]);

it('refuses a treatment that is none and a voucher rate that is none, without asking Dolibarr', function (string $domain, string $value, string $message) {
    $refused = adolibarrKernelSave($this->app, $this->connection->id(), $domain, $value, str_starts_with($value, '{') ? ['json' => true] : []);

    expect($refused)->toBeInstanceOf(AdminFailure::class)
        ->and($refused->getMessage())->toContain($message)
        ->and(count($this->dolibarr->http->recorded()))->toBe(0)
        ->and(DB::table('afina_mappings')->count())->toBe(0);
})->with([
    'unknown is no decision' => ['voucher_treatment', 'unknown', 'single_purpose, multi_purpose, promotional, customer_credit, returned'],
    'a rate above 100' => ['voucher_use', '{"id": 12, "rate": 120}', 'percent from 0 to 100'],
]);

it('refuses a product ref with the id Dolibarr has for it, and saves nothing', function () {
    $refused = adolibarrKernelSave($this->app, $this->connection->id(), 'product_sku', 'VASE-STONE');
    $tool = adolibarrMcpCall(Tools\MappingSaveTool::class, ['connection' => $this->connection->id(), 'domain' => 'product_sku', 'key' => 'K-1', 'value' => 'VASE-STONE', 'reason' => 'x']);

    expect($refused)->toBeInstanceOf(AdminFailure::class)
        ->and($refused->error)->toBe('afina.mapping_invalid')
        ->and($refused->getMessage())->toBe('Enter the numeric Dolibarr id, not the ref or code: product 8 has the ref or code VASE-STONE.')
        ->and($refused->extra['suggested_value'])->toBe(8)
        ->and($tool['data'])->toMatchArray(['error' => 'afina.mapping_invalid', 'suggested_value' => 8])
        ->and($tool['json'])->not->toContain(ADOLIBARR_MCP_MARKER)
        ->and(DB::table('afina_mappings')->count())->toBe(0);
});

it('refuses ids Dolibarr does not have and codes typed instead of a payment type id', function (string $domain, string $value, string $message, mixed $suggested) {
    $refused = adolibarrKernelSave($this->app, $this->connection->id(), $domain, $value);

    expect($refused)->toBeInstanceOf(AdminFailure::class)
        ->and($refused->error)->toBe('afina.mapping_invalid')
        ->and($refused->getMessage())->toBe($message)
        ->and($refused->extra['suggested_value'] ?? null)->toBe($suggested)
        ->and(DB::table('afina_mappings')->count())->toBe(0);
})->with([
    'unknown product' => ['product_sku', '99', 'Dolibarr has no product with id 99. Find it with adolibarr.lookup (type product).', null],
    'unknown payment type' => ['payment_method', '999', 'Dolibarr has no payment_type with id 999. Find it with adolibarr.lookup (type payment_type).', null],
    'payment code' => ['payment_method', 'CB', 'Enter the numeric Dolibarr id, not the ref or code: payment_type 6 has the ref or code CB.', 6],
    'unknown name' => ['product_sku', 'Demo mug', 'A product_sku value is the Dolibarr id (adolibarr.lookup type product), or JSON {"id": 12, ...}.', null],
    'tax rate' => ['tax_rate', '120', 'A tax_rate value is a percent from 0 to 100, such as 20.', null],
]);

it('saves nothing and says so when Dolibarr cannot be reached', function () {
    $this->dolibarr->override['GET products/17'] = static fn (Request $r) => throw new ConnectionException('cURL error 28: timed out');
    $failed = adolibarrKernelSave($this->app, $this->connection->id(), 'product_sku', '17');
    $tool = adolibarrMcpCall(Tools\MappingSaveTool::class, ['connection' => $this->connection->id(), 'domain' => 'product_sku', 'key' => 'K-1', 'value' => '17', 'reason' => 'x']);

    expect($failed)->toBeInstanceOf(AdminFailure::class)
        ->and($failed->error)->toBe('afina.mapping_unchecked')
        ->and($failed->status)->toBe(503)
        ->and($failed->extra['reason'])->toBe('unavailable')
        ->and($tool['data']['error'])->toBe('afina.mapping_unchecked')
        ->and(DB::table('afina_mappings')->count())->toBe(0);
});

it('reports a refused key or missing right as a rights problem, not as an outage', function (int $status) {
    $this->dolibarr->override['GET products/17'] = static fn (Request $r) => AdolibarrMcpDolibarr::json(['error' => ['code' => $status, 'message' => 'denied ' . ADOLIBARR_MCP_MARKER]], $status);
    $failed = adolibarrKernelSave($this->app, $this->connection->id(), 'product_sku', '17');

    expect($failed)->toBeInstanceOf(AdminFailure::class)
        ->and($failed->error)->toBe('afina.mapping_unchecked')
        ->and($failed->extra['reason'])->toBe('permission_denied')
        ->and($failed->getMessage())->toContain('lacks a right')->not->toContain('Try again when')->not->toContain(ADOLIBARR_MCP_MARKER)
        ->and(DB::table('afina_mappings')->count())->toBe(0);
})->with([401, 403]);

it('reads Dolibarr only for id domains, and a dictionary once per check', function () {
    $tax = adolibarrKernelSave($this->app, $this->connection->id(), 'tax_code', '{"rate": 10, "vat_src_code": "RED"}', ['json' => true]);
    $afterTax = count($this->dolibarr->http->recorded());
    $code = adolibarrKernelSave($this->app, $this->connection->id(), 'payment_method', 'CHQ');
    $paths = array_map(static fn (array $pair) => (string) parse_url($pair[0]->url(), PHP_URL_PATH), $this->dolibarr->http->recorded()->all());

    expect($tax)->toBeArray()
        ->and($afterTax)->toBe(0)
        ->and($code->extra['suggested_value'])->toBe(7)
        ->and($paths)->toBe(['/api/index.php/setup/dictionary/payment_types']);
});

it('checks with a manager who may save, and keeps the stored value of other domains as typed', function () {
    adolibarrMcpAs(ADOLIBARR_MCP_MANAGER, [Permissions::VIEW, Permissions::MANAGE]);
    $saved = adolibarrKernelSave($this->app, $this->connection->id(), 'customer', 'anything');

    expect($saved)->toBeArray()
        ->and(adolibarrStoredMapping('customer'))->toBe('anything')
        ->and($this->dolibarr->http->recorded())->toHaveCount(0);
});
