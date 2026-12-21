<?php

use Elcreator\aDolibarr\Orders\DolibarrOrderDraft;
use Elcreator\aDolibarr\Orders\LineBaseline;
use Elcreator\aDolibarr\Orders\LineComparison;

/** Version 2 of the line comparison, on the recorded read-back with single fields changed. */
function adolibarrSentLines(array $change = []): array
{
    return adolibarrPatchLines(adolibarrFixture('order-export-create')['request']['body']['lines'], $change);
}

function adolibarrReadLines(array $change = []): array
{
    $lines = adolibarrFixture('order-export-readback')['body']['lines'];
    usort($lines, static fn (array $a, array $b) => $a['ref_ext'] <=> $b['ref_ext']);

    return adolibarrPatchLines($lines, $change);
}

function adolibarrPatchLines(array $lines, array $change): array
{
    foreach ($change as $i => $fields) {
        $lines[$i] = $fields + $lines[$i];
    }

    return $lines;
}

function adolibarrCompare(array $sent, array $read): LineComparison
{
    // Through JSON, as the reference metadata is stored.
    return LineBaseline::fromMetadata(json_decode(json_encode(['lines' => LineBaseline::ofDraft($sent)->toMetadata()]), true))->compare($read);
}

function adolibarrConflicts(LineComparison $result): array
{
    return array_map(static fn (array $c) => [$c['line'], $c['field'], $c['expected'], $c['actual']], $result->conflicts);
}

const ADOLIBARR_LINE_0 = 'evo:line:0:DEMO-SKU-1';
const ADOLIBARR_LINE_1 = 'evo:line:1:DEMO-SKU-2';

it('finds the recorded read-back equal to what was sent, in any order, with every field verified', function () {
    foreach ([adolibarrReadLines(), array_reverse(adolibarrReadLines())] as $read) {
        $result = adolibarrCompare(adolibarrSentLines(), $read);

        expect($result->version)->toBe(2)
            ->and($result->matches())->toBeTrue()
            ->and($result->unverified)->toBe([])
            ->and($result->unconfirmed)->toBe([]);
    }
});

it('tells two zero-rate VAT codes apart, which the version 1 hash cannot', function () {
    $sent = adolibarrSentLines([0 => ['tva_tx' => 0, 'vat_src_code' => 'EXPORT']]);
    $read = adolibarrReadLines([0 => ['tva_tx' => '0.0000', 'vat_src_code' => 'REVERSE']]);
    $result = adolibarrCompare($sent, $read);

    expect(DolibarrOrderDraft::hashLines($read))->toBe(DolibarrOrderDraft::hashLines($sent))
        ->and(adolibarrConflicts($result))->toBe([[ADOLIBARR_LINE_0, 'vat_code', 'EXPORT', 'REVERSE']])
        ->and($result->describe())->toBe(ADOLIBARR_LINE_0 . ' vat_code REVERSE instead of EXPORT')
        ->and(adolibarrCompare($sent, adolibarrReadLines([0 => ['tva_tx' => '0.0000', 'vat_src_code' => 'EXPORT']]))->matches())->toBeTrue();
});

it('finds a VAT code where none was sent, and one that was dropped', function () {
    expect(adolibarrConflicts(adolibarrCompare(adolibarrSentLines(), adolibarrReadLines([1 => ['vat_src_code' => 'RED']]))))
        ->toBe([[ADOLIBARR_LINE_1, 'vat_code', '', 'RED']])
        ->and(adolibarrConflicts(adolibarrCompare(adolibarrSentLines([1 => ['vat_src_code' => 'RED']]), adolibarrReadLines())))
        ->toBe([[ADOLIBARR_LINE_1, 'vat_code', 'RED', '']]);
});

