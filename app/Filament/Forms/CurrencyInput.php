<?php

namespace App\Filament\Forms;

use Closure;
use Filament\Forms\Components\TextInput;
use Filament\Support\RawJs;
use Illuminate\Support\Facades\Validator;

class CurrencyInput
{
    public static function make(string $name, string $minimum = '0', bool $shiftCents = false): TextInput
    {
        $field = TextInput::make($name)
            ->prefix('R$')
            ->placeholder('0,00')
            ->inputMode('numeric')
            ->formatStateUsing(fn ($state) => is_numeric($state) ? number_format((float) $state, 2, ',', '.') : $state)
            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail) use ($minimum): void {
                $validator = Validator::make(
                    ['valor' => self::normalize($value)],
                    ['valor' => ['required', 'numeric', 'decimal:0,2', "min:{$minimum}", 'max:9999999999999.99']],
                );

                if ($validator->fails()) {
                    $fail("Informe um valor monetário válido entre R$ ".str_replace('.', ',', $minimum).' e R$ 9.999.999.999.999,99.');
                }
            })
            ->dehydrateStateUsing(self::normalize(...));

        if ($shiftCents) {
            return $field->extraAlpineAttributes(['x-on:input.capture' => <<<'JS'
                const input = $event.target;
                const digits = input.value.replace(/\D/g, '');
                if (digits === '') {
                    input.value = '';
                    return;
                }
                const padded = digits.replace(/^0+/, '').padStart(3, '0');
                const integer = padded.slice(0, -2).replace(/\B(?=(\d{3})+(?!\d))/g, '.');
                input.value = integer + ',' + padded.slice(-2);
                JS]);
        }

        return $field->mask(RawJs::make(<<<'JS'
            $money($input, ',', '.', 2)
            JS));
    }

    private static function normalize(mixed $state): mixed
    {
        if (! is_string($state)) {
            return $state;
        }

        $state = preg_replace('/^(?:\s|\p{Z})*(?:R\$)?(?:\s|\p{Z})*|(?:\s|\p{Z})+$/u', '', $state) ?? $state;
        if (preg_match('/^(?:[0-9]+|[0-9]{1,3}(?:\.[0-9]{3})+),[0-9]{0,2}$/D', $state)) {
            return rtrim(str_replace(['.', ','], ['', '.'], $state), '.');
        }

        if (preg_match('/^0+(?:[,.]0*)+$/D', $state)) {
            return '0.00';
        }

        return $state;
    }
}
