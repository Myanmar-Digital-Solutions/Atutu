<?php

namespace Tests\Unit;

use App\Modules\Integrations\Zoho\Support\ZohoDataCenter;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ZohoDataCenterTest extends TestCase
{
    /**
     * A token minted in one data centre is refused by another, so every centre needs
     * both hosts and they have to share the centre's domain.
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function centres(): array
    {
        return [
            'United States' => ['com', 'https://accounts.zoho.com', 'https://www.zohoapis.com'],
            'Europe' => ['eu', 'https://accounts.zoho.eu', 'https://www.zohoapis.eu'],
            'India' => ['in', 'https://accounts.zoho.in', 'https://www.zohoapis.in'],
            'Australia' => ['com.au', 'https://accounts.zoho.com.au', 'https://www.zohoapis.com.au'],
            'Japan' => ['jp', 'https://accounts.zoho.jp', 'https://www.zohoapis.jp'],
            'Canada' => ['ca', 'https://accounts.zoho.ca', 'https://www.zohoapis.ca'],
            'China' => ['com.cn', 'https://accounts.zoho.com.cn', 'https://www.zohoapis.com.cn'],
            'Saudi Arabia' => ['sa', 'https://accounts.zoho.sa', 'https://www.zohoapis.sa'],
        ];
    }

    #[DataProvider('centres')]
    public function test_each_centre_resolves_its_own_pair_of_hosts(string $code, string $accounts, string $api): void
    {
        $this->assertTrue(ZohoDataCenter::has($code));
        $this->assertSame($accounts, ZohoDataCenter::accountsBaseUrl($code));
        $this->assertSame($api, ZohoDataCenter::apiBaseUrl($code));
    }

    public function test_the_list_of_centres_is_the_one_zoho_documents(): void
    {
        $this->assertSame(['com', 'eu', 'in', 'com.au', 'jp', 'ca', 'com.cn', 'sa'], ZohoDataCenter::codes());

        $this->assertSame(
            array_column(ZohoDataCenter::DATACENTERS, 'label'),
            array_map(static fn (string $code): string => ZohoDataCenter::label($code), ZohoDataCenter::codes()),
        );

        $this->assertFalse(ZohoDataCenter::has('mm'));
    }

    public function test_an_undocumented_centre_is_named_before_it_is_used(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown Zoho data centre [mm]. Expected one of com, eu, in, com.au, jp, ca, com.cn, sa.');

        ZohoDataCenter::accountsBaseUrl('mm');
    }
}