it('finds VAT codes swapped across lines and names both lines', function () {
    $sent = adolibarrSentLines([0 => ['tva_tx' => 0, 'vat_src_code' => 'EXPORT'], 1 => ['tva_tx' => 0, 'vat_src_code' => 'REVERSE']]);
    $read = adolibarrReadLines([0 => ['tva_tx' => '0.0000', 'vat_src_code' => 'REVERSE'], 1 => ['tva_tx' => '0.0000', 'vat_src_code' => 'EXPORT']]);

    expect(adolibarrConflicts(adolibarrCompare($sent, $read)))->toBe([
        [ADOLIBARR_LINE_0, 'vat_code', 'EXPORT', 'REVERSE'],
        [ADOLIBARR_LINE_1, 'vat_code', 'REVERSE', 'EXPORT'],
    ]);
});

it('finds a 10 % discount, as recorded on a Dolibarr line', function () {
    $read = adolibarrFixture('order-lines')['body'];
    $read = $read['lines'] ?? $read;
    $sent = [
        ['fk_product' => 1, 'qty' => 2, 'subprice' => 15.0, 'tva_tx' => 20.0],
        ['fk_product' => 2, 'qty' => 1, 'subprice' => 7.0, 'tva_tx' => 20.0],
        ['product_type' => 1, 'qty' => 1, 'subprice' => 4.0, 'tva_tx' => 20.0, 'desc' => 'Shipping'],
    ];

    expect(DolibarrOrderDraft::hashLines($read))->toBe(DolibarrOrderDraft::hashLines($sent))
        ->and(adolibarrConflicts(adolibarrCompare($sent, $read)))->toBe([['line 2', 'discount', '0', '10']])
        // A discount that was sent is compared too, and the net follows from it.
        ->and(adolibarrCompare(adolibarrPatchLines($sent, [1 => ['remise_percent' => 10]]), $read))->toEqual(new LineComparison(2));
});

it('keeps the number of equal lines', function () {
    $line = adolibarrSentLines()[0];
    $read = adolibarrReadLines()[0];
    $twice = static fn (array $line) => [$line, ['ref_ext' => 'evo:line:1:DEMO-SKU-1'] + $line];

    expect(adolibarrCompare($twice($line), $twice($read))->matches())->toBeTrue()
        ->and(adolibarrConflicts(adolibarrCompare($twice($line), [$read])))->toBe([['evo:line:1:DEMO-SKU-1', 'missing_line', null, null]])
        ->and(adolibarrConflicts(adolibarrCompare([$line], $twice($read))))->toBe([['evo:line:1:DEMO-SKU-1', 'extra_line', null, null]])
        // One of the twins changed: only that one is named, and swapped ref_ext alone is no difference.
        ->and(adolibarrConflicts(adolibarrCompare($twice($line), adolibarrPatchLines($twice($read), [0 => ['qty' => '3']]))))->toBe([[ADOLIBARR_LINE_0, 'qty', '2', '3']])
        ->and(adolibarrCompare($twice($line), adolibarrPatchLines($twice($read), [0 => ['ref_ext' => 'evo:line:1:DEMO-SKU-1'], 1 => ['ref_ext' => ADOLIBARR_LINE_0]]))->matches())->toBeTrue();
});

it('takes a line an operator deleted and added again, without its ref_ext', function () {
    $again = adolibarrReadLines([0 => ['ref_ext' => '', 'rang' => '9']]);

    expect(adolibarrCompare(adolibarrSentLines(), $again)->matches())->toBeTrue()
        ->and(adolibarrConflicts(adolibarrCompare(adolibarrSentLines(), adolibarrPatchLines($again, [0 => ['tva_tx' => '10.0000']]))))
        ->toBe([[ADOLIBARR_LINE_0, 'vat_rate', '20', '10']]);
});

