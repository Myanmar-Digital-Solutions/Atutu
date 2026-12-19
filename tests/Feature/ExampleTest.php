<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * A basic test example.
     */
    public function test_the_application_redirects_the_root_to_the_web_client(): void
    {
        $response = $this->get('http://localhost/');

        $response->assertRedirect('http://localhost/web/');
    }

    /**
     * The redirect follows the host the visitor used instead of APP_URL, which is
     * the difference between a phone that scanned a QR reaching the shell and
     * being thrown at an address only the deployer can resolve.
     */
    public function test_the_root_redirect_follows_the_requested_host(): void
    {
        $this->get('http://10.93.239.82/')
            ->assertRedirect('http://10.93.239.82/web/');
    }
}
