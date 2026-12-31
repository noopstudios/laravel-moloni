<?php

use Noop\Moloni\On\Data\LineInput;
use Noop\Moloni\On\OnAmounts;

/**
 * @param  array<mixed>  $lines  Quantity, unit price and rate of each.
 */
function onSum(array $lines): OnAmounts
{
    return OnAmounts::sum(array_map(fn (array $line) => OnAmounts::line((float) $line[0], (string) $line[1], (float) $line[2]), $lines));
}

it('computes the totals Moloni ON computed in mode 1', function (array $lines, int $net, int $tax, int $total) {
    $amounts = onSum($lines);

    expect([$amounts->netCents, $amounts->taxCents, $amounts->totalCents()])->toBe([$net, $tax, $total]);
})->with([
    'five mixed lines' => [[[1, '10.02174', 23], [3, '8.13008', 23], [7, '0.33333', 23], [1, '0.00500', 23], [3, '1.11111', 6]], 4008, 866, 4874],
    'not the classic total 1' => [[[12, '34.27900', 13]], 41135, 5347, 46482],
    'not the classic total 2' => [[[2, '0.13000', 13], [3, '1.16500', 6]], 376, 23, 399],
    'not the classic total 3' => [[[1, '297.37000', 6], [2, '7.13800', 13]], 31165, 1969, 33134],
    'not the classic total 4' => [[[1.25, '115.56000', 13], [1.25, '0.28866', 13], [7, '22.76200', 13]], 30414, 3955, 34369],
    'not the classic total 5' => [[[1, '1.96500', 13], [3, '0.68500', 6], [1.25, '1.24500', 13]], 559, 57, 616],
    'not the classic total 6' => [[[0.5, '0.15948', 6], [0.5, '0.12279', 6], [1, '0.34725', 6]], 49, 3, 52],
    'not the classic total 7' => [[[1, '0.73500', 23], [3, '0.15500', 13], [2, '1.79000', 6]], 479, 43, 522],
    'not the classic total 8' => [[[3, '0.17265', 23], [0.5, '39.66800', 23], [0.5, '2.60500', 6], [7, '205.93000', 6]], 146316, 9126, 155442],
]);

it('takes the tax from the rounded total, not from the rounded tax', function () {
    // 0.02 + 0.0046 of tax: the tax alone rounds to 0.00, as the total does to 0.02.
    expect(OnAmounts::line(1, '0.02000', 23))->toEqual(new OnAmounts(2, 0))
        // 0.005 rounds up to 0.01, and so does 0.00615: classic would charge the same, with no tax.
        ->and(OnAmounts::line(1, '0.005', 23))->toEqual(new OnAmounts(1, 0))
        // 0.014 and 0.01722: classic adds 0.01 and 0.00.
        ->and(OnAmounts::line(1, '0.014', 23))->toEqual(new OnAmounts(1, 1));
});

it('rounds an exact half of a cent up, as Moloni ON does', function (string $price, float $rate, int $total) {
    expect(OnAmounts::line(1, $price, $rate)->totalCents())->toBe($total);
})->with([['0.50', 23, 62], ['1.50', 23, 185], ['4.50', 23, 554], ['0.25', 6, 27], ['8.50', 13, 961], ['1000.50', 23, 123062]]);

it('charges an exempt line its base only', function () {
    expect(OnAmounts::line(3, '9.99', 0))->toEqual(new OnAmounts(2997, 0))
        ->and(OnAmounts::sum([]))->toEqual(new OnAmounts(0, 0));
});

it('refuses a line Moloni ON would store or tax differently', function (Closure $line) {
    expect($line)->toThrow(InvalidArgumentException::class);
})->with([
    'four decimals of quantity' => [fn () => new LineInput(1, 'x', 0.3333, '1', 23, 5)],
    'no quantity' => [fn () => new LineInput(1, 'x', 0, '1', 23, 5)],
    'six decimals of price' => [fn () => new LineInput(1, 'x', 1, '1.123456', 23, 5)],
    'neither tax nor exemption' => [fn () => new LineInput(1, 'x', 1, '1', 0)],
    'a rate without its tax' => [fn () => new LineInput(1, 'x', 1, '1', 23)],
    'a tax without its rate' => [fn () => new LineInput(1, 'x', 1, '1', 0, 5)],
    'both tax and exemption' => [fn () => new LineInput(1, 'x', 1, '1', 23, 5, 'M07')],
    'half an origin' => [fn () => new LineInput(1, 'x', 1, '1', 23, 5, originDocumentId: 7)],
]);
