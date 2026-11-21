<?php

namespace Database\Seeders;

use App\Modules\Authorization\Services\PermissionService;
use Illuminate\Database\Seeder;

class PermissionCatalogSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionService::class)->syncCatalogue();
    }
}
