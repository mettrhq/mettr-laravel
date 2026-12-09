<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Blade;
use Mettr\Laravel\Badge;

describe('@mettrBadge', function (): void {
    it('writes the line in the footer\'s own type by default', function (): void {
        $html = Blade::render('@mettrBadge');

        expect($html)->toStartWith('<a href="https://mettr.test" class="mettr-credit">Analytics by <svg')
            ->toContain('fill="currentColor"')
            ->toContain('<title>mettr</title>')
            ->not->toContain('style=')
            ->and($html)->toBe(Badge::html('line'));
    });

    it('writes a badge as mettr\'s picture of its size, in a theme if named', function (): void {
        expect(Blade::render("@mettrBadge('outline')"))
            ->toBe('<a href="https://mettr.test"><img src="https://mettr.test/badge/outline.svg" alt="Analytics by mettr" width="160" height="34"></a>')
            ->and(Blade::render("@mettrBadge('card-dark')"))
            ->toBe('<a href="https://mettr.test"><img src="https://mettr.test/badge/card-dark.svg" alt="Analytics by mettr" width="128" height="52"></a>');
    });

    it('points at the endpoint mettr is reached at, escaped', function (): void {
        config(['mettr.endpoint' => 'https://stats.example/"x']);

        expect(Badge::html('chip-light'))
            ->toBe('<a href="https://stats.example/&quot;x"><img src="https://stats.example/&quot;x/badge/chip-light.svg" alt="Analytics by mettr" width="74" height="28"></a>');
    });

    it('refuses a badge mettr does not draw', function (string $name): void {
        expect(fn (): string => Badge::html($name))->toThrow(InvalidArgumentException::class);
    })->with(['banner', 'outline-blue', 'line-dark-light']);
});
