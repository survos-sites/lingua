<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\UntranslatedDetector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UntranslatedDetectorTest extends TestCase
{
    public static function cases(): iterable
    {
        yield 'unchanged phrase' => ['Wooden Rolling Pin', 'Wooden Rolling Pin', true];
        yield 'unchanged, different case and spacing' => ['Wooden Rolling Pin', "wooden  rolling pin\n", true];
        yield 'translated phrase' => ['Wooden Rolling Pin', 'Rodillo de madera', false];
        yield 'lone name or code' => ['iPhone 6', 'iPhone 6', false];
        yield 'name inside a translated sentence' => [
            'The Wooden Rolling Pin is a classic kitchen tool for rolling out dough.',
            'El Wooden Rolling Pin es una herramienta de cocina clásica para sacar la masa.',
            false,
        ];
        yield 'sentence left mostly in English' => [
            'The Wooden Rolling Pin is a classic kitchen tool for rolling out dough.',
            'The Wooden Rolling Pin is a classic kitchen tool para rolling out dough.',
            true,
        ];
        yield 'short translated' => ['Fast shipping!', '¡Envío rápido!', false];
    }

    #[DataProvider('cases')]
    public function testDetects(string $source, string $translation, bool $expected): void
    {
        self::assertSame($expected, UntranslatedDetector::isUntranslated($source, $translation));
    }
}
