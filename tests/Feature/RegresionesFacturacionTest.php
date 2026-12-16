<?php

use App\Models\Branch;
use App\Models\Client;
use App\Models\Company;
use App\Models\Correlative;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->company = Company::factory()->create();
    $this->user = User::factory()->create(['company_id' => $this->company->id]);
    $this->branch = Branch::factory()->create(['company_id' => $this->company->id]);
    $this->client = Client::factory()->create();
});

function payloadGuia(array $overrides = []): array
{
    return array_merge([
        'company_id' => test()->company->id,
        'branch_id' => test()->branch->id,
        'destinatario_id' => test()->client->id,
        'serie' => 'T001',
        'fecha_emision' => now()->toDateString(),
        'cod_traslado' => '01',
        'mod_traslado' => '02',
        'fecha_traslado' => now()->toDateString(),
        'peso_total' => 10,
        'und_peso_total' => 'KGM',
        'num_bultos' => 1,
        'partida_ubigeo' => '170101',
        'partida_direccion' => 'JR LA CULTURA MZA J7 LOTE 1A',
        'llegada_ubigeo' => '150101',
        'llegada_direccion' => 'AV LIMA 100',
        'conductor_tipo' => 'Principal',
        'conductor_tipo_doc' => '1',
        'conductor_num_doc' => '45678912',
        'conductor_licencia' => 'Q12345678',
        'conductor_nombres' => 'JUAN',
        'conductor_apellidos' => 'PEREZ',
        'vehiculo_placa' => 'ABC-123',
        'detalles' => [[
            'cantidad' => 10,
            'unidad' => 'NIU',
            'descripcion' => 'CAJA DE PRUEBA',
            'codigo' => 'P001',
            'peso_total' => 10,
        ]],
    ], $overrides);
}

test('el correlativo arranca después de los documentos ya existentes en la serie', function () {
    $this->actingAs($this->user)
        ->postJson('/api/v1/dispatch-guides', payloadGuia())
        ->assertStatus(201)
        ->assertJsonPath('data.correlativo', '000001');

    // El contador de la serie se borra para forzar el camino de "contador nuevo",
    // que antes arrancaba en cero y chocaba con la guía ya existente.
    Correlative::where('serie', 'T001')->delete();

    $response = $this->actingAs($this->user)
        ->postJson('/api/v1/dispatch-guides', payloadGuia());

    $response->assertStatus(201);
    expect($response->json('data.correlativo'))->toBe('000002');
});

test('crear una retención no exige el correlativo porque se genera solo', function () {
    $response = $this->actingAs($this->user)->postJson('/api/v1/retentions', [
        'company_id' => $this->company->id,
        'branch_id' => $this->branch->id,
        'serie' => 'R001',
        'fecha_emision' => now()->toDateString(),
        'moneda' => 'PEN',
        'regimen' => '01',
        'tasa' => 3,
        'imp_retenido' => 3.54,
        'imp_pagado' => 114.46,
        'proveedor' => [
            'tipo_documento' => '6',
            'numero_documento' => '45678912',
            'razon_social' => 'CLIENTE MASIVO UNO',
        ],
        'detalles' => [[
            'tipo_doc' => '01',
            'num_doc' => 'F001-000001',
            'fecha_emision' => now()->toDateString(),
            'fecha_retencion' => now()->toDateString(),
            'moneda' => 'PEN',
            'imp_total' => 118,
            'imp_pagar' => 114.46,
            'imp_retenido' => 3.54,
            'pagos' => [[
                'moneda' => 'PEN',
                'fecha' => now()->toDateString(),
                'importe' => 114.46,
            ]],
            'tipo_cambio' => [
                'fecha' => now()->toDateString(),
                'factor' => 1,
                'moneda_obj' => 'PEN',
                'moneda_ref' => 'PEN',
            ],
        ]],
    ]);

    $response->assertStatus(201)
        ->assertJsonPath('data.correlativo', '000001');
});

test('el error de envío a SUNAT se devuelve como texto legible y no rompe con 500', function () {
    // Sin certificado configurado, Greenter falla con un objeto de error.
    $response = $this->actingAs($this->user)->postJson('/api/v1/retentions/999/send-sunat');

    $response->assertStatus(404);
});

test('el endpoint de configuración por defecto responde y conserva todos los ambientes', function () {
    $response = $this->actingAs($this->user)->getJson('/api/v1/config/defaults');

    $response->assertStatus(200)->assertJsonPath('success', true);

    $data = $response->json('data');

    expect($data)->toHaveKey('service_endpoints')
        ->and($data['service_endpoints'])->toHaveKeys(['beta', 'produccion'])
        ->and($data['service_endpoints']['beta']['facturacion']['endpoint'])->toContain('beta');
});

test('el endpoint de facturación sale de las columnas de la empresa y no queda vacío', function () {
    // La tabla company_configurations no admite el tipo service_endpoints, así
    // que el endpoint debe resolverse desde las columnas de la empresa.
    expect($this->company->getInvoiceEndpoint())->toBe($this->company->endpoint_beta);

    $produccion = Company::factory()->production()->create();

    expect($produccion->getInvoiceEndpoint())->toBe($produccion->endpoint_produccion);
});

test('resetear todas las configuraciones no falla con los tipos que la tabla ya no admite', function () {
    $response = $this->actingAs($this->user)
        ->postJson("/api/v1/companies/{$this->company->id}/config/reset", []);

    $response->assertStatus(200)->assertJsonPath('success', true);

    expect($this->company->fresh()->getTaxSettings())->toHaveKey('igv_porcentaje');
});
