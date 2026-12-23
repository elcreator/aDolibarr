<?php

/** Keeps CHANGELOG.md in step with composer.json and the README. */

it('lists unreleased changes with the aFina minimum that composer requires', function () {
    $changelog = (string) file_get_contents(adolibarrPath('CHANGELOG.md'));
    $composer = json_decode((string) file_get_contents(adolibarrPath('composer.json')), true);

    expect(preg_match('/\^(\d+\.\d+\.\d+)/', $composer['require']['elcreator/afina'], $minimum))->toBe(1)
        ->and($changelog)->toContain('## [Unreleased]')
        ->and($changelog)->toContain("needs aFina {$minimum[1]} or newer")
        ->and((string) file_get_contents(adolibarrPath('README.md')))->toContain('](CHANGELOG.md)');
});
