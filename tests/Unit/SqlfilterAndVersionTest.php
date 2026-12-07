<?php

use Elcreator\aDolibarr\Dolibarr\DolibarrVersion;
use Elcreator\aDolibarr\Dolibarr\Features;
use Elcreator\aDolibarr\Dolibarr\Sqlfilter;

it('builds criteria with quoted strings and bare numbers', function () {
    expect(Sqlfilter::criterion('t.ref', '=', 'DEMO-1'))->toBe("(t.ref:=:'DEMO-1')")
        ->and(Sqlfilter::criterion('t.rowid', '>', 5))->toBe('(t.rowid:>:5)')
        ->and(Sqlfilter::criterion('t.tms', '>', '2026-01-01 00:00:00'))->toBe("(t.tms:>:'2026-01-01 00:00:00')")
        ->and(Sqlfilter::criterion('t.ref', 'in', ['A', 'B']))->toBe("(t.ref:in:'A','B')");
});

it('refuses values Dolibarr cannot express', function (string $value) {
    expect(fn () => Sqlfilter::criterion('t.label', 'like', $value))->toThrow(InvalidArgumentException::class);
})->with(["O'Brien", 'a"b', 'back\\slash', "line\nbreak"]);

it('refuses unknown fields, operators and bad lists', function () {
    expect(fn () => Sqlfilter::criterion('ref; drop', '=', 'x'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Sqlfilter::criterion('t.ref', 'union', 'x'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Sqlfilter::criterion('t.ref', '=', ['a', 'b']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Sqlfilter::criterion('t.ref', 'in', []))->toThrow(InvalidArgumentException::class);
});

it('parses versions with suffixes', function () {
    expect(DolibarrVersion::tryParse('20.0.4')->major)->toBe(20)
        ->and(DolibarrVersion::tryParse('21.0.0-beta')->atLeast(21))->toBeTrue()
        ->and(DolibarrVersion::tryParse('18.0')->patch)->toBe(0)
        ->and(DolibarrVersion::tryParse('develop'))->toBeNull();
});

it('derives feature flags per version', function (string $version, array $expected) {
    $flags = Features::for(DolibarrVersion::tryParse($version));

    foreach ($expected as $flag => $value) {
        expect($flags[$flag])->toBe($value, $flag);
    }
})->with([
    ['17.0.3', ['supported' => false, 'usf_complete' => false]],
    ['18.0.0', ['supported' => true, 'usf_complete' => false, 'pagination_data' => false, 'intervention_put' => false]],
    ['20.0.4', ['supported' => true, 'usf_complete' => true, 'pagination_data' => true, 'stockmovement_by_id' => false]],
    ['23.0.0', ['supported' => true, 'stockmovement_by_id' => true, 'intervention_put' => true]],
]);