it('reads the same number in any precision and finds a changed one', function () {
    $sent = adolibarrSentLines([0 => ['qty' => 2.0, 'subprice' => 12.50000, 'tva_tx' => 20.0]]);

    expect(adolibarrCompare($sent, adolibarrReadLines([0 => ['qty' => 2, 'subprice' => 12.5, 'tva_tx' => '20', 'remise_percent' => '0.00']]))->matches())->toBeTrue()
        ->and(adolibarrConflicts(adolibarrCompare($sent, adolibarrReadLines([0 => ['subprice' => '12.50000400']]))))
        ->toBe([[ADOLIBARR_LINE_0, 'unit_price', '12.5', '12.500004']])
        ->and(adolibarrConflicts(adolibarrCompare(adolibarrSentLines([0 => ['subprice' => 8.33333]]), adolibarrReadLines([0 => ['subprice' => '8.33000000']]))))
        ->toBe([[ADOLIBARR_LINE_0, 'unit_price', '8.33333', '8.33']]);
});

it('reports a field the answer lacks as unverified, never as a difference', function () {
    $without = array_map(static fn (array $line) => array_diff_key($line, ['vat_src_code' => 1, 'remise_percent' => 1]), adolibarrReadLines());
    $result = adolibarrCompare(adolibarrSentLines(), $without);

    expect($result->matches())->toBeTrue()
        ->and($result->unverified)->toBe(['vat_code', 'discount', 'tax_base'])
        ->and($result->unconfirmed)->toBe([]);

    // A code that was sent, or a core field, has to be seen before the order may be validated.
    expect(adolibarrCompare(adolibarrSentLines([0 => ['vat_src_code' => 'RED']]), $without)->unconfirmed)->toBe(['vat_code'])
        ->and(adolibarrCompare(adolibarrSentLines(), adolibarrReadLines([2 => ['qty' => null]]))->unconfirmed)->toBe(['qty'])
        ->and(adolibarrCompare(adolibarrSentLines(), [null, null, null]))->matches()->toBeFalse()->hasConflicts()->toBeFalse()
        ->unconfirmed->toBe(['product', 'qty', 'unit_price', 'vat_rate']);
});

it('pairs ambiguous lines without a conflict whenever the whole set allows it', function () {
    $sent = static fn (int $qty) => ['ref_ext' => "evo:line:{$qty}", 'qty' => $qty] + adolibarrSentLines()[0];
    $read = static fn (?int $qty) => array_diff_key(['qty' => $qty, 'total_ht' => null] + adolibarrReadLines()[0], ['ref_ext' => 1, 'vat_src_code' => 1]);

    foreach ([[$read(null), $read(1)], [$read(1), $read(null)]] as $lines) {
        expect(adolibarrCompare([$sent(1), $sent(2)], $lines))->hasConflicts()->toBeFalse()->unconfirmed->toBe(['qty']);
    }

    // Every line of quantity 2 has to take the place of one of quantity 1.
    $many = [...array_fill(0, 150, $sent(1)), ...array_fill(0, 150, $sent(2))];
    $lines = [...array_fill(0, 150, $read(null)), ...array_fill(0, 150, $read(1))];

    expect(adolibarrCompare($many, $lines))->hasConflicts()->toBeFalse()->unconfirmed->toBe(['qty'])
        // One quantity 1 too many is one difference, however the rest is paired.
        ->and(adolibarrConflicts(adolibarrCompare($many, [$read(1)] + $lines)))->toBe([['evo:line:2', 'qty', '2', '1']]);
});

