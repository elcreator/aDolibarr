<?php

use Elcreator\aDolibarr\aDolibarrServiceProvider;
use Elcreator\aDolibarr\Capabilities\DolibarrCapabilities;
use Elcreator\aDolibarr\Invoices\InvoiceGate;
use Elcreator\aFina\Capabilities\CapabilityArea;
use Elcreator\aFina\Capabilities\CapabilityDeclaration;
use Elcreator\aFina\Capabilities\CapabilityLevel;
use Elcreator\aFina\Capabilities\CapabilityQuery;
use Elcreator\aFina\Capabilities\CapabilityReason;
use Elcreator\aFina\Capabilities\CapabilityRegistry;
use Elcreator\aFina\Capabilities\Testing\EvidenceCheck;
use Elcreator\aFina\Capabilities\TransactionType;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Finance\Internal\CaptureTreatment;

if (!class_exists(CapabilityRegistry::class)) {
    return;
}

/** A Dolibarr connection as the registry sees it. */
function adolibarrCapabilityConnection(string $status = 'active'): ConnectionInterface
{
    return new class ($status) implements ConnectionInterface {
        public function __construct(private string $status)
        {
        }

        public function id(): string { return 'c1'; }
        public function provider(): string { return 'dolibarr'; }
        public function type(): string { return 'connector'; }
        public function environment(): string { return 'live'; }
        public function accountKey(): string { return 'acc'; }
        public function status(): string { return $this->status; }
        public function capabilities(): array { return []; }
    };
}

beforeEach(function () {
    $this->app = adolibarrBoot();
    $this->app->singleton(CapabilityRegistry::class, fn () => new CapabilityRegistry());
});

it('registers the declaration when the registry appears, and invoicing is external only with the manual route', function () {
    (new aDolibarrServiceProvider($this->app))->register();
    $registry = $this->app->make(CapabilityRegistry::class);
    $answer = $registry->declared('dolibarr', new CapabilityQuery(CapabilityArea::INVOICE, TransactionType::SALE));

    expect($answer->level)->toBe(CapabilityLevel::EXTERNAL_ONLY)
        ->and($answer->manualRoute)->toBe('Issue the invoice in Dolibarr; aDolibarr follows it.')
        ->and($registry->error('dolibarr'))->toBeNull();
});

it('registers the declaration also when the registry was resolved before the provider', function () {
    $registry = $this->app->make(CapabilityRegistry::class);
    (new aDolibarrServiceProvider($this->app))->register();

    expect($registry->declaration('dolibarr'))->not->toBeNull()
        ->and($registry->error('dolibarr'))->toBeNull();
});

it('declares payment and read-back as assisted, simulated, with the limits of the export doc', function () {
    $declaration = DolibarrCapabilities::declaration();

    foreach ([CapabilityArea::PAYMENT, CapabilityArea::READ_BACK] as $area) {
        $line = collect($declaration->capabilities)->first(fn ($c) => $c->area === $area);

        expect($line->transaction)->toBe(TransactionType::SALE)
            ->and($line->level)->toBe(CapabilityLevel::ASSISTED)
            ->and($line->evidence->against)->toBe('simulated')
            ->and(implode(' ', $line->limits))->toContain('assumed')->toContain('general ledger')->toContain('never zero');
    }
});

it('declares gift cards used to pay as assisted, simulated, and says what it leaves to a person', function () {
    $lines = array_values(array_filter(DolibarrCapabilities::declaration()->capabilities, static fn ($c) => $c->area === CapabilityArea::VOUCHER));

    // Without the treatment of a card, which aFina carries from 0.1.85 on, a card is a plain payment: nothing to declare.
    if (!class_exists(CaptureTreatment::class)) {
        expect($lines)->toBe([]);

        return;
    }

    (new aDolibarrServiceProvider($this->app))->register();
    $answer = $this->app->make(CapabilityRegistry::class)->declared('dolibarr', new CapabilityQuery(CapabilityArea::VOUCHER, TransactionType::SALE));

    expect($lines)->toHaveCount(1)->and($answer->level)->toBe(CapabilityLevel::ASSISTED)
        ->and($lines[0]->evidence->against)->toBe('simulated')
        ->and($lines[0]->evidence->source)->toBe('docs/export.md#gift-cards-used-to-pay')
        ->and(implode(' ', $lines[0]->limits))->toContain('decides none')->toContain('voucher_use')->toContain('not verified for any country')->toContain('expires')
        ->and($lines[0]->manualRoute)->toContain('accountant');
});

