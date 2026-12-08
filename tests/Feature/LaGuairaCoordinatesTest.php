<?php

namespace Tests\Feature;

use App\Models\Municipality;
use App\Models\Parish;
use App\Models\PlaceName;
use App\Models\Sector;
use App\Models\State;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LaGuairaCoordinatesTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\CreatesReportProjectContext;

    #[DataProvider('submissionPaths')]
    public function test_places_and_both_registration_paths_accept_cached_vargas_state(string $path): void
    {
        [$url, $method, $payload] = $this->submission($path);
        // Reproduce the old provider response, even if already cached for 30 days.
        Cache::put('reverse-geocode:10.57413:-67.05369', $this->providerAddress(), now()->addDays(30));

        $response = $this->{$method}($url, $payload);
        if ($path === 'beneficiary') {
            $response->assertCreated();
        } else {
            $response->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->assertDatabaseCount('beneficiaries', in_array($path, ['beneficiary', 'batch'], true) ? 1 : 0);
        Http::assertNothingSent();
    }

    #[DataProvider('invalidLocations')]
    public function test_invalid_coordinates_are_still_rejected(string $path, array $address): void
    {
        [$url, $method, $payload] = $this->submission($path);
        Http::fake(['https://nominatim.test/reverse*' => Http::response(['address' => $address])]);

        $response = $this->{$method}($url, $payload);
        if ($path === 'beneficiary') {
            $response->assertUnprocessable()->assertJsonValidationErrors('latitude');
        } else {
            $response->assertSessionHasErrors('latitude');
        }
        $this->assertDatabaseCount('beneficiaries', 0);
        $this->assertDatabaseCount('reports', 0);
    }

    public static function submissionPaths(): array
    {
        return array_map(fn ($path) => [$path], ['place-create', 'place-update', 'beneficiary', 'batch']);
    }

    public static function invalidLocations(): array
    {
        $cases = [];
        foreach (self::submissionPaths() as [$path]) {
            foreach ([
                'wrong state' => ['country_code' => 've', 'state' => 'Miranda', 'county' => 'Municipio Vargas'],
                'wrong municipality' => ['country_code' => 've', 'state' => 'Vargas', 'county' => 'Municipio Libertador'],
                'outside Venezuela' => ['country_code' => 'co', 'state' => 'Vargas', 'county' => 'Municipio Vargas'],
            ] as $case => $address) {
                $cases[$path.' '.$case] = [$path, $address];
            }
        }

        return $cases;
    }

    private function submission(string $path): array
    {
        config(['services.nominatim.url' => 'https://nominatim.test']);
        Http::preventStrayRequests();
        $user = User::factory()->create(['role' => str_starts_with($path, 'place-') ? 'admin' : 'reporter']);
        $this->actingAs($user);
        $state = State::create(['code' => 'VE24', 'name' => 'La Guaira']);
        $municipality = Municipality::create(['state_id' => $state->id, 'code' => 'VE2401', 'name' => 'Vargas']);
        $parish = Parish::create(['municipality_id' => $municipality->id, 'code' => 'VE240104', 'name' => 'Catia La Mar',
            'latitude' => 10.5741339, 'longitude' => -67.0536908]);
        $location = [
            'name' => 'Vía Eterna. Segundo de Jabillos', 'state_id' => $state->id,
            'municipality_id' => $municipality->id, 'parish_id' => $parish->id,
            'installation_type' => 'Comunidad / Espacio Comunitario',
            'latitude' => 10.5741339, 'longitude' => -67.0536908,
        ];
        if ($path === 'place-create') {
            return [route('place-names.store'), 'post', $location];
        }
        $place = PlaceName::create($location);
        if ($path === 'place-update') {
            return [route('place-names.update', $place), 'put', $location];
        }
        $sector = Sector::create(['name' => 'Protección', 'slug' => 'coordinate-test']);
        $payload = $this->reportProjectContext($user, $state, $sector) + [
            'report_date' => today()->toDateString(), 'organization' => 'ASONACOP',
            'place_name' => $place->name,
        ] + $location;
        unset($payload['name']);
        $person = [
            'has_informed_consent' => true, 'full_name' => 'Persona de prueba',
            'birth_date' => today()->subYears(25)->toDateString(), 'sex' => 'Mujer',
            'disability' => 'Ninguna', 'ethnicity' => 'Ninguna', 'pregnant_lactating' => 'Ninguna', 'is_recurrent' => false,
        ];

        return $path === 'beneficiary'
            ? [route('beneficiaries.store'), 'postJson', $payload + ['beneficiary' => $person]]
            : [route('reports.store'), 'post', $payload + ['beneficiaries' => [$person]]];
    }

    private function providerAddress(): array
    {
        return [
            'suburb' => 'El Piache', 'town' => 'Terrazas de Alto Picure',
            'municipality' => 'Parroquia Catia La Mar', 'county' => 'Municipio Vargas',
            'state' => 'Vargas', 'country_code' => 've',
        ];
    }
}