it('takes a linked line returned without its product id as unconfirmed, a null id as a free-text line', function () {
    $without = static fn (array $line) => array_diff_key($line, ['fk_product' => 1]);
    $read = adolibarrReadLines();

    expect(adolibarrCompare(adolibarrSentLines(), [$without($read[0]), $read[1], $read[2]]))
        ->hasConflicts()->toBeFalse()->unconfirmed->toBe(['product'])
        ->and(adolibarrCompare(adolibarrSentLines(), adolibarrReadLines([0 => ['fk_product' => '']])))
        ->hasConflicts()->toBeFalse()->unconfirmed->toBe(['product'])
        ->and(adolibarrCompare(adolibarrSentLines(), adolibarrReadLines([0 => ['fk_product' => null]]))->conflictFields())->toBe(['product'])
        ->and(adolibarrCompare(adolibarrSentLines(), adolibarrReadLines([0 => ['fk_product' => '0']]))->conflictFields())->toBe(['product'])
        // Without its id and ref_ext a line fits any product: it must not take the place of another one.
        ->and(adolibarrCompare(
            adolibarrPatchLines([adolibarrSentLines()[0], adolibarrSentLines()[0]], [1 => ['fk_product' => 99, 'ref_ext' => 'evo:line:1']]),
            [array_diff_key($without($read[0]), ['ref_ext' => 1, 'vat_src_code' => 1]), array_diff_key($read[0], ['ref_ext' => 1, 'vat_src_code' => 1])],
        ))->hasConflicts()->toBeFalse()->unconfirmed->toBe(['product']);
});

it('takes a free-text label the answer does not show as unconfirmed, not as changed', function (array $text, array $conflicts, array $unconfirmed) {
    $sent = [['ref_ext' => 'evo:line:shipping', 'desc' => 'Shipping', 'label' => 'Shipping', 'product_type' => 1, 'qty' => 1, 'subprice' => 4, 'tva_tx' => 20]];
    $read = array_diff_key(adolibarrFixture('order-lines')['body'][2], ['label' => 1, 'desc' => 1]);
    $result = adolibarrCompare($sent, [$text + ['ref_ext' => 'evo:line:shipping'] + $read]);

    expect($read)->toHaveKey('fk_product', null)
        ->and($result->conflictFields())->toBe($conflicts)
        ->and($result->unconfirmed)->toBe($unconfirmed);
})->with([
    'neither field' => [[], [], ['product']],
    'both null' => [['label' => null, 'desc' => null], [], ['product']],
    'no label, desc null' => [['desc' => null], [], ['product']],
    'no label, desc empty' => [['desc' => ''], [], ['product']],
    'no label, another desc' => [['desc' => 'Courier'], [], ['product']],
    'no label, same desc' => [['desc' => 'Shipping'], [], []],
    'label null, no desc' => [['label' => null], [], ['product']],
    'label empty, no desc' => [['label' => ''], [], ['product']],
    'label null, same desc' => [['label' => null, 'desc' => 'Shipping'], [], []],
    'label null, another desc' => [['label' => null, 'desc' => 'Courier'], ['product'], []],
    'label null, desc empty' => [['label' => null, 'desc' => ''], ['product'], []],
    'both empty' => [['label' => '', 'desc' => ''], ['product'], []],
    'another label, no desc' => [['label' => 'Courier'], ['product'], []],
    'same label, no desc' => [['label' => 'Shipping'], [], []],
    'a linked product, no text' => [['fk_product' => '1'], ['product'], []],
]);

it('does not confirm a free-text line without its product id, even with the same text', function (array $patch) {
    $free = ['fk_product' => null, 'label' => 'Courier', 'desc' => 'Courier'];
    $read = adolibarrReadLines([0 => $free]);
    $read[0] = $patch + array_diff_key($read[0], ['fk_product' => 1]);
    $sent = adolibarrSentLines([0 => $free]);
    $old = LineBaseline::fromMetadata(['lines_hash' => DolibarrOrderDraft::hashLines($sent)]);

    foreach ([adolibarrCompare($sent, $read), $old->compare($read)] as $result) {
        expect($result->conflicts)->toBe([])->and($result->unconfirmed)->toBe(['product'])->and($result->matches())->toBeFalse();
    }
})->with(['missing' => [[]], 'empty' => [['fk_product' => '']]]);

