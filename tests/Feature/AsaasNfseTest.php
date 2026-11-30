<?php

namespace Tests\Feature;

use App\Filament\Resources\Clients\Pages\CreateClient;
use App\Filament\Resources\Clients\Pages\EditClient;
use App\Filament\Resources\Nfses\Pages\ListNfses;
use App\Filament\Resources\Nfses\Pages\InvoicePendingList;
use App\Filament\Resources\NfseServiceCodes\Pages\EditNfseServiceCode;
use App\Filament\Resources\Contracts\Pages\ListContracts;
use App\Filament\Resources\Receivables\Pages\ListReceivables;
use App\Models\Category;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Receivable;
use App\Models\Nfse;
use App\Models\NfseServiceCode;
use App\Models\User;
use App\Services\Asaas\Api;
use App\Services\Asaas\Fiscal;
use App\Services\Asaas\Catalog;
use App\Services\Asaas\Documents;
use App\Services\Asaas\Invoices;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AsaasNfseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'asaas.environment' => 'sandbox',
            'asaas.sandbox.key' => '$aact_hmlg_ficticia',
            'asaas.sandbox.webhook_token' => str_repeat('x', 40),
            'asaas.sandbox.national_portal_confirmed' => true,
        ]);
        Http::preventStrayRequests();
    }

    public function test_webhook_rejects_invalid_token_and_deduplicates_authenticated_events(): void
    {
        $url = '/api/webhooks/asaas/invoices';
        $event = ['id' => 'evt_1', 'event' => 'INVOICE_AUTHORIZED', 'invoice' => ['id' => 'inv_1']];
        $this->postJson($url, $event)->assertUnauthorized();
        $header = ['asaas-access-token' => str_repeat('x', 40)];
        $this->postJson($url, $event, $header)->assertOk();
        $this->postJson($url, $event, $header)->assertOk();
        $this->assertDatabaseCount('asaas_invoice_events', 1);
        $this->assertDatabaseHas('asaas_invoice_events', ['environment' => 'sandbox', 'event_id' => 'evt_1']);
    }

    public function test_production_remains_blocked_under_tests_even_with_enable_flag(): void
    {
        config(['asaas.environment' => 'production', 'asaas.production_enabled' => true]);

        $this->expectException(RuntimeException::class);
        Api::environment();
    }

    public function test_fiscal_import_keeps_an_environment_snapshot_without_secrets(): void
    {
        Http::fake([
            '*/fiscalInfo/' => Http::response([
                'object' => 'customerFiscalInfo', 'simplesNacional' => true,
                'municipalInscription' => '123', 'certificateSent' => true, 'certificatePassword' => 'never-store',
            ]),
            '*/myAccount/commercialInfo/' => Http::response(['city' => ['ibgeCode' => '1709500']]),
            '*/fiscalInfo/municipalOptions' => Http::response(['supportsCancellation' => true]),
        ]);

        $fiscal = app(Fiscal::class);
        $fiscal->import($fiscal->read());
        $snapshot = $fiscal->snapshot();

        self::assertSame('sandbox', $snapshot->environment);
        self::assertStringNotContainsString('never-store', $snapshot->settings);
        self::assertTrue(json_decode($snapshot->settings, true)['supportsCancellation']);
    }

    public function test_only_administrators_can_test_asaas_from_the_invoice_list(): void
    {
        $user = User::factory()->create();
        $user->givePermissionTo(Permission::findOrCreate('ViewAny:Nfse', 'web'));
        $this->mock(Fiscal::class)->shouldReceive('read')->atLeast()->once()->andReturn([
            'companyName' => 'Empresa de teste',
            'useNationalPortal' => true,
            'rpsSerie' => '10001',
        ]);
        app(Fiscal::class)->shouldReceive('nationalPortalConfirmed')->andReturn(true);

        Livewire::actingAs($user)->test(ListNfses::class)->assertActionHidden('testarAsaas');

        $user->assignRole(Role::findOrCreate('administrador', 'web'));
        $page = Livewire::actingAs($user)->test(ListNfses::class)
            ->assertActionVisible('testarAsaas')
            ->mountAction('testarAsaas')
            ->assertActionMounted('testarAsaas');

        $details = $page->instance()->getMountedAction()->getModalContent()->render();
        self::assertStringContainsString('Consulta fiscal concluída', $details);
        self::assertStringContainsString('Empresa de teste', $details);
        self::assertStringContainsString('Portal Nacional ativo', $details);
        self::assertStringContainsString('Confirmação do Portal Nacional no Isabelle', $details);
        self::assertStringContainsString('10001', $details);
    }

    public function test_authorized_user_can_open_the_standalone_invoice_form(): void
    {
        $user = User::factory()->create();
        foreach (['ViewAny:Nfse', 'Create:Nfse'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        $draft = NfseServiceCode::create([
            'tipo_servico' => '1714',
            'descricao' => 'IMPLEMENTACAO DA NR-1 (SAUDE MENTAL)',
            'ativo' => true,
            'created_by' => $user->id,
            'asaas_sandbox' => [
                'approved' => false,
                'code' => '1714',
                'taxes' => ['nbsCode' => '1.2301.99.00'],
            ],
        ]);

        $client = Client::create([
            'tipo_pessoa' => 'pf', 'cnpj_cpf' => '52998224725', 'razao_social' => 'Cliente de teste',
            'created_by' => $user->id,
        ]);

        Livewire::actingAs($user)->test(ListNfses::class)
            ->assertSee('Emitir NFS-e')
            ->mountAction('emitirNfse')
            ->assertActionMounted('emitirNfse')
            ->assertFormFieldExists('effective_date')
            ->assertFormFieldExists('retain_iss')
            ->assertFormFieldExists('client_id', fn (Select $field): bool => $field->isSearchable()
                && $field->getOptions() === [$client->id => 'Cliente de teste'])
            ->assertFormFieldExists('valor', function (TextInput $field): bool {
                $field->state('1.234,56');

                return $field->getPlaceholder() === '0,00'
                    && isset($field->getExtraAlpineAttributes()['x-on:input.capture'])
                    && $field->getStateToDehydrate('1.234,56')[$field->getStatePath()] === '1234.56';
            })
            ->assertFormFieldExists('nfse_service_code_id', function (Select $field) use ($draft): bool {
                $options = $field->getOptions();

                self::assertStringNotContainsString('O serviço selecionado', (string) $field->getChildSchema(Select::BELOW_CONTENT_SCHEMA_KEY)?->toHtmlString());

                return str_contains($options[$draft->id] ?? '', 'configuração fiscal pendente')
                    && ! array_key_exists($draft->id, $field->getEnabledOptions());
            })
            ->set('mountedActions.0.data.nfse_service_code_id', (string) $draft->id)
            ->assertFormFieldExists('nfse_service_code_id', fn (Select $field): bool => str_contains(
                (string) $field->getChildSchema(Select::BELOW_CONTENT_SCHEMA_KEY)?->toHtmlString(),
                'O serviço selecionado tem configuração fiscal pendente',
            ));
    }

    public function test_invoice_list_renders_breadcrumb_filters_and_read_only_details(): void
    {
        [$user, $client] = $this->invoiceFixtures();
        foreach (['ViewAny:Nfse', 'View:Nfse', 'Update:Nfse'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        $year = now()->year;
        $category = Category::create(['codigo' => '1', 'descricao' => 'Receita', 'tipo' => 'receita', 'created_by' => $user->id]);
        $contract = Contract::create([
            'client_id' => $client->id, 'category_id' => $category->id, 'numero' => 'NFSE-TESTE',
            'valor_total' => 250, 'data_inicio' => today(), 'data_fim' => today()->addMonth(),
            'tipo_servico' => 'consultoria', 'status' => 'rascunho', 'created_by' => $user->id,
            'forma_pagamento' => 'pix', 'quantidade_parcelas' => 2,
        ]);

        $base = [
            'provider' => 'asaas', 'client_id' => $client->id, 'ambiente' => '2',
            'numero_rps' => 0, 'serie_rps' => '', 'valor' => 100, 'aliquota' => 2.01,
            'discriminacao' => 'Descrição completa de um serviço com mais de quarenta caracteres',
            'item_lista_servico' => '', 'competencia' => "{$year}-11-01", 'created_by' => $user->id,
        ];
        $issued = Nfse::create($base + [
            'numero' => '1000', 'status' => 'emitida', 'asaas_status' => 'AUTHORIZED',
            'contract_id' => $contract->id, 'asaas_environment' => 'sandbox', 'asaas_id' => 'inv_list_test',
            'data_emissao' => "{$year}-11-01",
        ]);
        DB::table('asaas_invoice_events')->insert([
            'environment' => 'sandbox', 'event_id' => 'evt_list_test', 'invoice_id' => $issued->asaas_id,
            'event' => 'INVOICE_AUTHORIZED', 'received_at' => "{$year}-11-01 14:17:14",
        ]);
        $withoutContract = Nfse::create($base + ['status' => 'emitida']);
        $failed = Nfse::create($base + ['status' => 'erro', 'asaas_status' => 'ERROR', 'ultimo_erro' => 'Rejeição de teste']);
        $otherCompetence = Nfse::create(array_replace($base, ['competencia' => "{$year}-10-01", 'status' => 'emitida', 'contract_id' => $contract->id]));
        $page = Livewire::actingAs($user)->test(ListNfses::class)
            ->assertStatus(200)
            ->assertSee('Ambiente de homologação')
            ->assertSee('Todas')
            ->assertSee('Com erro')
            ->assertSet('tableFilters.competencia.ano', $year)
            ->assertCanSeeTableRecords([$issued, $failed, $otherCompetence, $withoutContract])
            ->assertTableActionHidden('cancelarNfse', $failed)
            ->set('activeTab', 'emitida')
            ->filterTable('competencia', ['mes' => 11, 'ano' => $year])
            ->filterTable('cliente', $client->id)
            ->filterTable('contrato', $contract->id)
            ->assertCanSeeTableRecords([$issued])
            ->assertCanNotSeeTableRecords([$failed, $otherCompetence, $withoutContract])
            ->assertTableActionVisible('downloadPdf', $issued)
            ->assertTableActionDisabled('downloadPdf', $issued)
            ->assertTableActionVisible('cancelarNfse', $issued)
            ->mountTableAction('verDetalhesNfse', $issued)
            ->assertSet('mountedActions.0.name', 'verDetalhesNfse');

        self::assertSame(['Financeiro', 'NFSes', 'Listar'], array_values($page->instance()->getBreadcrumbs()));
        $details = $page->instance()->getMountedAction()->getModalContent()->render();
        self::assertStringContainsString($issued->discriminacao, $details);
        self::assertStringContainsString('XML indisponível', $details);
        self::assertStringContainsString("01/11/{$year} 14:17", $details);
        self::assertStringNotContainsString('(autorização recebida)', $details);
        self::assertStringContainsString('Emissão autorizada', $details);
        self::assertStringNotContainsString('INVOICE_AUTHORIZED', $details);

        $issued->update([
            'asaas_pdf_url' => 'https://example.com/nfse.pdf',
            'asaas_xml_url' => 'https://example.com/nfse.xml',
        ]);
        $detailsWithDocuments = Livewire::actingAs($user)->test(ListNfses::class)
            ->mountTableAction('verDetalhesNfse', $issued)
            ->instance()->getMountedAction()->getModalContent()->render();
        foreach (['pdf', 'xml'] as $format) {
            $documentPath = preg_quote("/nfse/{$issued->id}/{$format}?", '~');
            self::assertSame(1, preg_match('~href="([^"]*'.$documentPath.'[^"]+)"~', $detailsWithDocuments, $matches));
            $url = html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            self::assertTrue(\Illuminate\Support\Facades\URL::hasValidSignature(\Illuminate\Http\Request::create($url)));
        }

        config(['asaas.environment' => 'production']);
        Livewire::actingAs($user)->test(ListNfses::class)->assertDontSee('Ambiente de homologação');
    }

    public function test_customer_form_fills_ibge_from_city_or_postal_code_and_clears_it_on_state_change(): void
    {
        Http::fake([
            'servicodados.ibge.gov.br/api/v1/localidades/estados/TO/municipios' => Http::response([
                ['id' => 1709500, 'nome' => 'Gurupi'],
            ]),
            'servicodados.ibge.gov.br/api/v1/localidades/estados/SP/municipios' => Http::response([
                ['id' => 3550308, 'nome' => 'São Paulo'],
            ]),
            'viacep.com.br/ws/01001000/json/' => Http::response([
                'uf' => 'SP', 'localidade' => 'São Paulo', 'ibge' => '3550308',
            ]),
        ]);

        $user = User::factory()->create();
        foreach (['ViewAny', 'Create'] as $ability) {
            $user->givePermissionTo(Permission::findOrCreate("{$ability}:Client", 'web'));
        }

        Livewire::actingAs($user)->test(CreateClient::class)
            ->set('data.uf', 'TO')
            ->set('data.cidade', 'Gurupi')
            ->assertSet('data.municipio_ibge', '1709500')
            ->set('data.uf', 'SP')
            ->assertSet('data.cidade', null)
            ->assertSet('data.municipio_ibge', null)
            ->set('data.cep', '01001-000')
            ->assertSet('data.cidade', 'São Paulo')
            ->assertSet('data.municipio_ibge', '3550308');
    }

    public function test_editing_legacy_customer_requires_the_missing_fiscal_contact_and_address(): void
    {
        $user = User::factory()->create();
        foreach (['ViewAny', 'View', 'Update'] as $ability) {
            $user->givePermissionTo(Permission::findOrCreate("{$ability}:Client", 'web'));
        }
        $client = Client::create([
            'tipo_pessoa' => 'caepf',
            'razao_social' => '',
            'cnpj_cpf' => '52998224725',
            'status' => 'ativo',
            'created_by' => $user->id,
        ]);

        Livewire::actingAs($user)->test(EditClient::class, ['record' => $client->getRouteKey()])
            ->assertStatus(200)
            ->call('save')
            ->assertHasFormErrors([
                'razao_social' => 'required',
                'email' => 'required',
                'cep' => 'required',
                'endereco' => 'required',
                'numero' => 'required',
                'bairro' => 'required',
            ]);
    }

    public function test_mapping_can_be_saved_as_a_draft_but_approval_requires_tax_fields(): void
    {
        $user = User::factory()->create();
        foreach (['ViewAny', 'View', 'Update'] as $ability) {
            $user->givePermissionTo(Permission::findOrCreate("{$ability}:NfseServiceCode", 'web'));
        }
        $service = NfseServiceCode::create([
            'tipo_servico' => '1714',
            'descricao' => 'Serviço de teste',
            'created_by' => $user->id,
            'asaas_sandbox' => ['approved' => false, 'code' => '1714'],
        ]);

        Livewire::actingAs($user)->test(EditNfseServiceCode::class, ['record' => $service->getRouteKey()])
            ->assertStatus(200)
            ->set('data.asaas_sandbox.deductions', '0,00')
            ->call('save')
            ->assertHasNoFormErrors()
            ->set('data.asaas_sandbox.deductions', 'R$ 0,00')
            ->call('save')
            ->assertHasNoFormErrors()
            ->set('data.asaas_sandbox.deductions', '0,')
            ->call('save')
            ->assertHasNoFormErrors()
            ->set('data.asaas_sandbox.deductions', '0,000')
            ->call('save')
            ->assertHasNoFormErrors()
            ->set('data.asaas_sandbox.deductions', '-1,00')
            ->call('save')
            ->assertHasFormErrors(['asaas_sandbox.deductions'])
            ->set('data.asaas_sandbox.deductions', '0,00')
            ->set('data.asaas_sandbox.approved', true)
            ->call('save')
            ->assertHasFormErrors([
                'asaas_sandbox.taxes.federalServiceTaxCode' => 'required',
                'asaas_sandbox.taxes.iss' => 'required',
            ]);

        self::assertSame('0.00', $service->fresh()->asaas_sandbox['deductions']);
        self::assertFalse($service->fresh()->asaas_sandbox['approved']);
    }

    public function test_catalogue_checks_exact_code_without_emitting_an_invoice(): void
    {
        Http::fake(['*/fiscalInfo/federalServiceCodes*' => Http::response([
            'data' => [['code' => '040801', 'description' => 'Serviço de teste']],
        ])]);

        $catalog = app(Catalog::class);
        self::assertTrue($catalog->federalServiceExists('040801'));
        self::assertFalse($catalog->federalServiceExists('040802'));
        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && $request['code'] === '040801');
    }

    public function test_authorized_pdf_download_does_not_expose_api_credentials(): void
    {
        Http::fake(['https://api-sandbox.asaas.com/invoice-test.pdf' => Http::response('%PDF-test')]);
        $note = new Nfse([
            'provider' => 'asaas',
            'data_emissao' => now(),
            'asaas_pdf_url' => 'https://api-sandbox.asaas.com/invoice-test.pdf',
        ]);

        $response = app(Documents::class)->download($note, 'pdf');
        self::assertSame('application/pdf', $response->headers->get('Content-Type'));
        self::assertSame('%PDF-test', $response->getContent());
        Http::assertSent(fn (Request $request) => ! $request->hasHeader('access_token'));
    }

    public function test_now_requests_issuance_once_for_the_same_invoice_scheduled_today(): void
    {
        $note = new Nfse([
            'provider' => 'asaas', 'asaas_environment' => 'sandbox',
            'asaas_status' => 'SCHEDULED', 'status' => 'pendente',
            'asaas_id' => 'inv_1', 'asaas_customer_id' => 'cus_1',
            'asaas_reference' => (string) Str::uuid(),
            'asaas_request' => ['issueNow' => true, 'effectiveDate' => today()->toDateString()],
            'created_by' => User::factory()->create()->id, 'numero_rps' => 0, 'serie_rps' => '',
            'valor' => 100, 'aliquota' => 0, 'item_lista_servico' => '', 'discriminacao' => 'Teste',
        ]);
        $note->save();
        $remote = ['id' => 'inv_1', 'externalReference' => $note->asaas_reference, 'customer' => 'cus_1'];

        Http::fake([
            '*/invoices/inv_1/authorize' => Http::response($remote + ['status' => 'AUTHORIZED', 'number' => '1']),
            '*/invoices/inv_1' => Http::response($remote + ['status' => 'SCHEDULED']),
        ]);

        $invoices = app(Invoices::class);
        $this->postJson('/api/webhooks/asaas/invoices', [
            'id' => 'evt_scheduled_now', 'event' => 'INVOICE_CREATED', 'invoice' => ['id' => 'inv_1'],
        ], ['asaas-access-token' => str_repeat('x', 40)])->assertOk();
        $this->assertDatabaseMissing('asaas_invoice_events', ['event_id' => 'evt_scheduled_now', 'processed_at' => null]);
        self::assertTrue($invoices->refresh($note->fresh()));
        self::assertSame('AUTHORIZED', $note->fresh()->asaas_status);
        self::assertSame('1', $note->fresh()->numero);
        self::assertNotEmpty($note->fresh()->asaas_request['authorizationStartedAt']);
        self::assertCount(1, Http::recorded(fn (Request $request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/invoices/inv_1/authorize')));
    }

    public function test_automatic_and_manual_authorization_retries_use_the_existing_invoice(): void
    {
        $note = Nfse::create([
            'provider' => 'asaas', 'asaas_environment' => 'sandbox', 'ambiente' => '2',
            'asaas_status' => 'SCHEDULED', 'status' => 'pendente',
            'asaas_id' => 'inv_retry', 'asaas_customer_id' => 'cus_1',
            'asaas_reference' => (string) Str::uuid(),
            'asaas_request' => [
                'issueNow' => true, 'effectiveDate' => today()->addDay()->toDateString(),
                'authorizationStartedAt' => now()->subMinutes(4)->toIso8601String(),
            ],
            'asaas_checked_at' => now()->subMinutes(4),
            'created_by' => User::factory()->create()->id, 'numero_rps' => 0, 'serie_rps' => '',
            'valor' => 100, 'aliquota' => 0, 'item_lista_servico' => '', 'discriminacao' => 'Teste',
        ]);
        $remote = ['id' => 'inv_retry', 'externalReference' => $note->asaas_reference, 'customer' => 'cus_1'];
        Http::preventStrayRequests();
        Http::fake([
            '*/invoices/inv_retry/authorize' => Http::sequence()
                ->push($remote + ['status' => 'ERROR'])
                ->push($remote + ['status' => 'SYNCHRONIZED']),
            '*/invoices/inv_retry' => Http::sequence()
                ->push($remote + ['status' => 'SCHEDULED'])
                ->push($remote + ['status' => 'ERROR']),
        ]);
        $this->mock(Fiscal::class)->shouldReceive('forEmission')->once()->andReturn([]);

        $this->artisan('nfse:reconcile-asaas')->assertSuccessful();
        self::assertSame('ERROR', $note->refresh()->asaas_status);
        self::assertNotEmpty($note->asaas_request['authorizationRetriedAt']);
        $this->artisan('nfse:reconcile-asaas')->assertSuccessful();
        Http::assertSentCount(2);

        self::assertTrue(app(Invoices::class)->retryFiscalError($note));
        self::assertSame('SYNCHRONIZED', $note->refresh()->asaas_status);
        Http::assertSentCount(4);
        $this->assertDatabaseCount('nfses', 1);
    }

    public function test_invoice_timeout_reconciles_without_reposting_and_ignores_old_status(): void
    {
        [$user, $client, $service] = $this->invoiceFixtures();
        $service = $service->fresh();
        $invoices = app(Invoices::class);
        $request = ['valor' => 100, 'issuance_mode' => 'now', 'retain_iss' => true, 'competencia' => today()->toDateString(), 'effective_date' => today()->toDateString(), 'discriminacao' => 'Teste'];
        $requestId = (string) Str::uuid();

        $client->numero = null;
        try {
            $invoices->queue($client, $service, $request, $user->id, null, $requestId);
            self::fail('O cadastro incompleto deve impedir a criação da solicitação.');
        } catch (\App\Services\Asaas\IntegrationException $exception) {
            self::assertSame('Corrija no cadastro do cliente: número do endereço.', $exception->getMessage());
        }
        $this->assertDatabaseCount('nfses', 0);
        $client->refresh();

        $note = $invoices->queue($client, $service, $request, $user->id, null, $requestId);
        $note->update(['asaas_status' => 'LOCAL_ERROR', 'status' => 'erro']);
        $originalReference = $note->asaas_reference;
        $invoices->retryLocalError($note, $request['effective_date']);
        $note->refresh();
        self::assertSame('QUEUED', $note->asaas_status);
        self::assertSame($originalReference, $note->asaas_reference);
        self::assertFalse($invoices->canRetryLocalError($note));

        self::assertSame('1', $note->iss_retido);
        $withoutRetention = $invoices->queue($client, $service, array_replace($request, ['retain_iss' => false]), $user->id, null, (string) Str::uuid());
        self::assertSame('2', $withoutRetention->iss_retido);
        self::assertFalse($withoutRetention->asaas_request['mapping']['taxes']['retainIss']);
        self::assertSame($note->id, $invoices->queue($client, $service, $request, $user->id, null, $requestId)->id);
        $remote = ['id' => 'inv_1', 'externalReference' => $note->asaas_reference, 'customer' => 'cus_1'];
        $posts = 0;
        Http::fake(function (Request $request) use ($remote, &$posts) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            return match ([$request->method(), $path]) {
                ['GET', '/v3/fiscalInfo/'] => Http::response(['object' => 'customerFiscalInfo',
                    'simplesNacional' => true, 'certificateSent' => true]),
                ['GET', '/v3/fiscalInfo/municipalOptions'] => Http::response(['supportsCancellation' => true]),
                ['GET', '/v3/myAccount/commercialInfo/'] => Http::response(['city' => ['ibgeCode' => '1709500']]),
                ['GET', '/v3/customers'] => Http::response(['data' => []]),
                ['POST', '/v3/customers'] => Http::response([
                    'id' => 'cus_1', 'cpfCnpj' => '52998224725', 'name' => 'Cliente Fictício',
                    'address' => 'Rua Teste', 'addressNumber' => '10', 'province' => 'Centro', 'postalCode' => '77400000',
                ]),
                ['POST', '/v3/invoices'] => (function () use ($request, &$posts) {
                    $posts++;
                    self::assertSame('cus_1', $request['customer']);
                    self::assertSame(today()->addDay()->toDateString(), $request['effectiveDate']);
                    self::assertTrue($request['taxes']['retainIss']);
                    self::assertArrayNotHasKey('payment', $request->data());
                    self::assertArrayNotHasKey('installment', $request->data());

                    return Http::failedConnection();
                })(),
                ['GET', '/v3/invoices'] => Http::response(['data' => [$remote + ['status' => 'AUTHORIZED']], 'hasMore' => false]),
                ['GET', '/v3/invoices/inv_1'] => Http::response($remote + ['status' => 'SCHEDULED']),
                ['POST', '/v3/invoices/inv_1/cancel'] => Http::response($remote + ['status' => 'PROCESSING_CANCELLATION']),
            };
        });

        $invoices->submit($note);
        self::assertSame('SUBMITTING', $note->fresh()->asaas_status);
        $invoices->submit($note->fresh());
        self::assertSame(1, $posts);
        self::assertTrue($invoices->refresh($note->fresh()));
        self::assertTrue($invoices->refresh($note->fresh()));
        self::assertSame('AUTHORIZED', $note->fresh()->asaas_status);
        self::assertSame(1, DB::table('asaas_customers')->count());
        $invoices->cancel($note->fresh(), 'Cancelamento em teste');
        self::assertSame('PROCESSING_CANCELLATION', $note->fresh()->asaas_status);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/cancel')
            && $request['cancelOnlyOnAsaas'] === false);

        $legacy = $note->replicate(['asaas_source', 'asaas_id', 'asaas_reference']);
        $legacy->provider = 'geranet';
        $legacy->save();
        self::assertFalse($invoices->refresh($legacy));
        self::assertSame('geranet', Nfse::find($legacy->id)->provider);
    }

    public function test_contracts_and_receivables_offer_only_individual_invoice_actions(): void
    {
        [$user, $client, $service] = $this->invoiceFixtures();
        foreach (['ViewAny:Contract', 'ViewAny:Receivable', 'View:Receivable', 'Create:Nfse', 'View:Nfse', 'ViewAny:Nfse'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        $this->actingAs($user);
        $category = Category::create(['codigo' => '1', 'descricao' => 'Receita', 'tipo' => 'receita', 'created_by' => $user->id]);
        $contract = Contract::create([
            'client_id' => $client->id, 'category_id' => $category->id, 'numero' => 'NFSE-1',
            'valor_total' => 200, 'data_inicio' => today(), 'data_fim' => today()->addMonth(),
            'tipo_servico' => 'consultoria', 'status' => 'ativo', 'created_by' => $user->id,
            'forma_pagamento' => 'pix', 'quantidade_parcelas' => 2,
        ])->fresh();

        $rows = $contract->receivables()->orderBy('id')->get()->values()
            ->map(fn (Receivable $receivable, int $index): array => [
                'receivable_id' => $receivable->id, 'nfse_service_code_id' => $service->id,
                'retain_iss' => $index === 0, 'competencia' => today()->toDateString(), 'discriminacao' => 'Serviço prestado',
            ])->all();
        foreach ([ListContracts::class, ListReceivables::class] as $page) {
            Livewire::actingAs($user)->test($page)
                ->assertTableActionExists('emitirNfse')
                ->assertTableBulkActionDoesNotExist('emitirNfseLote');
        }

        $firstReceivable = Receivable::findOrFail($rows[0]['receivable_id']);
        $secondReceivable = Receivable::findOrFail($rows[1]['receivable_id']);
        foreach ([
            [ListContracts::class, $contract, 'Contrato NFSE-1 (integral)'],
            [ListReceivables::class, $firstReceivable, 'Parcela 1 do contrato NFSE-1'],
        ] as [$pageClass, $record, $origin]) {
            $page = Livewire::actingAs($user)->test($pageClass)->mountTableAction('emitirNfse', $record);
            self::assertStringContainsString($origin, (string) $page->instance()->getMountedAction()->getModalDescription());
        }
        $period = ['mes' => $firstReceivable->data_vencimento->month, 'ano' => $firstReceivable->data_vencimento->year];
        Livewire::actingAs($user)->test(InvoicePendingList::class)
            ->assertStatus(200)
            ->filterTable('periodo', $period)
            ->filterTable('client_id', $client->id)
            ->filterTable('contract_id', $contract->id)
            ->assertCanSeeTableRecords([$firstReceivable])
            ->assertTableActionVisible('emitirNfse', $firstReceivable)
            ->assertTableColumnStateSet('situacao_fiscal', 'sem_nota', $firstReceivable);

        $invoices = app(Invoices::class);
        foreach ($rows as $row) {
            $receivable = Receivable::findOrFail($row['receivable_id']);
            $data = $row + ['valor' => $receivable->valor, 'issuance_mode' => 'now'];
            $note = $invoices->queue($client, $service, $data, $user->id, $receivable, '');
            self::assertSame($note->id, $invoices->queue($client, $service, $data, $user->id, $receivable, '')->id);
        }

        $this->assertDatabaseCount('nfses', 2);
        self::assertSame(['1', '2'], Nfse::orderBy('receivable_id')->pluck('iss_retido')->all());
        $firstReceivable->nfses()->firstOrFail()->update(['status' => 'emitida', 'asaas_status' => 'AUTHORIZED', 'numero' => '123']);
        Livewire::actingAs($user)->test(InvoicePendingList::class)
            ->filterTable('periodo', $period)
            ->assertCanNotSeeTableRecords([$firstReceivable])
            ->filterTable('situacao_fiscal', 'emitida')
            ->assertCanSeeTableRecords([$firstReceivable])
            ->assertCanNotSeeTableRecords([$secondReceivable])
            ->assertTableActionVisible('verNfseOrigem', $firstReceivable)
            ->assertTableActionHidden('emitirNfse', $firstReceivable)
            ->filterTable('periodo', ['mes' => null, 'ano' => null])
            ->filterTable('situacao_fiscal', 'em_andamento')
            ->assertCanSeeTableRecords([$secondReceivable]);
        $receivablesPage = Livewire::actingAs($user)->test(ListReceivables::class)
            ->assertTableActionHidden('emitirNfse', $firstReceivable)
            ->assertTableActionVisible('verNfseOrigem', $firstReceivable)
            ->assertTableColumnStateSet('nfse_origem', 'Emitida', $firstReceivable)
            ->mountTableAction('verNfseOrigem', $firstReceivable);
        $summary = (string) $receivablesPage->instance()->getMountedAction()->getModalDescription();
        self::assertStringContainsString('<div><strong>Nota vinculada:</strong> <span style="font-family: system-ui, sans-serif">Nº</span> 123</div>', $summary);
        self::assertStringContainsString('<div><strong>Situação:</strong> Emitida</div>', $summary);
        Livewire::actingAs($user)->test(ListContracts::class)
            ->assertTableActionHidden('emitirNfse', $contract)
            ->assertTableActionVisible('verNfseOrigem', $contract)
            ->assertTableColumnStateSet('nfse_origem', 'Emitida 1/2', $contract);

        Http::assertNothingSent();

        $this->expectExceptionMessage('Já existe NFS-e para o contrato integral ou para uma parcela dessa vigência.');
        app(Invoices::class)->queue($client, $service, $rows[0] + ['valor' => 200, 'issuance_mode' => 'now'], $user->id, $contract, '');
    }

    private function invoiceFixtures(): array
    {
        $user = User::factory()->create();
        $client = Client::create([
            'created_by' => $user->id,
            'tipo_pessoa' => 'pf', 'cnpj_cpf' => '52998224725', 'razao_social' => 'Cliente Fictício',
            'cep' => '77400000', 'email' => 'test@example.test', 'endereco' => 'Rua Teste', 'numero' => '10', 'bairro' => 'Centro',
        ]);
        $service = NfseServiceCode::create([
            'created_by' => $user->id,
            'tipo_servico' => 'TESTE', 'descricao' => 'Serviço de teste', 'item_lista_servico' => '1.01',
            'aliquota' => 2, 'ativo' => true,
            'asaas_sandbox' => [
                'approved' => true, 'code' => '1.01', 'deductions' => 0,
                'taxes' => ['retainIss' => false, 'federalServiceTaxCode' => '010101', 'iss' => 2,
                    'pis' => 0, 'cofins' => 0, 'csll' => 0, 'inss' => 0, 'ir' => 0],
            ],
        ]);

        return [$user, $client, $service];
    }

}
