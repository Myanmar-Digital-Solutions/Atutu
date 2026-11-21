<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\Config;
use RuntimeException;
use Tests\TestCase;

class ProductionGuardsTest extends TestCase
{
    private function bootAsProduction(): void
    {
        $this->app['env'] = 'production';

        (new AppServiceProvider($this->app))->boot();
    }

    public function test_production_boot_refuses_a_fixed_otp_code(): void
    {
        Config::set('atutu.payments.driver', 'sandbox-gateway');
        Config::set('atutu.otp.fixed_code', '123456');
        Config::set('atutu.otp.allow_fixed_code', false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ATUTU_OTP_FIXED_CODE');

        $this->bootAsProduction();
    }

    public function test_production_boot_allows_an_empty_fixed_otp_code(): void
    {
        Config::set('atutu.payments.driver', 'sandbox-gateway');
        Config::set('atutu.otp.fixed_code', '');
        Config::set('atutu.otp.allow_fixed_code', false);

        $this->bootAsProduction();

        $this->assertTrue(true);
    }

    public function test_production_boot_allows_a_fixed_otp_code_only_when_explicitly_enabled(): void
    {
        Config::set('atutu.payments.driver', 'sandbox-gateway');
        Config::set('atutu.otp.fixed_code', '123456');
        Config::set('atutu.otp.allow_fixed_code', true);

        $this->bootAsProduction();

        $this->assertTrue(true);
    }

    public function test_production_boot_refuses_a_fallback_otp_code(): void
    {
        Config::set('atutu.payments.driver', 'sandbox-gateway');
        Config::set('atutu.otp.fixed_code', '');
        Config::set('atutu.otp.fallback_code', '365377');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ATUTU_OTP_FALLBACK_CODE');

        $this->bootAsProduction();
    }

    public function test_production_boot_refuses_the_mock_payment_driver(): void
    {
        Config::set('atutu.payments.driver', 'mock');
        Config::set('atutu.payments.allow_mock', false);
        Config::set('atutu.otp.fixed_code', '');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ATUTU_PAYMENT_DRIVER');

        $this->bootAsProduction();
    }
}