it('takes a null product id as a free-text line, whether or not its text is shown', function () {
    $read = adolibarrReadLines();
    $read[0] = ['fk_product' => null] + array_diff_key($read[0], ['label' => 1, 'desc' => 1]);

    expect(adolibarrConflicts(adolibarrCompare(adolibarrSentLines(), $read)))->toBe([[ADOLIBARR_LINE_0, 'product', 'id:1', null]]);
});

it('never takes a missing, null or empty field as changed', function (string $key, string $field, bool $required, mixed $empty = null) {
    $free = ['fk_product' => null, 'product_type' => 1, 'vat_src_code' => 'RED', 'label' => 'Courier', 'desc' => 'Courier'];
    $sent = adolibarrSentLines([0 => $free]);
    $read = adolibarrReadLines([0 => $free]);
    $cases = [array_diff_key($read[0], [$key => 1]), [$key => null] + $read[0], ...($empty === '' ? [] : [[$key => ''] + $read[0]])];

    foreach ($cases as $line) {
        $result = adolibarrCompare($sent, [$line, $read[1], $read[2]]);

        expect($result->conflicts)->toBe([])
            ->and($result->unverified)->toContain($field)
            ->and($result->unconfirmed)->toBe($required ? [$field] : []);
    }

    // An empty VAT code is the one empty string that says something: the line has none.
    if ($empty === '') {
        expect(adolibarrCompare($sent, [[$key => ''] + $read[0], $read[1], $read[2]])->conflictFields())->toBe([$field]);
    }
})->with([
    ['qty', 'qty', true],
    ['subprice', 'unit_price', true],
    ['tva_tx', 'vat_rate', true],
    ['vat_src_code', 'vat_code', true, ''],
    ['remise_percent', 'discount', false],
    ['info_bits', 'vat_npr', false],
    ['localtax1_tx', 'local_tax1', false],
    ['localtax2_tx', 'local_tax2', false],
    ['product_type', 'line_type', false],
    ['total_ht', 'tax_base', false],
]);

it('finds a non-perceived VAT flag nobody sent', function () {
    expect(adolibarrConflicts(adolibarrCompare(adolibarrSentLines(), adolibarrReadLines([0 => ['info_bits' => '1']]))))->toBe([[ADOLIBARR_LINE_0, 'vat_npr', '0', '1']])
        ->and(adolibarrCompare(adolibarrSentLines(), adolibarrReadLines([0 => ['info_bits' => '2']]))->matches())->toBeTrue();
});

it('reports local taxes as unverified, since Dolibarr may add those of the seller itself', function () {
    $result = adolibarrCompare(adolibarrSentLines(), adolibarrReadLines([0 => ['localtax1_tx' => '5.2000'], 1 => ['localtax2_tx' => '-15.0000']]));

    expect($result->matches())->toBeTrue()->and($result->unverified)->toBe(['local_tax1', 'local_tax2']);
});

it('compares the goods or service type of free-text lines only', function () {
    $free = static fn (mixed $type) => ['fk_product' => null, 'product_type' => $type];

    expect(adolibarrCompare(adolibarrSentLines(), adolibarrReadLines([0 => ['product_type' => '1']]))->matches())->toBeTrue()
        ->and(adolibarrConflicts(adolibarrCompare(adolibarrSentLines([0 => $free(0)]), adolibarrReadLines([0 => $free('1')]))))
        ->toBe([[ADOLIBARR_LINE_0, 'line_type', '0', '1']]);
});

it('checks the net of a line against its quantity, price and discount, leaving room for the rounding settings of Dolibarr', function (string $net, array $conflicts, array $unverified) {
    $result = adolibarrCompare(adolibarrSentLines(), adolibarrReadLines([0 => ['total_ht' => $net]]));

    expect(adolibarrConflicts($result))->toBe($conflicts)
        ->and($result->unverified)->toBe($unverified)
        ->and($result->unconfirmed)->toBe([]);
})->with([
    'rounded to the cent' => ['25.00500000', [], []],
    'a cent off' => ['25.01000000', [], ['tax_base']],
    'rounded to 0.05 or whole units' => ['25.50000000', [], ['tax_base']],
    'another amount' => ['22.50000000', [[ADOLIBARR_LINE_0, 'tax_base', '25', '22.5']], []],
]);

