<?php

namespace Tests\Feature;

use App\Modules\Integrations\Zoho\Support\ZohoTokenVault;
use App\Modules\Integrations\Zoho\ZohoManager;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class ZohoIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'zoho.driver' => 'http',
            'zoho.dc' => 'com',
            'zoho.accounts_base_url' => null,
            'zoho.api_base_url' => null,
            'zoho.client_id' => '1000.TESTCLIENT',
            'zoho.client_secret' => 'testsecret',
            'zoho.refresh_token' => null,
            'zoho.organization_id' => '400000000000444',
            'zoho.token_store' => 'array',
        ]);
    }

    public function test_the_manager_builds_the_http_driver_from_config(): void
    {
        config(['zoho.driver' => 'http']);

        $this->assertSame('http', ZohoManager::make()->driverName());
    }

    public function test_the_log_driver_answers_in_zohos_shape_without_calling_zoho(): void
    {
        config(['zoho.driver' => 'log']);

        Http::fake();

        $zoho = ZohoManager::make();

        $this->assertSame('log', $zoho->driverName());
        $this->assertSame(['data' => [], 'links' => []], $zoho->get('/contacts'));
        $this->assertSame(['data' => []], $zoho->post('/invoices', ['contact_name' => 'Shwe Coding']));
        $this->assertSame(['connected' => false, 'driver' => 'log'], $zoho->connect('1000.code'));

        Http::assertNothingSent();
    }

    public function test_an_unrecognised_driver_refuses_instead_of_guessing(): void
    {
        config(['zoho.driver' => 'htp']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The Zoho integration is disabled');

        ZohoManager::make()->get('/contacts');
    }

    public function test_the_grant_code_is_exchanged_as_query_parameters(): void
    {
        Http::fake([
            'accounts.zoho.com/*' => Http::response([
                'access_token' => 'access-first',
                'refresh_token' => 'refresh-first',
                'expires_in' => 3600,
                'scope' => 'ZohoBooks.fullAccess.all',
                'token_type' => 'Bearer',
            ]),
        ]);

        $connected = ZohoManager::make()->connect('1000.grantcode');

        // The answer says the pair is held without repeating either token.
        $this->assertSame([
            'connected' => true,
            'scope' => 'ZohoBooks.fullAccess.all',
            'expires_in' => 3600,
            'refresh_token_stored' => true,
        ], $connected);

        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://accounts.zoho.com/oauth/v2/token?grant_type=authorization_code&code=1000.grantcode&client_id=1000.TESTCLIENT&client_secret=testsecret';
        });
    }

    public function test_books_calls_carry_the_zoho_header_and_the_configured_organization(): void
    {
        $this->storeTokens('access-live');

        Http::fake([
            'www.zohoapis.com/*' => Http::response(['data' => [['contact_id' => '1', 'contact_name' => 'Shwe Coding']]]),
        ]);

        $result = ZohoManager::make()->get('/contacts');

        $this->assertSame('Shwe Coding', $result['data'][0]['contact_name']);

        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://www.zohoapis.com/books/v3/contacts?organization_id=400000000000444'
                && $request->hasHeader('Authorization', 'Zoho-oauthtoken access-live');
        });
    }

    public function test_a_write_is_sent_as_json_because_books_refuses_a_form_body(): void
    {
        $this->storeTokens('access-live');

        Http::fake([
            'www.zohoapis.com/*' => Http::response(['data' => ['invoice_id' => '9']]),
        ]);

        $result = ZohoManager::make()->post('/invoices', [
            'contact_name' => 'Shwe Coding',
            'line_items' => [['name' => 'Logo redesign']],
        ]);

        $this->assertSame('9', $result['data']['invoice_id']);

        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'POST'
                && $request->isJson()
                && $request['contact_name'] === 'Shwe Coding'
                && str_starts_with($request->url(), 'https://www.zohoapis.com/books/v3/invoices?organization_id=');
        });
    }

    public function test_the_data_center_decides_both_hosts(): void
    {
        config(['zoho.dc' => 'eu']);

        $this->storeTokens('access-live');

        Http::fake([
            'www.zohoapis.eu/*' => Http::response(['data' => []]),
            'accounts.zoho.eu/*' => Http::response(['access_token' => 'access-eu', 'expires_in' => 3600]),
        ]);

        $zoho = ZohoManager::make();

        $zoho->get('/invoices');
        $zoho->connect('1000.code');

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://www.zohoapis.eu/books/v3/invoices?organization_id=400000000000444');
        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://accounts.zoho.eu/oauth/v2/token?grant_type=authorization_code'));
    }

    public function test_an_expired_access_token_is_refreshed_without_losing_the_refresh_token(): void
    {
        $this->storeTokens('access-stale', 'refresh-kept', expiresIn: 30);

        Http::fake([
            'accounts.zoho.com/*' => Http::response(['access_token' => 'access-new', 'expires_in' => 3600, 'token_type' => 'Bearer']),
            'www.zohoapis.com/*' => Http::response(['data' => []]),
        ]);

        ZohoManager::make()->get('/items');

        Http::assertSent(function (Request $request): bool {
            return str_starts_with($request->url(), 'https://accounts.zoho.com/oauth/v2/token?grant_type=refresh_token')
                && str_contains($request->url(), 'refresh_token=refresh-kept');
        });

        // A refresh answer carries no refresh token of its own, so the one consent gave has to survive it.
        $this->assertSame([
            'access_token' => 'access-new',
            'refresh_token' => 'refresh-kept',
        ], array_intersect_key((new ZohoTokenVault('array'))->get(), array_flip(['access_token', 'refresh_token'])));
    }

    public function test_a_refused_token_gets_one_fresh_attempt(): void
    {
        $this->storeTokens('access-invalid', 'refresh-kept', expiresIn: 3600);

        Http::fake([
            'accounts.zoho.com/*' => Http::response(['access_token' => 'access-new', 'expires_in' => 3600]),
            'www.zohoapis.com/*' => Http::sequence()
                ->push(['error' => ['code' => 'INVALID_OAUTHTOKEN', 'message' => 'The OAuth token is not valid.']], 401)
                ->push(['data' => [['invoice_number' => 'INV-0007']]]),
        ]);

        $result = ZohoManager::make()->get('/invoices');

        $this->assertSame('INV-0007', $result['data'][0]['invoice_number']);
        $this->assertCount(1, Http::recorded(fn (Request $request): bool => str_starts_with($request->url(), 'https://accounts.zoho.com/')));
    }

    public function test_zoho_errors_are_surfaced_with_their_code(): void
    {
        $this->storeTokens('access-live');

        Http::fake([
            'www.zohoapis.com/*' => Http::response([
                'error' => ['code' => 'MANDATE_NOT_FOUND', 'message' => 'No organization found for the given id.'],
            ], 400),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Zoho get /invoices failed: MANDATE_NOT_FOUND No organization found for the given id.');

        ZohoManager::make()->get('/invoices');
    }

    public function test_missing_credentials_name_the_setting_to_fix(): void
    {
        config(['zoho.client_id' => '', 'zoho.client_secret' => '']);

        Http::fake();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ZOHO_CLIENT_ID');

        ZohoManager::make()->connect('1000.code');
    }

    public function test_an_installation_with_no_token_is_told_how_to_connect(): void
    {
        Http::fake();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Atutu has no Zoho token yet');

        ZohoManager::make()->get('/contacts');
    }

    private function storeTokens(string $accessToken, string $refreshToken = 'refresh-kept', int $expiresIn = 3600): void
    {
        (new ZohoTokenVault('array'))->put([
            'access_token' => $accessToken,
            'refresh_token' => $refreshToken,
            'expires_in' => $expiresIn,
        ]);
    }
}
