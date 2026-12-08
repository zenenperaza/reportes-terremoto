<?php

namespace Tests\Unit;

use App\Services\ReverseGeocoder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ReverseGeocoderTest extends TestCase
{
    #[DataProvider('administrativeLocations')]
    public function test_state_alias_does_not_relax_municipality_validation(
        array $address, string $state, string $municipality, ?bool $expected,
    ): void {
        $this->assertSame($expected, (new ReverseGeocoder)->matchesAdministrativeLocation($address, $state, $municipality));
    }

    public static function administrativeLocations(): array
    {
        $jabillos = [
            'suburb' => 'El Piache', 'town' => 'Terrazas de Alto Picure',
            'municipality' => 'Parroquia Catia La Mar', 'county' => 'Municipio Vargas',
            'state' => 'Vargas', 'country_code' => 've',
        ];

        return [
            'stored Jabillos address' => [$jabillos, 'La Guaira', 'Vargas', true],
            'current state name' => [array_replace($jabillos, ['state' => 'La Guaira']), 'La Guaira', 'Vargas', true],
            'reverse alias' => [array_replace($jabillos, ['state' => 'La Guaira']), 'Vargas', 'Vargas', true],
            'normalized old state name' => [array_replace($jabillos, ['state' => 'ESTADO VÁRGAS']), 'Estado La Guaira', 'Municipio Vargas', true],
            'different selected state' => [$jabillos, 'Miranda', 'Vargas', false],
            'different provider state' => [array_replace($jabillos, ['state' => 'Miranda']), 'La Guaira', 'Vargas', false],
            'different selected municipality' => [$jabillos, 'La Guaira', 'Libertador', false],
            'alias is not applied to municipalities' => [$jabillos, 'La Guaira', 'La Guaira', false],
            'unrelated states unchanged' => [['state' => 'Lara', 'county' => 'Municipio Iribarren'], 'Lara', 'Iribarren', true],
            'unrelated municipality mismatch' => [['state' => 'Lara', 'county' => 'Municipio Iribarren'], 'Lara', 'Palavecino', false],
            'missing administrative data' => [['country_code' => 've'], 'La Guaira', 'Vargas', null],
        ];
    }
}