it('takes the net Dolibarr rounds to the cent', function () {
    $sent = adolibarrSentLines([0 => ['qty' => 3, 'subprice' => 8.33333]]);

    expect(adolibarrCompare($sent, adolibarrReadLines([0 => ['qty' => '3', 'subprice' => '8.33333000', 'total_ht' => '25.00000000']])))->toEqual(new LineComparison(2))
        ->and(adolibarrCompare(adolibarrSentLines([0 => ['qty' => 1, 'subprice' => 0.125]]), adolibarrReadLines([0 => ['qty' => '1', 'subprice' => '0.12500000', 'total_ht' => '0.13000000']])))
        ->toEqual(new LineComparison(2));
});

it('keeps the version 1 verdict for an old hash and lists what it leaves unverified', function () {
    $meta = ['lines_hash' => DolibarrOrderDraft::hashLines(adolibarrSentLines())];
    $same = LineBaseline::fromMetadata($meta)->compare(adolibarrReadLines([0 => ['vat_src_code' => 'REVERSE']]));
    $changed = LineBaseline::fromMetadata($meta)->compare(adolibarrReadLines([0 => ['qty' => '3']]));

    expect($same->version)->toBe(1)
        ->and($same->matches())->toBeTrue()
        ->and($same->unverified)->toBe(LineBaseline::UNVERIFIED_V1)
        ->and($same->unconfirmed)->toBe([])
        ->and($changed->conflictFields())->toBe(['lines'])
        ->and($changed->describe())->toBe('')
        // No version that stored only the hash sent a discount or the NPR flag.
        ->and(adolibarrConflicts(LineBaseline::fromMetadata($meta)->compare(adolibarrReadLines([1 => ['remise_percent' => '10']]))))->toBe([[ADOLIBARR_LINE_1, 'discount', '0', '10']])
        ->and(LineBaseline::fromMetadata($meta)->compare(array_map(fn (array $l) => array_diff_key($l, ['remise_percent' => 1]), adolibarrReadLines()))->unverified)->toContain('discount')
        // A baseline of a later version is not guessed at: the hash next to it decides.
        ->and(LineBaseline::fromMetadata($meta + ['lines' => ['version' => 3, 'rows' => []]])->version)->toBe(1)
        ->and(LineBaseline::fromMetadata(['state' => 'created']))->toBeNull()
        ->and(LineBaseline::fromMetadata(null))->toBeNull();
});

it('takes an old hash as unconfirmed while a field it covers is missing', function (array $sent, array $missing, array $unconfirmed) {
    $free = ['fk_product' => null, 'label' => 'Poster', 'desc' => 'Poster'];
    $meta = ['lines_hash' => DolibarrOrderDraft::hashLines(adolibarrSentLines([0 => $sent, 1 => $free]))];
    $read = adolibarrReadLines([0 => $sent, 1 => $free]);
    $baseline = LineBaseline::fromMetadata($meta);

    expect($baseline->compare($read)->matches())->toBeTrue();

    foreach ($missing as $i => $keys) {
        $read[$i] = array_diff_key($read[$i], array_flip($keys));
    }

    $result = $baseline->compare($read);

    expect($result->conflicts)->toBe([])
        ->and($result->unconfirmed)->toBe($unconfirmed)
        ->and(array_diff($unconfirmed, $result->unverified))->toBe([]);
})->with([
    'quantity' => [[], [0 => ['qty']], ['qty']],
    'price and VAT rate' => [[], [0 => ['subprice', 'tva_tx']], ['unit_price', 'vat_rate']],
    'a zero VAT rate, which hashes like a missing one' => [['tva_tx' => 0], [0 => ['tva_tx']], ['vat_rate']],
    'product id' => [[], [0 => ['fk_product']], ['product']],
    'text' => [[], [1 => ['label', 'desc']], ['product']],
    'label, with the same desc' => [[], [1 => ['label']], []],
    'label of a linked line' => [[], [0 => ['label', 'desc']], []],
]);

