<?php

namespace Tests;

use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Carry the business schema between tests as well as the default connection.
     *
     * Laravel keeps only the default in-memory database, and a second `:memory:`
     * connection is a second, empty database every time the app is rebuilt. The
     * suite tables are created on `business` by the same migration run, so without
     * this every test after the first in a process meets `no such table`.
     */
    // A property, not a method: RefreshDatabase's trait method takes precedence
    // over a base-class override and reads this property itself.
    protected $connectionsToTransact = [null, BusinessSchema::CONNECTION];
}