it('points every line at an existing source and test', function () {
    // The package has no docs/legal-basis.md; the check reads it without complaint, but PHPUnit reports the notice.
    set_error_handler(static fn () => true);
    $missing = EvidenceCheck::missing(DolibarrCapabilities::declaration(), adolibarrPath());
    restore_error_handler();

    expect($missing)->toBe([]);
});

it('leaves the other areas unverified', function () {
    (new aDolibarrServiceProvider($this->app))->register();
    $answer = $this->app->make(CapabilityRegistry::class)->forConnection(adolibarrCapabilityConnection(), new CapabilityQuery(CapabilityArea::ADJUSTMENT, TransactionType::REFUND));

    expect($answer->level)->toBe(CapabilityLevel::UNVERIFIED);
});

it('shows the overview and the gate the same invoice level', function () {
    (new aDolibarrServiceProvider($this->app))->register();
    $registry = $this->app->make(CapabilityRegistry::class);
    $invoice = collect($registry->overview(adolibarrCapabilityConnection()))
        ->first(fn ($a) => $a->query->area === CapabilityArea::INVOICE && $a->query->transaction === TransactionType::SALE);
    $gate = InvoiceGate::declared($registry, true, static fn () => 'dolibarr');

    expect($invoice->level)->toBe(CapabilityLevel::EXTERNAL_ONLY)
        ->and($gate->refusals('live', 'scommerce', '1001'))->toBe(['capability']);
});

it('lets the gate create only from a declared level that creates, and refuses without a registry', function (?CapabilityLevel $level, bool $registry, array $refusals) {
    $reg = null;

    if ($registry) {
        $reg = new CapabilityRegistry();
        $reg->register('dolibarr', static fn () => new CapabilityDeclaration(provider: 'dolibarr', package: 'elcreator/adolibarr', revision: 1, capabilities: $level === null ? [] : [
            new Elcreator\aFina\Capabilities\Capability(CapabilityArea::INVOICE, TransactionType::SALE, $level,
                evidence: $level === CapabilityLevel::UNVERIFIED ? null : new Elcreator\aFina\Capabilities\CapabilityEvidence('docs/export.md', 'tests/Unit/InvoiceTraceTest.php::x', ['t'], '2026-12-22'),
                effectiveFrom: $level === CapabilityLevel::UNVERIFIED ? null : '2026-12-22', manualRoute: 'In Dolibarr.'),
        ]));
    }

    expect(InvoiceGate::declared($reg, true, static fn () => 'dolibarr')->refusals('live', 'scommerce', '1001'))->toBe($refusals);
})->with([
    'no registry' => [null, false, ['capability']],
    'nothing declared' => [null, true, ['capability']],
    'unverified' => [CapabilityLevel::UNVERIFIED, true, ['capability']],
    'external only' => [CapabilityLevel::EXTERNAL_ONLY, true, ['capability']],
    'unsupported' => [CapabilityLevel::UNSUPPORTED, true, ['capability']],
    'automated' => [CapabilityLevel::AUTOMATED, true, []],
]);

it('leaves the provider unverified and the site working when the declaration is refused', function () {
    $registry = new CapabilityRegistry();
    $registry->register('dolibarr', static fn () => throw new RuntimeException('secret detail'));
    $answer = $registry->declared('dolibarr', new CapabilityQuery(CapabilityArea::INVOICE, TransactionType::SALE));

    expect($answer->level)->toBe(CapabilityLevel::UNVERIFIED)
        ->and($answer->reason)->toBe(CapabilityReason::DECLARATION_INVALID)
        ->and(InvoiceGate::declared($registry, true, static fn () => 'dolibarr')->refusals('live', 'scommerce', '1001'))->toBe(['capability']);
});