it('takes an old hash as unconfirmed when the product id is an empty string', function () {
    $result = LineBaseline::fromMetadata(['lines_hash' => DolibarrOrderDraft::hashLines(adolibarrSentLines())])->compare(adolibarrReadLines([0 => ['fk_product' => '']]));

    expect($result->conflicts)->toBe([])->and($result->unconfirmed)->toBe(['product']);
});

it('never changes the version 1 hash of the recorded order', function () {
    expect(DolibarrOrderDraft::hashLines(adolibarrSentLines()))->toBe('894872cbee1004c8653f0b028b8b1b139f96c614f5cac01a09d8a14a5fa0150d');
});

it('stores no free-text label and shortens a long list of differences', function () {
    $sent = [['desc' => 'Engraving for Jane Doe', 'product_type' => 1, 'qty' => 1, 'subprice' => 4, 'tva_tx' => 20]];
    $result = adolibarrCompare(adolibarrSentLines(), []);
    $five = adolibarrCompare(adolibarrSentLines(), adolibarrReadLines([0 => ['qty' => '3', 'tva_tx' => '10'], 1 => ['qty' => '3', 'tva_tx' => '10'], 2 => ['qty' => '3']]));

    expect(json_encode(LineBaseline::ofDraft($sent)->toMetadata()))->not->toContain('Jane')
        ->and($result->describe())->toContain(ADOLIBARR_LINE_0 . ' is missing')
        ->and($five->describe())->toEndWith('; 2 more');
});

it('reads the text of a free-text line from desc when the answer omits its label', function (array $line, bool $known) {
    $sent = LineBaseline::ofDraft([['desc' => 'Shipping', 'label' => 'Shipping', 'qty' => 1, 'subprice' => 4, 'tva_tx' => 20]])->toMetadata()['rows'][0]['product'];
    $read = array_diff_key(adolibarrFixture('order-lines')['body'][2], ['label' => 1, 'desc' => 1]);
    $line = $line + $read;
    [$row] = LineBaseline::returned([array_filter($line, static fn ($v, $k) => $k !== 'fk_product' || $v !== 'absent', ARRAY_FILTER_USE_BOTH)]);

    expect($row['product'])->toBe($known ? $sent : null);
})->with([
    'null id, same desc' => [['fk_product' => null, 'desc' => 'Shipping'], true],
    'zero id, same desc' => [['fk_product' => 0, 'desc' => 'Shipping'], true],
    'string zero id, same desc' => [['fk_product' => '0', 'desc' => ' Shipping '], true],
    'null id, label null, same desc' => [['fk_product' => null, 'label' => null, 'desc' => 'Shipping'], true],
    'null id, same label, no desc' => [['fk_product' => null, 'label' => 'Shipping'], true],
    'null id, no text' => [['fk_product' => null], false],
    'null id, empty desc' => [['fk_product' => null, 'desc' => ''], false],
    'null id, null desc' => [['fk_product' => null, 'desc' => null], false],
    'empty id, same desc' => [['fk_product' => '', 'desc' => 'Shipping'], false],
    'no id, same desc' => [['fk_product' => 'absent', 'desc' => 'Shipping'], false],
]);

it('keeps a linked product as it is whatever text the answer omits', function () {
    $read = array_diff_key(adolibarrFixture('order-lines')['body'][0], ['label' => 1, 'desc' => 1]);

    expect(LineBaseline::returned([$read])[0]['product'])->toBe('id:' . (int) $read['fk_product']);
});
